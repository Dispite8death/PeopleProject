<?php
declare(strict_types=1);
require_once __DIR__ . '/analytics.php';

/** These read-only profiles describe saved answers, never attendance or personal ratings. */
function participation_profile_scope(): array
{
    return ['lifecycle' => 'completed', 'excludedLifecycles' => ['active', 'cancelled'],
        'attendanceConfirmed' => false, 'declinesMayIncludeAutomatic' => true,
        'reservationIsNotNoResponse' => true, 'historicalGroupSource' => 'invitations.group_id'];
}

function participation_profile_query(array $input, bool $list = false): array
{
    reject_unknown_fields($input, $list ? ['kind', 'search', 'page', 'perPage'] : ['page', 'perPage']);
    $filters = ['page' => analytics_positive_int($input, 'page', 1, 100000),
        'perPage' => analytics_positive_int($input, 'perPage', 20, 100)];
    if (!$list) return $filters;
    $kind = $input['kind'] ?? 'students';
    if (!is_string($kind) || !in_array($kind, ['students', 'groups'], true)) {
        problem(422, 'VALIDATION_ERROR', 'Выберите вид профилей.', ['kind' => 'Допустимы students или groups.']);
    }
    $search = $input['search'] ?? '';
    if (!is_string($search) || !mb_check_encoding($search, 'UTF-8') || mb_strlen(trim($search)) > 200 || preg_match('/[\x00-\x1f\x7f]/', $search)) {
        problem(422, 'VALIDATION_ERROR', 'Проверьте строку поиска.', ['search' => 'Не более 200 символов без управляющих знаков.']);
    }
    return $filters + ['kind' => $kind, 'search' => trim($search)];
}

function participation_profile_pagination(array $filters, int $total): array
{
    return ['page' => $filters['page'], 'perPage' => $filters['perPage'], 'total' => $total,
        'pages' => max(1, (int)ceil($total / $filters['perPage']))];
}

function participation_profile_pattern(string $search): string
{
    return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
}

function participation_profile_id(string $id): void
{
    if (!preg_match('/^[A-Za-z0-9_-]{1,36}$/D', $id)) problem(404, 'NOT_FOUND', 'Профиль не найден.');
}

/** Declined is the combined refusal total; withdrawn remains separately inspectable. */
function participation_response_sql(): string
{
    return "COUNT(*) AS total, SUM(i.response='accepted') AS accepted,
        SUM(i.response IN ('declined','withdrawn')) AS declined,
        SUM(i.response='declined') AS declined_only, SUM(i.response='withdrawn') AS withdrawn,
        SUM(i.response='pending') AS pending, SUM(i.response='reserved') AS reserved";
}

function participation_response_counts(?array $record): array
{
    $record ??= [];
    return ['total' => (int)($record['total'] ?? 0), 'accepted' => (int)($record['accepted'] ?? 0),
        'declined' => (int)($record['declined'] ?? 0), 'declinedOnly' => (int)($record['declined_only'] ?? 0),
        'withdrawn' => (int)($record['withdrawn'] ?? 0), 'pending' => (int)($record['pending'] ?? 0),
        'reserved' => (int)($record['reserved'] ?? 0)];
}

function participation_decision_counts(?array $record): array
{
    $record ??= [];
    return ['total' => (int)($record['decisions_total'] ?? 0), 'approved' => (int)($record['approved'] ?? 0),
        'rejected' => (int)($record['rejected'] ?? 0), 'pending' => (int)($record['decisions_pending'] ?? 0)];
}

function participation_student_view(array $record): array
{
    return ['id' => $record['id'], 'name' => $record['name'], 'active' => (bool)$record['active'],
        'currentGroup' => ($record['current_group_id'] ?? null) === null ? null
            : ['id' => $record['current_group_id'], 'name' => $record['current_group_name']],
        'summary' => participation_response_counts($record)];
}

function participation_group_view(array $record): array
{
    return ['id' => $record['id'], 'name' => $record['name'], 'faculty' => $record['faculty'], 'status' => $record['status'],
        'summary' => ['decisions' => participation_decision_counts($record), 'students' => participation_response_counts($record)]];
}

function participation_student_source(): string
{
    return " FROM users u LEFT JOIN group_memberships m ON m.user_id=u.id
        LEFT JOIN study_groups g ON g.id=m.group_id
        LEFT JOIN (SELECT i.user_id, " . participation_response_sql() . " FROM invitations i
            JOIN requests r ON r.id=i.request_id WHERE r.lifecycle='completed' GROUP BY i.user_id) s ON s.user_id=u.id";
}

function participation_student_eligible(): string
{
    return "(EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id=u.id AND ur.role='student')
        OR EXISTS (SELECT 1 FROM invitations history WHERE history.user_id=u.id))";
}

function participation_group_source(): string
{
    return " FROM study_groups g
        LEFT JOIN (SELECT a.group_id, COUNT(*) AS decisions_total, SUM(a.decision='approved') AS approved,
            SUM(a.decision='rejected') AS rejected, SUM(a.decision='pending') AS decisions_pending
            FROM group_approvals a JOIN requests r ON r.id=a.request_id
            WHERE r.lifecycle='completed' GROUP BY a.group_id) d ON d.group_id=g.id
        LEFT JOIN (SELECT i.group_id, " . participation_response_sql() . " FROM invitations i
            JOIN requests r ON r.id=i.request_id WHERE r.lifecycle='completed' GROUP BY i.group_id) s ON s.group_id=g.id";
}

function participation_profiles(PDO $db, array $viewer, array $input): array
{
    require_role($viewer, 'admin');
    $filters = participation_profile_query($input, true);
    return analytics_read($db, function () use ($db, $filters): array {
        $students = $filters['kind'] === 'students';
        $where = $students ? ' WHERE ' . participation_student_eligible() : ' WHERE 1=1';
        $params = [];
        if ($filters['search'] !== '') {
            $where .= $students ? " AND (u.name LIKE ? ESCAPE '!' OR g.name LIKE ? ESCAPE '!' OR u.id LIKE ? ESCAPE '!')"
                : " AND (g.name LIKE ? ESCAPE '!' OR g.faculty LIKE ? ESCAPE '!' OR g.id LIKE ? ESCAPE '!')";
            $params = array_fill(0, 3, participation_profile_pattern($filters['search']));
        }
        $base = $students ? ' FROM users u LEFT JOIN group_memberships m ON m.user_id=u.id LEFT JOIN study_groups g ON g.id=m.group_id'
            : ' FROM study_groups g';
        $total = (int)row($db, 'SELECT COUNT(*) AS n' . $base . $where, $params)['n'];
        $offset = ($filters['page'] - 1) * $filters['perPage'];
        $select = $students ? 'SELECT u.id,u.name,u.active,g.id AS current_group_id,g.name AS current_group_name,s.*' . participation_student_source()
            : 'SELECT g.*,d.decisions_total,d.approved,d.rejected,d.decisions_pending,s.total,s.accepted,s.declined,s.declined_only,s.withdrawn,s.pending,s.reserved' . participation_group_source();
        $records = rows($db, $select . $where . ($students ? ' ORDER BY u.name,u.id' : ' ORDER BY g.name,g.id') . " LIMIT {$filters['perPage']} OFFSET $offset", $params);
        return ['kind' => $filters['kind'], 'items' => array_map($students ? 'participation_student_view' : 'participation_group_view', $records),
            'pagination' => participation_profile_pagination($filters, $total), 'scope' => participation_profile_scope()];
    });
}

function participation_student_profile(PDO $db, array $viewer, string $id, array $input = []): array
{
    require_role($viewer, 'admin');
    participation_profile_id($id);
    $filters = participation_profile_query($input);
    return analytics_read($db, function () use ($db, $id, $filters): array {
        $record = row($db, 'SELECT u.id,u.name,u.active,g.id AS current_group_id,g.name AS current_group_name,s.*'
            . participation_student_source() . ' WHERE u.id=? AND ' . participation_student_eligible(), [$id]);
        if (!$record) problem(404, 'NOT_FOUND', 'Профиль студента не найден.');
        $student = participation_student_view($record);
        $offset = ($filters['page'] - 1) * $filters['perPage'];
        $events = array_map(static fn($r) => ['invitationId' => $r['invitation_id'], 'requestId' => $r['id'],
            'title' => $r['title'], 'type' => $r['type'], 'startsAt' => str_replace(' ', 'T', $r['starts_at']) . 'Z',
            'endsAt' => str_replace(' ', 'T', $r['ends_at']) . 'Z', 'lifecycle' => 'completed',
            'group' => ['id' => $r['group_id'], 'name' => $r['group_name']], 'response' => $r['response']],
            rows($db, "SELECT r.id,r.title,r.type,r.starts_at,r.ends_at,i.id AS invitation_id,i.response,i.group_id,g.name AS group_name
                FROM invitations i JOIN requests r ON r.id=i.request_id JOIN study_groups g ON g.id=i.group_id
                WHERE i.user_id=? AND r.lifecycle='completed' ORDER BY r.ends_at DESC,r.id DESC
                LIMIT {$filters['perPage']} OFFSET $offset", [$id]));
        return ['kind' => 'student', 'student' => $student, 'summary' => $student['summary'], 'events' => $events,
            'pagination' => participation_profile_pagination($filters, $student['summary']['total']), 'scope' => participation_profile_scope()];
    });
}

function participation_group_profile(PDO $db, array $viewer, string $id, array $input = []): array
{
    require_role($viewer, 'admin');
    participation_profile_id($id);
    $filters = participation_profile_query($input);
    return analytics_read($db, function () use ($db, $id, $filters): array {
        $record = row($db, 'SELECT g.*,d.decisions_total,d.approved,d.rejected,d.decisions_pending,s.total,s.accepted,s.declined,s.declined_only,s.withdrawn,s.pending,s.reserved'
            . participation_group_source() . ' WHERE g.id=?', [$id]);
        if (!$record) problem(404, 'NOT_FOUND', 'Профиль группы не найден.');
        $group = participation_group_view($record);
        $offset = ($filters['page'] - 1) * $filters['perPage'];
        $total = (int)row($db, "SELECT COUNT(*) AS n FROM requests r JOIN
            (SELECT request_id FROM group_approvals WHERE group_id=? UNION SELECT request_id FROM invitations WHERE group_id=?) history ON history.request_id=r.id
            WHERE r.lifecycle='completed'", [$id, $id])['n'];
        $records = rows($db, "SELECT r.id,r.title,r.type,r.starts_at,r.ends_at,a.decision,a.decided_by,a.decided_role,u.name AS decided_name,
            stats.total,stats.accepted,stats.declined,stats.declined_only,stats.withdrawn,stats.pending,stats.reserved
            FROM requests r JOIN (SELECT request_id FROM group_approvals WHERE group_id=? UNION SELECT request_id FROM invitations WHERE group_id=?) history ON history.request_id=r.id
            LEFT JOIN group_approvals a ON a.request_id=r.id AND a.group_id=? LEFT JOIN users u ON u.id=a.decided_by
            LEFT JOIN (SELECT i.request_id," . participation_response_sql() . " FROM invitations i WHERE i.group_id=? GROUP BY i.request_id) stats ON stats.request_id=r.id
            WHERE r.lifecycle='completed' ORDER BY r.ends_at DESC,r.id DESC LIMIT {$filters['perPage']} OFFSET $offset", [$id,$id,$id,$id]);
        $events = array_map(static fn($r) => ['requestId' => $r['id'], 'title' => $r['title'], 'type' => $r['type'],
            'startsAt' => str_replace(' ', 'T', $r['starts_at']) . 'Z', 'endsAt' => str_replace(' ', 'T', $r['ends_at']) . 'Z',
            'lifecycle' => 'completed', 'decision' => $r['decision'],
            'decidedBy' => $r['decided_by'] === null ? null : ['id' => $r['decided_by'], 'name' => $r['decided_name'], 'role' => $r['decided_role']],
            'students' => participation_response_counts($r)], $records);
        return ['kind' => 'group', 'group' => $group, 'summary' => $group['summary'], 'events' => $events,
            'pagination' => participation_profile_pagination($filters, $total), 'scope' => participation_profile_scope()];
    });
}
