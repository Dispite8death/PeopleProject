<?php
declare(strict_types=1);

/** Профили участия по завершённым мероприятиям. Внутренний модуль «queries»; загружается фасадом ../participation-profiles.php. */

/**
 * Даёт администратору страницу студентов либо групп со статистикой только по завершённым заявкам.
 *
 * Читает: group_memberships, study_groups, users.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $viewer Проверенная учётка: id, name, email, roles, groupId и active; роли не берутся из тела запроса.
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции.
 * @return array{kind:string,items:array,pagination:array,scope:array} Страница администраторских карточек студентов или групп.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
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

/**
 * Строит историю одного студента с сохранёнными группами на момент приглашения и раздельными исходами.
 *
 * Читает: invitations, requests, study_groups.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $viewer Проверенная учётка: id, name, email, roles, groupId и active; роли не берутся из тела запроса.
 * @param string $id Идентификатор заявки или предмета операции, выбранный маршрутом API.
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции.
 * @return array{kind:string,student:array,summary:array,events:array,pagination:array,scope:array} Профиль одного студента и страница завершённых приглашений.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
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

/**
 * Строит историю группы, разделяя решения её представителя и ответы приглашённых студентов.
 *
 * Читает: group_approvals, invitations, requests, users.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $viewer Проверенная учётка: id, name, email, roles, groupId и active; роли не берутся из тела запроса.
 * @param string $id Идентификатор группы.
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции.
 * @return array{kind:string,group:array,summary:array,events:array,pagination:array,scope:array} Профиль группы с отдельными решениями и студенческими ответами.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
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
