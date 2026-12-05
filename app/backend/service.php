<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/max-link.php';
require_once __DIR__ . '/analytics.php';
require_once __DIR__ . '/schedule.php';

/** Доступ к данным и бизнес-операции. Все изменения вызываются через command(). */
final class WorkspaceService
{
    public function __construct(public readonly PDO $db, public array $viewer) {}

    /** Одна транзакция объединяет проверку, изменение и сохранение ответа.
     * Общая блокировка намеренно ограничивает параллелизм небольшого MVP,
     * зато все будущие обработчики используют одинаковый порядок блокировок.
     */
    public function command(string $key, string $signature, int $status, callable $operation): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{8,128}$/D', $key)) {
            problem(400, 'IDEMPOTENCY_REQUIRED', 'Нужен заголовок Idempotency-Key (8–128 символов).');
        }
        $this->db->beginTransaction();
        try {
            row($this->db, 'SELECT id FROM command_mutex WHERE id = 1 FOR UPDATE');
            // Пока запрос ждал блокировку, права или сессия могли быть отозваны.
            $this->viewer = current_user($this->db);
            $saved = row($this->db, 'SELECT * FROM idempotency_results WHERE user_id = ? AND operation_key = ?', [$this->viewer['id'], $key]);
            if ($saved) {
                if (!hash_equals($saved['signature'], $signature)) {
                    problem(409, 'IDEMPOTENCY_CONFLICT', 'Этот ключ уже использован для другой операции.');
                }
                $result = ['status' => (int)$saved['http_status'], 'data' => json_decode($saved['result_json'], true, 512, JSON_THROW_ON_ERROR)];
            } else {
                $data = $operation();
                execute_sql($this->db, 'INSERT INTO idempotency_results (user_id, operation_key, signature, http_status, result_json) VALUES (?, ?, ?, ?, ?)', [
                    $this->viewer['id'], $key, $signature, $status, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ]);
                $result = ['status' => $status, 'data' => $data];
            }
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    public function groups(): array
    {
        // Авторы видят и черновики, чтобы понимать причину недоступности группы.
        // Назначение в заявки и подбор отдельно допускают только active.
        $admin = in_array('admin', $this->viewer['roles'], true);
        $teacher = in_array('teacher', $this->viewer['roles'], true);
        $sql = 'SELECT DISTINCT g.* FROM study_groups g';
        $params = [];
        if (!$admin && !$teacher) {
            $sql .= " WHERE g.status = 'active'";
            $sql .= ' AND (g.id = ? OR g.curator_id = ? OR (g.curator_id IS NULL AND g.leader_id = ?) OR g.id IN (SELECT group_id FROM invitations WHERE user_id = ?))';
            $params = [$this->viewer['groupId'], $this->viewer['id'], $this->viewer['id'], $this->viewer['id']];
        }
        return array_map(fn($g) => [
            'id' => $g['id'], 'name' => $g['name'], 'faculty' => $g['faculty'],
            'curatorId' => $g['curator_id'], 'leaderId' => $g['leader_id'], 'status' => $g['status'],
        ], rows($this->db, $sql . ' ORDER BY g.name', $params));
    }

    public function requestRow(string $id): array
    {
        $request = row($this->db, 'SELECT * FROM requests WHERE id = ?', [$id]);
        if (!$request) problem(404, 'NOT_FOUND', 'Заявка не найдена.');
        return $request;
    }

    public function participantCount(string $id): int
    {
        return (int)row($this->db, "SELECT COUNT(*) AS n FROM invitations WHERE request_id = ? AND response = 'accepted'", [$id])['n'];
    }

    public function reservedCount(string $id): int
    {
        return (int)row($this->db, "SELECT COUNT(*) AS n FROM invitations WHERE request_id = ? AND response = 'reserved'", [$id])['n'];
    }

    public function requestView(array $r): array
    {
        $approvals = rows($this->db, 'SELECT group_id, decision FROM group_approvals WHERE request_id = ? ORDER BY group_id', [$r['id']]);
        $count = $this->participantCount($r['id']);
        $limit = $r['participant_limit'] === null ? null : (int)$r['participant_limit'];
        $approved = count(array_filter($approvals, fn($a) => $a['decision'] === 'approved'));
        $groupDecisionCounts = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
        foreach ($approvals as $approval) $groupDecisionCounts[$approval['decision']]++;
        $recruitment = $limit !== null && $count >= $limit ? 'full'
            : ((bool)$r['needs_refill'] ? 'refill' : ($approved ? 'open' : 'awaiting_approvals'));
        $own = $r['author_id'] === $this->viewer['id'];
        return [
            'id' => $r['id'], 'authorId' => $r['author_id'],
            'title' => $r['title'], 'description' => $r['description'],
            'type' => $r['type'], 'location' => $r['location'],
            'startsAt' => str_replace(' ', 'T', $r['starts_at']) . 'Z',
            'endsAt' => str_replace(' ', 'T', $r['ends_at']) . 'Z',
            'audience' => $r['audience'], 'groupIds' => array_column($approvals, 'group_id'),
            'limit' => $limit, 'lifecycle' => $r['lifecycle'], 'recruitment' => $recruitment,
            'status' => $r['lifecycle'] === 'active' ? $recruitment : $r['lifecycle'],
            'participantCount' => $count, 'reservedCount' => $this->reservedCount($r['id']), 'approvalsCount' => $approved,
            'groupsCount' => count($approvals), 'needsRefill' => (bool)$r['needs_refill'],
            'groupDecisionCounts' => $groupDecisionCounts,
            'allowedActions' => $own && $r['lifecycle'] === 'active' ? ['edit', 'cancel', 'complete'] : [],
        ];
    }

    public function responsible(string $groupId): ?string
    {
        $group = row($this->db, 'SELECT curator_id, leader_id FROM study_groups WHERE id = ?', [$groupId]);
        return $group ? ($group['curator_id'] ?? $group['leader_id']) : null;
    }

    /** Завершившийся интервал закрывает новые решения и ответы, даже до ручного complete. */
    public function eventEnded(array $request): bool
    {
        return strtotime($request['ends_at'] . ' UTC') <= time();
    }

    /** Participation and reserve freeze exactly at the scheduled start. */
    public function eventStarted(array $request): bool
    {
        return strtotime($request['starts_at'] . ' UTC') <= time();
    }

    public function approvalView(array $a): array
    {
        $r = $this->requestRow($a['request_id']);
        $allowed = $this->responsible($a['group_id']) === $this->viewer['id']
            && (bool)array_intersect(['curator', 'leader'], $this->viewer['roles'])
            && $a['decision'] === 'pending' && $r['lifecycle'] === 'active' && !$this->eventEnded($r);
        $calendar = $r['audience'] === 'free' && $a['decision'] === 'pending'
            ? schedule_availability($this->db, $a['group_id'], $r['starts_at'], $r['ends_at']) : null;
        $actions = $allowed ? ['approve', 'reject'] : [];
        if ($this->eventStarted($r) || ($calendar !== null && $calendar['status'] !== 'free')) $actions = array_values(array_diff($actions, ['approve']));
        return [
            'id' => $a['id'], 'requestId' => $a['request_id'], 'groupId' => $a['group_id'],
            'decision' => $a['decision'], 'decidedBy' => $a['decided_by'],
            'request' => $this->requestView($r), 'allowedActions' => $actions, 'scheduleAvailability' => $calendar,
        ];
    }

    public function invitationView(array $i): array
    {
        $request = $this->requestRow($i['request_id']);
        $r = $this->requestView($request);
        $approval = row($this->db, 'SELECT decision FROM group_approvals WHERE request_id = ? AND group_id = ?', [$i['request_id'], $i['group_id']]);
        $state = $r['lifecycle'] !== 'active' ? $r['lifecycle']
            : ($i['response'] === 'pending' && $r['recruitment'] === 'full' ? 'full' : $i['response']);
        $allowed = [];
        if ($i['user_id'] === $this->viewer['id'] && in_array('student', $this->viewer['roles'], true)
            && $r['lifecycle'] === 'active' && !$this->eventEnded($request) && ($approval['decision'] ?? null) === 'approved') {
            if ($this->eventStarted($request)) {
                $allowed = $i['response'] === 'pending' ? ['decline'] : [];
            } else {
                $allowed = in_array($i['response'], ['accepted', 'reserved'], true) ? ['withdraw']
                    : ($i['response'] === 'pending' ? ($state === 'full' ? ['reserve', 'decline'] : ['accept', 'decline']) : []);
            }
        }
        $calendar = null;
        if ($request['audience'] === 'free' && $i['response'] === 'pending') {
            $calendar = schedule_student_availability($this->db, $i['user_id'], $request['starts_at'], $request['ends_at']);
            if ($calendar['status'] !== 'free') $allowed = array_values(array_diff($allowed, ['accept', 'reserve']));
        }
        $position = $i['response'] === 'reserved' ? (int)row($this->db, "SELECT COUNT(*) AS n FROM invitations WHERE request_id = ? AND response = 'reserved' AND (reserved_at < ? OR (reserved_at = ? AND id <= ?))", [$i['request_id'], $i['reserved_at'], $i['reserved_at'], $i['id']])['n'] : null;
        return [
            'id' => $i['id'], 'requestId' => $i['request_id'], 'userId' => $i['user_id'],
            'groupId' => $i['group_id'], 'response' => $i['response'], 'state' => $state,
            'reservationPosition' => $position, 'scheduleAvailability' => $calendar,
            'reservedAt' => $i['response'] === 'reserved' && $i['reserved_at'] !== null ? str_replace(' ', 'T', $i['reserved_at']) . 'Z' : null,
            'request' => $r, 'allowedActions' => $allowed,
        ];
    }

    public function workspace(): array
    {
        $users = [];
        if (in_array('admin', $this->viewer['roles'], true)) {
            $users = array_map(fn($u) => user_view($this->db, $u), rows($this->db, 'SELECT id, name, email, active FROM users ORDER BY name'));
        }
        $approvals = rows($this->db, 'SELECT a.* FROM group_approvals a JOIN study_groups g ON g.id = a.group_id WHERE COALESCE(g.curator_id, g.leader_id) = ?', [$this->viewer['id']]);
        return [
            'viewer' => $this->viewer, 'max' => max_status($this->db, $this->viewer['id']), 'notificationDelivery' => notification_status($this->db, $this->viewer['id']), 'groups' => $this->groups(), 'users' => $users,
            'requests' => array_map(fn($r) => $this->requestView($r), rows($this->db, 'SELECT * FROM requests WHERE author_id = ? ORDER BY created_at DESC, id', [$this->viewer['id']])),
            'approvals' => array_map(fn($a) => $this->approvalView($a), $approvals),
            'invitations' => array_map(fn($i) => $this->invitationView($i), rows($this->db, 'SELECT * FROM invitations WHERE user_id = ? ORDER BY id', [$this->viewer['id']])),
            'schedule' => schedule_status($this->db),
            'notifications' => notification_views($this->db, $this->viewer['id']), 'mode' => 'http',
        ];
    }

    public function detail(string $id): array
    {
        return analytics_read($this->db, function () use ($id): array {
            $r = $this->requestRow($id);
            $own = $r['author_id'] === $this->viewer['id'];
            $representative = row($this->db, 'SELECT a.id FROM group_approvals a JOIN study_groups g ON g.id = a.group_id WHERE a.request_id = ? AND COALESCE(g.curator_id, g.leader_id) = ?', [$id, $this->viewer['id']]);
            $invited = row($this->db, 'SELECT id FROM invitations WHERE request_id = ? AND user_id = ?', [$id, $this->viewer['id']]);
            if (!$own && !$representative && !$invited) problem(404, 'NOT_FOUND', 'Заявка не найдена.');
            if ($own) return request_report($this, $r);
            return [
                'request' => $this->requestView($r),
                'author' => row($this->db, 'SELECT name FROM users WHERE id = ?', [$r['author_id']])['name'],
                'approvals' => [], 'responses' => [],
            ];
        });
    }

    /** Read-only preview. The same computation is repeated under command_mutex on create. */
    public function availability(array $input): array
    {
        if (!array_intersect(['teacher', 'admin'], $this->viewer['roles'])) problem(403, 'FORBIDDEN', 'Подбор доступен преподавателю или администратору.');
        reject_unknown_fields($input, ['startsAt', 'endsAt']);
        $start = utc_date($input, 'startsAt');
        $end = utc_date($input, 'endsAt');
        if ($end <= $start || strtotime($end . ' UTC') - strtotime($start . ' UTC') > 31 * 86400) {
            problem(422, 'VALIDATION_ERROR', 'Для подбора выберите интервал от одной секунды до 31 суток.', ['endsAt' => 'Конец должен быть позже начала, не более чем на 31 сутки.']);
        }
        return analytics_read($this->db, function () use ($start, $end): array {
            $groups = [];
            $eligible = [];
            $known = false;
            foreach ($this->groups() as $group) {
                if ($group['status'] !== 'active') continue;
                $calendar = schedule_availability($this->db, $group['id'], $start, $end);
                $students = rows($this->db, "SELECT u.id FROM users u JOIN group_memberships m ON m.user_id = u.id JOIN user_roles ur ON ur.user_id = u.id AND ur.role = 'student' WHERE m.group_id = ? AND u.active = 1", [$group['id']]);
                $available = 0;
                if ($calendar['status'] !== 'unknown') $known = true;
                if ($calendar['status'] === 'free') foreach ($students as $student) {
                    $conflict = row($this->db, "SELECT i.id FROM invitations i JOIN requests r ON r.id = i.request_id WHERE i.user_id = ? AND i.response = 'accepted' AND r.lifecycle = 'active' AND r.starts_at < ? AND r.ends_at > ? LIMIT 1", [$student['id'], $end, $start]);
                    if (!$conflict) $available++;
                }
                if ($calendar['status'] === 'free' && $available > 0) $eligible[] = $group['id'];
                $groups[] = ['groupId' => $group['id'], 'name' => $group['name'], 'status' => $calendar['status'],
                    'reason' => $calendar['status'] === 'free' && !$available ? 'Занятий нет, но свободных активных студентов сейчас нет.' : $calendar['reason'],
                    'availableStudents' => $available, 'totalStudents' => count($students)];
            }
            return ['groups' => $groups, 'eligibleGroupIds' => $eligible, 'hasKnownSchedule' => $known];
        });
    }

    private function requireFreeStudent(array $request, string $userId): void
    {
        if ($request['audience'] !== 'free') return;
        $calendar = schedule_student_availability($this->db, $userId, $request['starts_at'], $request['ends_at']);
        if ($calendar['status'] !== 'free') problem(409, $calendar['status'] === 'busy' ? 'SCHEDULE_CONFLICT' : 'SCHEDULE_UNAVAILABLE', $calendar['reason']);
    }

    public function create(array $input): array
    {
        if (!array_intersect(['teacher', 'admin'], $this->viewer['roles'])) problem(403, 'FORBIDDEN', 'Создание заявки доступно преподавателю или администратору.');
        $title = text_field($input, 'title', 160);
        $description = text_field($input, 'description', 5000);
        $location = text_field($input, 'location', 255, false);
        $type = $input['type'] ?? null;
        $audience = $input['audience'] ?? null;
        if (!in_array($type, ['help', 'event'], true) || !in_array($audience, ['selected', 'all', 'free'], true)) {
            problem(422, 'VALIDATION_ERROR', 'Неизвестный тип или аудитория.');
        }
        $startsAt = utc_date($input, 'startsAt');
        $endsAt = utc_date($input, 'endsAt');
        if ($endsAt <= $startsAt) problem(422, 'VALIDATION_ERROR', 'Конец должен быть позже начала.', ['endsAt' => 'Измените время.']);
        $limit = limit_field($input);
        $available = array_column(array_filter($this->groups(), fn($group) => $group['status'] === 'active'), 'id');
        if ($audience === 'free') {
            if (strtotime($startsAt . ' UTC') <= time()) problem(422, 'VALIDATION_ERROR', 'Для автоматического подбора начало должно быть в будущем.', ['startsAt' => 'Выберите будущее время.']);
            $selection = $this->availability(['startsAt' => str_replace(' ', 'T', $startsAt) . 'Z', 'endsAt' => str_replace(' ', 'T', $endsAt) . 'Z']);
            if (!$selection['hasKnownSchedule']) problem(503, 'SCHEDULE_UNAVAILABLE', 'На выбранный интервал нет проверенных расписаний активных групп.');
            $groupIds = $selection['eligibleGroupIds'];
            if (!$groupIds) problem(409, 'NO_FREE_GROUPS', 'В выбранное время нет групп со свободными студентами.');
        } else {
            $groupIds = $audience === 'all' ? $available : ($input['groupIds'] ?? []);
        }
        if (!is_array($groupIds) || !array_is_list($groupIds) || !$groupIds) problem(422, 'VALIDATION_ERROR', 'Выберите группы.', ['groupIds' => 'Нужна хотя бы одна группа.']);
        foreach ($groupIds as $groupId) {
            if (!is_string($groupId) || !in_array($groupId, $available, true)) problem(422, 'VALIDATION_ERROR', 'Недоступная группа.');
        }
        $id = new_id();
        execute_sql($this->db, 'INSERT INTO requests (id, author_id, title, description, type, location, starts_at, ends_at, audience, participant_limit) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
            $id, $this->viewer['id'], $title, $description, $type, $location, $startsAt, $endsAt, $audience, $limit,
        ]);
        foreach (array_unique($groupIds) as $groupId) {
            $approvalId = new_id();
            execute_sql($this->db, 'INSERT INTO group_approvals (id, request_id, group_id) VALUES (?, ?, ?)', [$approvalId, $id, $groupId]);
            $responsible = $this->responsible($groupId);
            if ($responsible) notify_user($this->db, $responsible, $id, 'Требуется согласование', $title, 'approval:' . $id . ':' . $groupId, ['kind' => 'approval', 'id' => $approvalId]);
        }
        return $this->requestView($this->requestRow($id));
    }

    public function decide(string $id, array $input): array
    {
        $a = row($this->db, 'SELECT * FROM group_approvals WHERE id = ?', [$id]);
        if (!$a || $this->responsible($a['group_id']) !== $this->viewer['id']) problem(404, 'NOT_FOUND', 'Согласование не найдено.');
        if (!array_intersect(['curator', 'leader'], $this->viewer['roles'])) problem(403, 'FORBIDDEN', 'Недостаточно прав.');
        $decision = $input['decision'] ?? null;
        if (!in_array($decision, ['approved', 'rejected'], true)) problem(422, 'VALIDATION_ERROR', 'Неизвестное решение.');
        $r = $this->requestRow($a['request_id']);
        if ($a['decision'] !== 'pending' || $r['lifecycle'] !== 'active') problem(409, 'STATE_CHANGED', 'Решение уже принято или заявка закрыта.');
        if ($this->eventEnded($r)) problem(409, 'EVENT_ENDED', 'Время мероприятия уже закончилось.');
        if ($decision === 'approved' && $this->eventStarted($r)) problem(409, 'EVENT_STARTED', 'Мероприятие уже началось. Приглашать студентов уже поздно.');
        if ($decision === 'approved' && $r['audience'] === 'free') {
            $calendar = schedule_availability($this->db, $a['group_id'], $r['starts_at'], $r['ends_at']);
            if ($calendar['status'] !== 'free') problem(409, $calendar['status'] === 'busy' ? 'SCHEDULE_CONFLICT' : 'SCHEDULE_UNAVAILABLE', $calendar['reason']);
        }
        $group = row($this->db, 'SELECT curator_id FROM study_groups WHERE id = ?', [$a['group_id']]);
        $decidedRole = $group['curator_id'] === $this->viewer['id'] ? 'curator' : 'leader';
        execute_sql($this->db, 'UPDATE group_approvals SET decision = ?, decided_by = ?, decided_role = ?, decided_at = UTC_TIMESTAMP() WHERE id = ?', [$decision, $this->viewer['id'], $decidedRole, $id]);
        if ($decision === 'approved') {
            $students = rows($this->db, "SELECT u.id FROM users u JOIN group_memberships m ON m.user_id = u.id JOIN user_roles r ON r.user_id = u.id AND r.role = 'student' WHERE m.group_id = ? AND u.active = 1", [$a['group_id']]);
            foreach ($students as $student) {
                if ($r['audience'] === 'free') {
                    $calendar = schedule_student_availability($this->db, $student['id'], $r['starts_at'], $r['ends_at']);
                    $conflict = row($this->db, "SELECT i.id FROM invitations i JOIN requests r ON r.id = i.request_id WHERE i.user_id = ? AND i.response = 'accepted' AND r.lifecycle = 'active' AND r.id <> ? AND r.starts_at < ? AND r.ends_at > ? LIMIT 1", [$student['id'], $r['id'], $r['ends_at'], $r['starts_at']]);
                    if ($calendar['status'] !== 'free' || $conflict) continue;
                }
                execute_sql($this->db, 'INSERT INTO invitations (id, request_id, user_id, group_id) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = id', [new_id(), $r['id'], $student['id'], $a['group_id']]);
                $invitation = row($this->db, 'SELECT id FROM invitations WHERE request_id = ? AND user_id = ?', [$r['id'], $student['id']]);
                notify_user($this->db, $student['id'], $r['id'], 'Новое приглашение', $r['title'], 'invitation:' . $r['id'] . ':' . $student['id'], ['kind' => 'invitation', 'id' => $invitation['id']]);
            }
        }
        notify_user($this->db, $r['author_id'], $r['id'], 'Решение группы', $r['title'] . ($decision === 'approved' ? ': распространение разрешено.' : ': распространение отклонено.'), 'decision:' . $id);
        return $this->approvalView(row($this->db, 'SELECT * FROM group_approvals WHERE id = ?', [$id]));
    }

    public function respond(string $id, array $input): array
    {
        require_role($this->viewer, 'student');
        $i = row($this->db, 'SELECT * FROM invitations WHERE id = ? AND user_id = ?', [$id, $this->viewer['id']]);
        if (!$i) problem(404, 'NOT_FOUND', 'Приглашение не найдено.');
        $action = $input['action'] ?? null;
        if (!in_array($action, ['accept', 'reserve', 'decline', 'withdraw'], true)) problem(422, 'VALIDATION_ERROR', 'Неизвестное действие.');
        $r = $this->requestRow($i['request_id']);
        $approval = row($this->db, 'SELECT decision FROM group_approvals WHERE request_id = ? AND group_id = ?', [$r['id'], $i['group_id']]);
        if ($r['lifecycle'] !== 'active' || ($approval['decision'] ?? null) !== 'approved') problem(409, 'STATE_CHANGED', 'Приглашение больше недоступно.');
        if ($this->eventEnded($r)) problem(409, 'EVENT_ENDED', 'Время мероприятия уже закончилось.');
        if (in_array($action, ['accept', 'reserve', 'withdraw'], true) && $this->eventStarted($r)) {
            problem(409, 'EVENT_STARTED', 'Мероприятие уже началось. Записаться, встать в резерв или отменить участие можно только до его начала.');
        }
        if (($action === 'accept' && $i['response'] === 'accepted') || ($action === 'reserve' && $i['response'] === 'reserved')) return $this->invitationView($i);
        if (($action === 'withdraw' && !in_array($i['response'], ['accepted', 'reserved'], true)) || ($action !== 'withdraw' && $i['response'] !== 'pending')) {
            problem(409, 'STATE_CHANGED', 'Ответ уже изменился.');
        }
        if (in_array($action, ['accept', 'reserve'], true)) {
            $this->requireFreeStudent($r, $this->viewer['id']);
            if ($action === 'accept' && $r['participant_limit'] !== null && $this->participantCount($r['id']) >= (int)$r['participant_limit']) problem(409, 'CAPACITY_FULL', 'Мест больше нет.');
            $conflict = row($this->db, "SELECT i.id FROM invitations i JOIN requests r ON r.id = i.request_id WHERE i.user_id = ? AND i.response = 'accepted' AND r.lifecycle = 'active' AND r.id <> ? AND r.starts_at < ? AND r.ends_at > ? LIMIT 1", [$this->viewer['id'], $r['id'], $r['ends_at'], $r['starts_at']]);
            if ($conflict) problem(409, 'TIME_CONFLICT', 'У вас уже есть участие в это время.');
        }
        if ($action === 'reserve') {
            execute_sql($this->db, "UPDATE invitations SET response = 'reserved', reserved_at = UTC_TIMESTAMP(6) WHERE id = ?", [$id]);
            $this->promoteReserved($r['id'], $i['user_id']);
            $current = row($this->db, 'SELECT * FROM invitations WHERE id = ?', [$id]);
            if ($current['response'] === 'reserved') notify_user($this->db, $i['user_id'], $r['id'], 'Вы в резерве', $r['title'] . ': место будет подтверждено автоматически, когда освободится.', 'reservation:' . $id, ['kind' => 'invitation', 'id' => $id]);
            if ($r['participant_limit'] !== null && $this->participantCount($r['id']) >= (int)$r['participant_limit']) notify_request_full($this->db, $r);
            notify_user($this->db, $r['author_id'], $r['id'], 'Обновились ответы участников', $r['title'] . ': проверьте отчёт в личном кабинете.', 'response:' . new_id());
            return $this->invitationView($current);
        }
        $response = ['accept' => 'accepted', 'decline' => 'declined', 'withdraw' => 'withdrawn'][$action];
        if ($action === 'withdraw') $this->cancelReservationNotices($id);
        execute_sql($this->db, 'UPDATE invitations SET response = ?, reserved_at = NULL WHERE id = ?', [$response, $id]);
        if ($action === 'withdraw' && $i['response'] === 'accepted') {
            execute_sql($this->db, 'UPDATE requests SET needs_refill = 1, updated_at = UTC_TIMESTAMP() WHERE id = ?', [$r['id']]);
            $this->promoteReserved($r['id']);
        }
        if ($action === 'accept') {
            $this->declineConflictingInvitations($i['user_id'], $r);
            if ($r['participant_limit'] !== null && $this->participantCount($r['id']) >= (int)$r['participant_limit']) execute_sql($this->db, 'UPDATE requests SET needs_refill = 0 WHERE id = ?', [$r['id']]);
        }
        notify_user($this->db, $r['author_id'], $r['id'], 'Обновились ответы участников', $r['title'] . ': проверьте отчёт в личном кабинете.', 'response:' . new_id());
        if ($action === 'accept' && $r['participant_limit'] !== null && $this->participantCount($r['id']) >= (int)$r['participant_limit']) {
            notify_request_full($this->db, $r);
        }
        return $this->invitationView(row($this->db, 'SELECT * FROM invitations WHERE id = ?', [$id]));
    }

    /** Same rules for a manual acceptance and an automatic FIFO promotion. */
    private function declineConflictingInvitations(string $userId, array $request): void
    {
        $affected = rows($this->db, "SELECT i.id, i.response, r.id AS request_id, r.author_id, r.title FROM invitations i JOIN requests r ON r.id = i.request_id WHERE i.user_id = ? AND i.response IN ('pending', 'reserved') AND r.lifecycle = 'active' AND r.id <> ? AND r.starts_at < ? AND r.ends_at > ?", [$userId, $request['id'], $request['ends_at'], $request['starts_at']]);
        foreach ($affected as $item) {
            if ($item['response'] === 'reserved') $this->cancelReservationNotices($item['id']);
            execute_sql($this->db, "UPDATE invitations SET response = 'declined', reserved_at = NULL WHERE id = ?", [$item['id']]);
            if ($item['response'] === 'reserved') notify_user($this->db, $userId, $item['request_id'], 'Резерв больше недоступен', $item['title'] . ': проверьте свои мероприятия и приглашения.', 'reservation-unavailable:' . $item['id']);
            notify_user($this->db, $item['author_id'], $item['request_id'], 'Обновились ответы участников', $item['title'] . ': проверьте отчёт в личном кабинете.', 'response:' . new_id());
        }
    }

    /** Keep history in the cabinet, but cancel obsolete unsent external copies. */
    private function cancelReservationNotices(string $invitationId): void
    {
        foreach (['max_outbox', 'email_outbox'] as $table) {
            execute_sql($this->db, "UPDATE $table o JOIN notifications n ON n.id = o.notification_id SET o.state = 'cancelled' WHERE o.state = 'pending' AND n.event_key IN (?, ?)", ['reservation:' . $invitationId, 'reservation-promoted:' . $invitationId]);
        }
    }

    /** Reconsider existing reserve after a calendar becomes usable; never alter accepted participants. */
    public function refreshScheduleReservations(?string $groupId = null): void
    {
        if (!$this->db->inTransaction()) throw new LogicException('Calendar reserve refresh requires command transaction.');
        $sql = "SELECT DISTINCT r.id FROM requests r JOIN invitations i ON i.request_id = r.id JOIN group_memberships m ON m.user_id = i.user_id WHERE r.audience = 'free' AND r.lifecycle = 'active' AND r.starts_at > UTC_TIMESTAMP() AND i.response = 'reserved'";
        $params = [];
        if ($groupId !== null) { $sql .= ' AND m.group_id = ?'; $params[] = $groupId; }
        foreach (rows($this->db, $sql . ' ORDER BY r.id', $params) as $request) {
            $before = [$this->participantCount($request['id']), $this->reservedCount($request['id'])];
            $this->promoteReserved($request['id']);
            if ($before !== [$this->participantCount($request['id']), $this->reservedCount($request['id'])]) {
                $current = $this->requestRow($request['id']);
                notify_user($this->db, $current['author_id'], $current['id'], 'Обновились ответы участников', $current['title'] . ': состав изменился после перепроверки расписания. Проверьте отчёт в личном кабинете.', 'schedule-response:' . new_id());
            }
        }
    }

    /** Must run under command_mutex in the SAME transaction as the vacancy. */
    public function promoteReserved(string $requestId, ?string $actingUserId = null): void
    {
        $request = $this->requestRow($requestId);
        if ($request['lifecycle'] !== 'active' || $this->eventStarted($request)) return;
        $count = $this->participantCount($requestId);
        $queue = rows($this->db, "SELECT i.*, u.active, a.decision FROM invitations i JOIN users u ON u.id = i.user_id JOIN group_approvals a ON a.request_id = i.request_id AND a.group_id = i.group_id WHERE i.request_id = ? AND i.response = 'reserved' ORDER BY i.reserved_at, i.id", [$requestId]);
        foreach ($queue as $item) {
            if ($this->eventStarted($request)) break;
            if ($request['participant_limit'] !== null && $count >= (int)$request['participant_limit']) break;
            $student = row($this->db, "SELECT role FROM user_roles WHERE user_id = ? AND role = 'student'", [$item['user_id']]);
            $conflict = row($this->db, "SELECT i.id FROM invitations i JOIN requests r ON r.id = i.request_id WHERE i.user_id = ? AND i.response = 'accepted' AND r.lifecycle = 'active' AND r.id <> ? AND r.starts_at < ? AND r.ends_at > ? LIMIT 1", [$item['user_id'], $requestId, $request['ends_at'], $request['starts_at']]);
            if (!(bool)$item['active'] || !$student || $item['decision'] !== 'approved' || $conflict) {
                $this->cancelReservationNotices($item['id']);
                execute_sql($this->db, "UPDATE invitations SET response = 'declined', reserved_at = NULL WHERE id = ?", [$item['id']]);
                notify_user($this->db, $item['user_id'], $requestId, 'Резерв больше недоступен', $request['title'] . ': проверьте свои мероприятия и приглашения.', 'reservation-unavailable:' . $item['id']);
                continue;
            }
            if ($request['audience'] === 'free') {
                $calendar = schedule_student_availability($this->db, $item['user_id'], $request['starts_at'], $request['ends_at']);
                // A temporarily edited/unknown calendar must not erase a student's place in reserve.
                if ($calendar['status'] !== 'free') continue;
            }
            $this->cancelReservationNotices($item['id']);
            execute_sql($this->db, "UPDATE invitations SET response = 'accepted', reserved_at = NULL WHERE id = ?", [$item['id']]);
            $count++;
            $this->declineConflictingInvitations($item['user_id'], $request);
            notify_user($this->db, $item['user_id'], $requestId, 'Место освободилось', $request['title'] . ': ваше участие автоматически подтверждено из резерва.', 'reservation-promoted:' . $item['id'], ['kind' => 'invitation', 'id' => $item['id']], $item['user_id'] !== $actingUserId);
        }
        if ($request['participant_limit'] !== null && $count >= (int)$request['participant_limit']) notify_request_full($this->db, $request);
        if ($request['participant_limit'] === null || $count >= (int)$request['participant_limit']) execute_sql($this->db, 'UPDATE requests SET needs_refill = 0 WHERE id = ?', [$requestId]);
        if ($request['participant_limit'] === null || $count < (int)$request['participant_limit']) {
            foreach (['max_outbox', 'email_outbox'] as $table) {
                execute_sql($this->db, "UPDATE $table o JOIN notifications n ON n.id = o.notification_id SET o.state = 'cancelled', o.last_error = 'CAPACITY_REOPENED' WHERE o.state = 'pending' AND n.request_id = ? AND (n.event_key = ? OR n.event_key LIKE ?)", [$requestId, 'full:' . $requestId, 'full:' . $requestId . ':%']);
            }
        }
    }
}
