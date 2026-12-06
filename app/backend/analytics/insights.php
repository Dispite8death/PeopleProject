<?php
declare(strict_types=1);

/** Отчёты заявок и административная аналитика. Внутренний модуль «insights»; загружается фасадом ../analytics.php. */

/**
 * Возвращает явные числовые пороги признаков успешного набора и проблем, используемые в отчёте.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @return array{minResponses:int,positiveAcceptanceRate:float,highDeclineRate:float,staleAfterHours:int,pendingApprovalMajority:float,ageSignalsActiveOnly:bool,maxItems:int} Публичные пороги категорий; доли задаются от 0 до 1, возраст — в часах.
 */
function analytics_insight_thresholds(): array
{
    return [
        'minResponses' => 3, 'positiveAcceptanceRate' => 0.7, 'highDeclineRate' => 0.5,
        'staleAfterHours' => 48, 'pendingApprovalMajority' => 0.5,
        'ageSignalsActiveOnly' => true, 'maxItems' => 5,
    ];
}

/**
 * Вычисляет объяснимые арифметические признаки набора; не объявляет согласие доказанным посещением.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $request Запись requests из БД: id, author_id, lifecycle, starts_at, ends_at, participant_limit и содержимое заявки.
 * @param array $summary Агрегированные счётчики согласований, подтверждений, отказов, ожидания ответа и резерва.
 * @param int $now Текущее время Unix UTC, переданное для воспроизводимого расчёта признаков.
 * @param array $thresholds Явные числовые пороги категорий, возвращаемые также интерфейсу.
 * @return array{metrics:array,successful:array,attention:array} metrics: responded/acceptanceRate/declineRate/ageHours; причины содержат code/text и не означают доказанное посещение.
 */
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

/**
 * Собирает списки мероприятий с признаками успеха и затруднений по общему фильтру администратора.
 *
 * Читает: group_approvals, invitations, requests, users.
 *
 * @param WorkspaceService $service Сервис с текущим доверенным viewer и общим PDO; для изменений нужна внешняя транзакция.
 * @param string $where SQL-условие, построенное внутренним конструктором фильтров, без пользовательского SQL.
 * @param array $params Значения параметров подготовленного SQL в порядке плейсхолдеров.
 * @return array{successful:array,attention:array,totals:array,thresholds:array} До пяти карточек каждой категории, полные количества и применённые числовые пороги.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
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
