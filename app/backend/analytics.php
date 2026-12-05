<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';

/** Один отчёт читает согласованный снимок; изменения не блокируются mutex. */
function analytics_read(PDO $db, callable $operation): mixed
{
    if ($db->inTransaction()) return $operation();
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $db->beginTransaction();
    try {
        $result = $operation();
        $db->commit();
        return $result;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

/** Числа приводятся к int, включая пустые SQL-агрегаты. */
function analytics_counts(array $record): array
{
    return array_map(static fn($value): int => (int)$value, $record);
}

function request_report_summary(PDO $db, array $request): array
{
    $groups = analytics_counts(row($db, "SELECT COUNT(*) AS total,
        COALESCE(SUM(decision = 'pending'), 0) AS pending,
        COALESCE(SUM(decision = 'approved'), 0) AS approved,
        COALESCE(SUM(decision = 'rejected'), 0) AS rejected
        FROM group_approvals WHERE request_id = ?", [$request['id']]));
    $students = analytics_counts(row($db, "SELECT COUNT(*) AS total,
        COALESCE(SUM(response = 'pending'), 0) AS pending,
        COALESCE(SUM(response = 'accepted'), 0) AS accepted,
        COALESCE(SUM(response = 'reserved'), 0) AS reserved,
        COALESCE(SUM(response IN ('declined', 'withdrawn')), 0) AS declined
        FROM invitations WHERE request_id = ?", [$request['id']]));
    $limit = $request['participant_limit'] === null ? null : (int)$request['participant_limit'];
    return [
        'groups' => $groups, 'students' => $students,
        'capacity' => [
            'limit' => $limit, 'accepted' => $students['accepted'],
            'remaining' => $limit === null ? null : max(0, $limit - $students['accepted']),
            'full' => $limit !== null && $limit > 0 && $students['accepted'] >= $limit,
        ],
    ];
}

/** Вызывать только после проверки авторства либо отдельной роли admin. */
function request_report(WorkspaceService $service, array $request, bool $readOnly = false): array
{
    $approvals = array_map(static fn(array $record): array => [
        'id' => $record['id'], 'requestId' => $record['request_id'],
        'groupId' => $record['group_id'], 'groupName' => $record['group_name'],
        'decision' => $record['decision'], 'decidedBy' => $record['decided_by'],
        'decidedByName' => $record['decided_by_name'],
        'decidedRole' => $record['decided_role'],
        'decidedAt' => $record['decided_at'] === null ? null : str_replace(' ', 'T', $record['decided_at']) . 'Z',
        'responsibleId' => $record['responsible_id'],
        'responsibleName' => $record['responsible_name'], 'responsibleRole' => $record['responsible_role'],
    ], rows($service->db, "SELECT a.*, g.name AS group_name,
        COALESCE(g.curator_id, g.leader_id) AS responsible_id,
        CASE WHEN g.curator_id IS NOT NULL THEN 'curator'
             WHEN g.leader_id IS NOT NULL THEN 'leader' ELSE NULL END AS responsible_role,
        responsible.name AS responsible_name, decided.name AS decided_by_name
        FROM group_approvals a JOIN study_groups g ON g.id = a.group_id
        LEFT JOIN users responsible ON responsible.id = COALESCE(g.curator_id, g.leader_id)
        LEFT JOIN users decided ON decided.id = a.decided_by
        WHERE a.request_id = ? ORDER BY g.name, a.id", [$request['id']]));
    // Ни причина автоматического отказа, ни withdrawn не раскрываются автору.
    $responses = array_map(static fn(array $record): array => [
        'id' => $record['id'], 'userId' => $record['user_id'], 'name' => $record['name'],
        'groupId' => $record['group_id'],
        'response' => $record['response'] === 'withdrawn' ? 'declined' : $record['response'],
        'reservationPosition' => $record['response'] === 'reserved' ? (int)$record['reservation_position'] : null,
    ], rows($service->db, "SELECT i.*, u.name, CASE WHEN i.response = 'reserved' THEN (SELECT COUNT(*) FROM invitations q WHERE q.request_id = i.request_id AND q.response = 'reserved' AND (q.reserved_at < i.reserved_at OR (q.reserved_at = i.reserved_at AND q.id <= i.id))) ELSE NULL END AS reservation_position FROM invitations i JOIN users u ON u.id = i.user_id WHERE i.request_id = ? ORDER BY u.name, i.id", [$request['id']]));
    $view = $service->requestView($request);
    if ($readOnly) $view['allowedActions'] = [];
    return [
        'request' => $view,
        'author' => row($service->db, 'SELECT name FROM users WHERE id = ?', [$request['author_id']])['name'],
        'authorId' => $request['author_id'], 'approvals' => $approvals, 'responses' => $responses,
        'summary' => request_report_summary($service->db, $request),
    ];
}

function analytics_date(array $input, string $key): ?string
{
    $value = $input[$key] ?? null;
    if ($value === null || $value === '') return null;
    if (is_string($value) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value)) {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Asia/Magadan'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($date && (!$errors || (!$errors['warning_count'] && !$errors['error_count'])) && $date->format('Y-m-d') === $value) return $value;
    }
    problem(422, 'VALIDATION_ERROR', 'Проверьте даты отчёта.', [$key => 'Нужна существующая дата в формате ГГГГ-ММ-ДД.']);
}

function analytics_positive_int(array $input, string $key, int $default, int $max): int
{
    $value = $input[$key] ?? $default;
    if ((!is_int($value) && (!is_string($value) || !preg_match('/^[1-9][0-9]{0,9}$/D', $value))) || (int)$value < 1 || (int)$value > $max) {
        problem(422, 'VALIDATION_ERROR', 'Проверьте параметры страницы.', [$key => "Целое число от 1 до $max."]);
    }
    return (int)$value;
}

function analytics_filters(array $input): array
{
    reject_unknown_fields($input, ['lifecycle', 'type', 'from', 'to', 'page', 'perPage']);
    $filters = validated_fields([
        'lifecycle' => static function () use ($input): string {
            $value = $input['lifecycle'] ?? 'all';
            if (!in_array($value, ['all', 'active', 'cancelled', 'completed'], true)) problem(422, 'VALIDATION_ERROR', 'Неизвестное состояние.', ['lifecycle' => 'Все, активные, отменённые или завершённые.']);
            return $value;
        },
        'type' => static function () use ($input): string {
            $value = $input['type'] ?? 'all';
            if (!in_array($value, ['all', 'help', 'event'], true)) problem(422, 'VALIDATION_ERROR', 'Неизвестный тип.', ['type' => 'Все, мероприятие или помощь.']);
            return $value;
        },
        'from' => static fn(): ?string => analytics_date($input, 'from'),
        'to' => static fn(): ?string => analytics_date($input, 'to'),
        'page' => static fn(): int => analytics_positive_int($input, 'page', 1, 2147483647),
        'perPage' => static fn(): int => analytics_positive_int($input, 'perPage', 25, 100),
    ]);
    if ($filters['from'] !== null && $filters['to'] !== null && $filters['from'] > $filters['to']) {
        problem(422, 'VALIDATION_ERROR', 'Начало периода позже окончания.', ['to' => 'Укажите дату не раньше начала периода.']);
    }
    return $filters;
}

/** Фильтры дат относятся ко времени начала заявки по Магадану, обе даты включены. */
function analytics_where(array $filters): array
{
    $parts = []; $params = [];
    foreach (['lifecycle', 'type'] as $key) {
        if ($filters[$key] !== 'all') { $parts[] = 'r.' . $key . ' = ?'; $params[] = $filters[$key]; }
    }
    foreach (['from' => ['00:00:00', '>='], 'to' => ['23:59:59', '<=']] as $key => [$clock, $operator]) {
        if ($filters[$key] !== null) {
            $date = new DateTimeImmutable($filters[$key] . ' ' . $clock, new DateTimeZone('Asia/Magadan'));
            $parts[] = 'r.starts_at ' . $operator . ' ?';
            $params[] = $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
    }
    return [$parts ? ' WHERE ' . implode(' AND ', $parts) : '', $params];
}

function analytics_insight_thresholds(): array
{
    return [
        'minResponses' => 3, 'positiveAcceptanceRate' => 0.7, 'highDeclineRate' => 0.5,
        'staleAfterHours' => 48, 'pendingApprovalMajority' => 0.5,
        'ageSignalsActiveOnly' => true, 'maxItems' => 5,
    ];
}

/** Наблюдаемые признаки набора, не оценка посещаемости, качества или причин. */
function analytics_signal_data(array $request, array $summary, int $now, array $thresholds): array
{
    $groups = $summary['groups']; $students = $summary['students'];
    $responded = $students['accepted'] + $students['declined'];
    $ageSeconds = max(0, $now - strtotime($request['created_at'] . ' UTC'));
    $metrics = [
        'responded' => $responded,
        'acceptanceRate' => $responded ? round($students['accepted'] / $responded, 4) : null,
        'declineRate' => $responded ? round($students['declined'] / $responded, 4) : null,
        'ageHours' => round($ageSeconds / 3600, 1),
    ];
    $successful = []; $attention = [];
    // Отмена — отдельное решение автора, а не доказательство неудачного набора.
    if ($request['lifecycle'] !== 'cancelled') {
        if ($summary['capacity']['full']) {
            $successful[] = ['code' => 'capacity_full', 'text' => 'Лимит мест заполнен: ' . $students['accepted'] . ' из ' . $summary['capacity']['limit'] . '.'];
        }
        if ($responded >= $thresholds['minResponses']) {
            if ($students['accepted'] / $responded >= $thresholds['positiveAcceptanceRate']) {
                $successful[] = ['code' => 'high_acceptance', 'text' => 'Согласились: ' . $students['accepted'] . ' из ' . $responded . ' согласий и отказов; резерв считается отдельно.'];
            }
            if ($students['declined'] / $responded >= $thresholds['highDeclineRate']) {
                $attention[] = ['code' => 'high_decline', 'text' => 'Отказов: ' . $students['declined'] . ' из ' . $responded . ' согласий и отказов; резерв считается отдельно.'];
            }
        }
        // Закрытые заявки уже не ожидают новых решений и ответов.
        if ($request['lifecycle'] === 'active' && $ageSeconds >= $thresholds['staleAfterHours'] * 3600) {
            if ($groups['total'] > 0 && $groups['pending'] > $groups['total'] * $thresholds['pendingApprovalMajority']) {
                $attention[] = ['code' => 'awaiting_group_approvals', 'text' => 'Без решения: ' . $groups['pending'] . ' из ' . $groups['total'] . ' групп; заявке не менее 48 часов.'];
            }
            if ($students['total'] > 0 && $responded === 0 && $students['reserved'] === 0) {
                $attention[] = ['code' => 'no_responses', 'text' => 'Приглашений без ответа: ' . $students['total'] . '; заявке не менее 48 часов.'];
            }
        }
    }
    return ['metrics' => $metrics, 'successful' => $successful, 'attention' => $attention];
}

/** Классифицирует весь отфильтрованный набор, а не текущую страницу списка. */
function analytics_insights(WorkspaceService $service, string $where, array $params): array
{
    $thresholds = analytics_insight_thresholds();
    $records = rows($service->db, "SELECT r.id, r.author_id, r.participant_limit, r.lifecycle, r.created_at, u.name AS author_name,
        COALESCE(g.total, 0) AS groups_total, COALESCE(g.pending, 0) AS groups_pending,
        COALESCE(g.approved, 0) AS groups_approved, COALESCE(g.rejected, 0) AS groups_rejected,
        COALESCE(i.total, 0) AS students_total, COALESCE(i.pending, 0) AS students_pending,
        COALESCE(i.accepted, 0) AS students_accepted, COALESCE(i.reserved, 0) AS students_reserved, COALESCE(i.declined, 0) AS students_declined
        FROM requests r JOIN users u ON u.id = r.author_id
        LEFT JOIN (SELECT request_id, COUNT(*) AS total, SUM(decision = 'pending') AS pending,
            SUM(decision = 'approved') AS approved, SUM(decision = 'rejected') AS rejected
            FROM group_approvals GROUP BY request_id) g ON g.request_id = r.id
        LEFT JOIN (SELECT request_id, COUNT(*) AS total, SUM(response = 'pending') AS pending,
            SUM(response = 'accepted') AS accepted, SUM(response = 'reserved') AS reserved, SUM(response IN ('declined', 'withdrawn')) AS declined
            FROM invitations GROUP BY request_id) i ON i.request_id = r.id" . $where, $params);
    $successful = []; $attention = []; $now = time();
    foreach ($records as $record) {
        $groups = []; $students = [];
        foreach (['total', 'pending', 'approved', 'rejected'] as $key) $groups[$key] = (int)$record['groups_' . $key];
        foreach (['total', 'pending', 'accepted', 'reserved', 'declined'] as $key) $students[$key] = (int)$record['students_' . $key];
        $limit = $record['participant_limit'] === null ? null : (int)$record['participant_limit'];
        $summary = ['groups' => $groups, 'students' => $students, 'capacity' => [
            'limit' => $limit, 'accepted' => $students['accepted'],
            'remaining' => $limit === null ? null : max(0, $limit - $students['accepted']),
            'full' => $limit !== null && $limit > 0 && $students['accepted'] >= $limit,
        ]];
        $signals = analytics_signal_data($record, $summary, $now, $thresholds);
        $item = ['id' => $record['id'], 'author' => ['id' => $record['author_id'], 'name' => $record['author_name']], 'summary' => $summary, 'metrics' => $signals['metrics']];
        if ($signals['successful']) $successful[] = $item + ['reasons' => $signals['successful']];
        if ($signals['attention']) $attention[] = $item + ['reasons' => $signals['attention']];
    }
    usort($successful, static fn(array $a, array $b): int => ($b['summary']['capacity']['full'] <=> $a['summary']['capacity']['full']) ?: ($b['summary']['students']['accepted'] <=> $a['summary']['students']['accepted']) ?: strcmp($a['id'], $b['id']));
    usort($attention, static fn(array $a, array $b): int => (count($b['reasons']) <=> count($a['reasons'])) ?: ($b['metrics']['ageHours'] <=> $a['metrics']['ageHours']) ?: strcmp($a['id'], $b['id']));
    $totals = ['successful' => count($successful), 'attention' => count($attention)];
    $present = static function (array $item) use ($service): array {
        $request = $service->requestView($service->requestRow($item['id']));
        $request['allowedActions'] = [];
        unset($item['id']);
        return ['request' => $request] + $item;
    };
    return [
        'successful' => array_map($present, array_slice($successful, 0, $thresholds['maxItems'])),
        'attention' => array_map($present, array_slice($attention, 0, $thresholds['maxItems'])),
        'totals' => $totals, 'thresholds' => $thresholds,
        'note' => 'Признаки относятся к набору, не к посещаемости и качеству мероприятия. Доли считаются среди согласий и отказов; резерв учитывается отдельно и не занимает место в основном составе. Отказы могут иметь разные причины. При малом числе ответов выводов недостаточно. Возраст относится к заявке, не к сроку ожидания каждого приглашения.',
    ];
}

function admin_analytics(WorkspaceService $service, array $input): array
{
    require_role($service->viewer, 'admin');
    $filters = analytics_filters($input);
    return analytics_read($service->db, function () use ($service, $filters): array {
        [$where, $params] = analytics_where($filters);
        $requests = analytics_counts(row($service->db, "SELECT COUNT(*) AS total,
            COALESCE(SUM(r.lifecycle = 'active'), 0) AS active,
            COALESCE(SUM(r.lifecycle = 'cancelled'), 0) AS cancelled,
            COALESCE(SUM(r.lifecycle = 'completed'), 0) AS completed FROM requests r" . $where, $params));
        $groups = analytics_counts(row($service->db, "SELECT COUNT(*) AS total,
            COALESCE(SUM(a.decision = 'pending'), 0) AS pending,
            COALESCE(SUM(a.decision = 'approved'), 0) AS approved,
            COALESCE(SUM(a.decision = 'rejected'), 0) AS rejected
            FROM group_approvals a JOIN requests r ON r.id = a.request_id" . $where, $params));
        $students = analytics_counts(row($service->db, "SELECT COUNT(*) AS total,
            COALESCE(SUM(i.response = 'pending'), 0) AS pending,
            COALESCE(SUM(i.response = 'accepted'), 0) AS accepted,
            COALESCE(SUM(i.response = 'reserved'), 0) AS reserved,
            COALESCE(SUM(i.response IN ('declined', 'withdrawn')), 0) AS declined
            FROM invitations i JOIN requests r ON r.id = i.request_id" . $where, $params));
        $offset = ($filters['page'] - 1) * $filters['perPage'];
        // LIMIT/OFFSET — только проверенные целые; значения фильтров параметризованы.
        $records = rows($service->db, 'SELECT r.*, u.name AS author_name FROM requests r JOIN users u ON u.id = r.author_id' . $where . ' ORDER BY r.starts_at DESC, r.id DESC LIMIT ' . $filters['perPage'] . ' OFFSET ' . $offset, $params);
        $items = array_map(static function (array $record) use ($service): array {
            $request = $service->requestView($record);
            $request['allowedActions'] = [];
            return [
                'request' => $request, 'author' => ['id' => $record['author_id'], 'name' => $record['author_name']],
                'summary' => request_report_summary($service->db, $record),
            ];
        }, $records);
        return [
            'filters' => $filters, 'summary' => ['requests' => $requests, 'groups' => $groups, 'students' => $students],
            'insights' => analytics_insights($service, $where, $params),
            'items' => $items,
            'pagination' => ['page' => $filters['page'], 'perPage' => $filters['perPage'], 'total' => $requests['total'], 'pages' => (int)ceil($requests['total'] / $filters['perPage'])],
        ];
    });
}

/** Отдельное чтение администратора не меняет доступность обычного detail(). */
function admin_request_report(WorkspaceService $service, string $id): array
{
    require_role($service->viewer, 'admin');
    return analytics_read($service->db, fn(): array => request_report($service, $service->requestRow($id), true));
}
