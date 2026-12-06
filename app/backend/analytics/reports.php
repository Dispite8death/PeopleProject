<?php
declare(strict_types=1);

/** Отчёты заявок и административная аналитика. Внутренний модуль «reports»; загружается фасадом ../analytics.php. */

/**
 * Выполняет несколько чтений отчёта в согласованном снимке, сохраняя уже открытую внешнюю транзакцию.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param callable $operation Операция без аргументов; её результат возвращается, исключение откатывает собственную транзакцию.
 * @return mixed Результат переданной операции без дополнительного преобразования.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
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

/**
 * Преобразует nullable результаты агрегатного SELECT в целочисленные счётчики ответов.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $record Строка внутреннего SELECT/агрегации; ожидаемые столбцы читаются по явным ключам ниже.
 * @return array<string,int> Те же имена агрегатов SELECT с приведением каждого значения к int.
 */
function analytics_counts(array $record): array
{
    return array_map(static fn($value): int => (int)$value, $record);
}

/**
 * Считает решения групп, ответы студентов и резерв конкретной заявки без смешения этих показателей.
 *
 * Читает: group_approvals, invitations.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $request Запись requests из БД: id, author_id, lifecycle, starts_at, ends_at, participant_limit и содержимое заявки.
 * @return array{groups:array,students:array,capacity:array} groups: total/pending/approved/rejected; students: total/pending/accepted/reserved/declined; capacity: limit/accepted/remaining/full.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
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

/**
 * Строит краткий и подробный отчёт заявки с решениями групп и персональными ответами студентов.
 *
 * Читает: group_approvals, invitations, study_groups, users.
 *
 * @param WorkspaceService $service Сервис с текущим доверенным viewer и общим PDO; для изменений нужна внешняя транзакция.
 * @param array $request Запись requests из БД: id, author_id, lifecycle, starts_at, ends_at, participant_limit и содержимое заявки.
 * @param bool $readOnly true запрещает показывать изменяющие действия в административном отчёте.
 * @return array{request:array,author:string,authorId:string,approvals:array,responses:array,summary:array} DTO заявки, имя автора, решения групп, ответы студентов и request_report_summary().
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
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
