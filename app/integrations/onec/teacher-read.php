<?php
declare(strict_types=1);
require_once __DIR__ . '/teacher-contract.php';

/**
 * Список только origin данного source/teacher и фактического автора; не весь workspace преподавателя.
 * @param PDO $db БД. @param array $settings Серверный source. @param array $input Версия/teacher/offset?/limit?/lifecycle?.
 * @return array{requests:array,pagination:array,totals:array} Узкие DTO и все source/UUID/author totals вне фильтра страницы.
 * @throws ApiProblem При неверном фильтре/странице/снятой роли. БД не изменяет.
 */
function onec_teacher_query(PDO $db, array $settings, array $input): array
{
    $teacher = onec_teacher_validate($input, ['offset', 'limit', 'lifecycle'], $settings);
    $viewer = onec_teacher_viewer($db, $settings, $teacher);
    $page = onec_teacher_page($input);
    $filter = $input['lifecycle'] ?? null;
    if (array_key_exists('lifecycle', $input) && !in_array($filter, ['active', 'cancelled', 'completed'], true)) {
        problem(422, 'VALIDATION_ERROR', 'Неизвестное состояние заявки.');
    }
    return analytics_read($db, function () use ($db, $settings, $teacher, $viewer, $page, $filter): array {
        $where = ' WHERE x.provider_id=? AND x.instructor_external_id=? AND r.author_id=?';
        $params = [$settings['source'], $teacher, $viewer['id']];
        $from = ' FROM integration_requests x JOIN requests r ON r.id=x.request_id';
        $totals = analytics_counts(row($db, "SELECT COUNT(*) AS total,COALESCE(SUM(r.lifecycle='active'),0) AS active,
            COALESCE(SUM(r.lifecycle='cancelled'),0) AS cancelled,COALESCE(SUM(r.lifecycle='completed'),0) AS completed"
            . $from . $where, $params));
        if ($filter !== null) {
            $where .= ' AND r.lifecycle=?';
            $params[] = $filter;
        }
        $total = (int)row($db, 'SELECT COUNT(*) AS n' . $from . $where, $params)['n'];
        $records = rows($db, 'SELECT r.*,x.external_id' . $from . $where . ' ORDER BY r.created_at DESC,r.id LIMIT '
            . $page['limit'] . ' OFFSET ' . $page['offset'], $params);
        $service = new WorkspaceService($db, $viewer);
        return ['requests' => array_map(fn(array $request): array => onec_teacher_request_dto($service, $request), $records),
            'pagination' => $page + ['total' => $total], 'totals' => $totals];
    });
}

/**
 * Сводка только своей заявки: группы рассылки, студенческие счётчики и резерв без контактов.
 * @param PDO $db БД. @param array $settings source/provider. @param array $input Версия/teacher/externalId.
 * @return array{request:array,summary:array,groups:array} Summary совпадает с прежним request_report_summary().
 * @throws ApiProblem 404 для чужого ID, 422/403 при неизвестной/отозванной личности.
 */
function onec_teacher_detail(PDO $db, array $settings, array $input): array
{
    $teacher = onec_teacher_validate($input, ['externalId'], $settings);
    $externalId = integration_id($input['externalId'] ?? null, 'externalId');
    return analytics_read($db, function () use ($db, $settings, $teacher, $externalId): array {
        $viewer = onec_teacher_viewer($db, $settings, $teacher);
        $request = onec_teacher_origin($db, $settings, $viewer, $teacher, $externalId);
        $groups = onec_teacher_group_counts($db, $settings, $request['id']);
        $dto = onec_teacher_request_dto(new WorkspaceService($db, $viewer), $request);
        $dto['description'] = $request['description'];
        $summary = request_report_summary($db, $request);
        if (($request['workflow'] ?? 'approval') === 'direct') {
            $summary['groups'] = ['total' => (int)row($db, 'SELECT COUNT(*) AS n FROM group_approvals WHERE request_id=?', [$request['id']])['n']];
        }
        return ['request' => $dto, 'summary' => $summary, 'groups' => $groups];
    });
}

/**
 * Явный allowlist публичных полей teacherAPI, не широкое requestView/workspace.
 * @param WorkspaceService $service Проверенный учитель. @param array $request Requests + external_id.
 * @return array Узкая карточка, без ФИО/почт/authorId/локальных groupIds.
 */
function onec_teacher_request_dto(WorkspaceService $service, array $request): array
{
    $view = $service->requestView($request);
    $fields = ['title', 'type', 'location', 'startsAt', 'endsAt', 'audience', 'limit', 'lifecycle', 'recruitment',
        'participantCount', 'reservedCount', 'allowedActions'];
    return ['externalId' => $request['external_id'], 'requestId' => $request['id'], 'workflow' => $request['workflow'] ?? 'approval']
        + array_intersect_key($view, array_flip($fields));
}

/**
 * Детальная группировка фактически разосланных приглашений; direct не называется согласованием.
 * @param PDO $db БД. @param array $settings groupProvider. @param string $requestId Уже проверенная собственная заявка.
 * @return list<array> externalId/name/counts total,pending,accepted,reserved,declined; максимум 1000 групп, без ответственных/контактов.
 * Legacy target-группы учитываются для истории, но новые direct-группы получаются из личных invitations.
 */
function onec_teacher_group_counts(PDO $db, array $settings, string $requestId): array
{
    $groups = rows($db, "SELECT d.external_id,g.name,COUNT(i.id) AS total,
        COALESCE(SUM(i.response='pending'),0) AS pending,COALESCE(SUM(i.response='accepted'),0) AS accepted,
        COALESCE(SUM(i.response='reserved'),0) AS reserved,COALESCE(SUM(i.response IN ('declined','withdrawn')),0) AS declined
        FROM study_groups g JOIN (SELECT group_id FROM invitations WHERE request_id=?
            UNION SELECT group_id FROM group_approvals WHERE request_id=?) targets ON targets.group_id=g.id
        LEFT JOIN directory_groups d ON d.group_id=g.id AND d.provider_id=?
        LEFT JOIN invitations i ON i.group_id=g.id AND i.request_id=?
        GROUP BY g.id,g.name,d.external_id ORDER BY g.name,g.id LIMIT 1000", [$requestId, $requestId, $settings['groupProvider'], $requestId]);
    return array_map(static fn(array $group): array => ['externalId' => $group['external_id'], 'name' => $group['name'],
        'counts' => array_map('intval', array_intersect_key($group, array_flip(['total', 'pending', 'accepted', 'reserved', 'declined'])))], $groups);
}
