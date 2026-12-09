<?php
declare(strict_types=1);
require_once __DIR__ . '/teacher-contract.php';

/**
 * Постраничный персональный отчёт автора: контакты/скрытые причины не возвращаются.
 * @param PDO $db БД мероприятий. @param array $settings Серверные source/provider.
 * @param array $input Версия/teacher/externalId/offset?/limit?; максимум 100 строк.
 * @return array{students:array,pagination:array} studentName/groupName/status/reservePosition; withdrawn показан как declined.
 * @throws ApiProblem 404 для чужой заявки; fresh teacher mapping и фактический автор проверяются до SELECT людей.
 */
function onec_teacher_responses(PDO $db, array $settings, array $input): array
{
    $teacher = onec_teacher_validate($input, ['externalId', 'offset', 'limit'], $settings);
    $externalId = integration_id($input['externalId'] ?? null, 'externalId');
    $page = onec_teacher_page($input);
    return analytics_read($db, function () use ($db, $settings, $teacher, $externalId, $page): array {
        $viewer = onec_teacher_viewer($db, $settings, $teacher);
        $request = onec_teacher_origin($db, $settings, $viewer, $teacher, $externalId);
        $total = (int)row($db, 'SELECT COUNT(*) AS n FROM invitations WHERE request_id=?', [$request['id']])['n'];
        $records = rows($db, "SELECT u.name AS studentName,g.name AS groupName,i.response,
            CASE WHEN i.response='reserved' THEN (SELECT COUNT(*) FROM invitations q WHERE q.request_id=i.request_id
                AND q.response='reserved' AND (q.reserved_at<i.reserved_at OR (q.reserved_at=i.reserved_at AND q.id<=i.id)))
                ELSE NULL END AS reserve_position FROM invitations i JOIN users u ON u.id=i.user_id
            JOIN study_groups g ON g.id=i.group_id WHERE i.request_id=? ORDER BY u.name,i.id LIMIT "
            . $page['limit'] . ' OFFSET ' . $page['offset'], [$request['id']]);
        $students = array_map(static fn(array $record): array => ['studentName' => $record['studentName'], 'groupName' => $record['groupName'],
            'status' => $record['response'] === 'withdrawn' ? 'declined' : $record['response'],
            'reservePosition' => $record['reserve_position'] === null ? null : (int)$record['reserve_position']], $records);
        return ['students' => $students, 'pagination' => $page + ['total' => $total]];
    });
}
