<?php
declare(strict_types=1);

/** Отчёты заявок и административная аналитика. Внутренний модуль «overview»; загружается фасадом ../analytics.php. */

/**
 * Проверяет роль администратора и возвращает сводки, категории и страницу мероприятий по всем авторам.
 *
 * Читает: group_approvals, invitations, requests, users.
 *
 * @param WorkspaceService $service Сервис с текущим доверенным viewer и общим PDO; для изменений нужна внешняя транзакция.
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции.
 * @return array{filters:array,summary:array,insights:array,items:array,pagination:array} Счётчики requests/groups/students, интерпретируемые категории и страница заявок с пагинацией.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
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

/**
 * Даёт администратору подробный отчёт чужой или своей заявки только для чтения.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param WorkspaceService $service Сервис с текущим доверенным viewer и общим PDO; для изменений нужна внешняя транзакция.
 * @param string $id Идентификатор заявки или предмета операции, выбранный маршрутом API.
 * @return array Подробный request_report() с пустым request.allowedActions независимо от авторства.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function admin_request_report(WorkspaceService $service, string $id): array
{
    require_role($service->viewer, 'admin');
    return analytics_read($service->db, fn(): array => request_report($service, $service->requestRow($id), true));
}
