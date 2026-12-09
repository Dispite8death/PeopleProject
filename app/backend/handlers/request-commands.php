<?php
declare(strict_types=1);

/** Обработчики «request-commands». Изменения вызываются внутри WorkspaceService::command(); исходная основа написана пользователем. */

/**
 * Изменяет разрешённые поля своей активной заявки, сохраняет неизменные значения и применяет политику уведомлений.
 *
 * Изменяет: requests. Может записать уведомления и задания выбранного канала; сеть выполняет отдельный worker.
 *
 * @param WorkspaceService $service Сервис с текущим доверенным viewer и общим PDO; для изменений нужна внешняя транзакция.
 * @param string $id Идентификатор заявки или предмета операции, выбранный маршрутом API.
 * @param array $input Непустой PATCH {title?:string(1..160),description?:string(1..5000),location?:string(0..255),limit?:int|null}. Отсутствующий ключ сохраняет прежнее значение; location=null нормализуется в пустую строку; limit=null снимает предел, целое должно быть >=1; 0/пустая строка запрещены; ниже уже подтверждённого числа нельзя. Автор, время, вид и lifecycle этим методом не меняются.
 * @return array Актуальная заявка в формате requestView(), включая неизменённый DTO при повторе тех же значений.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function updateRequest(WorkspaceService $service, string $id, array $input): array
{
    if (!$id || !$input) problem(422, 'VALIDATION_ERROR', 'Отсутствуют необходимые данные для обновления');
    $request = $service->requestRow($id);
    if ($service->viewer['id'] !== $request['author_id']) problem(403, 'FORBIDDEN', 'Попытка получения доступа к чужой заявке с возможностью редактирования');
    if ($request['lifecycle'] !== 'active') problem(409, 'STATE_CHANGED', 'Попытка редактирования уже закрытой заявки');
    request_update_keys($input);
    $input = request_update_fields($service, $id, $input);
    $columns = request_update_columns();
    $changes = request_update_changes($request, $input, $columns);
    if (!$changes['changed']) return $service->requestView($request);
    $wasFull = $request['participant_limit'] !== null && $service->participantCount($id) >= (int)$request['participant_limit'];
    $set = 'UPDATE requests SET ' . implode(',', array_map(fn($key) => $columns[$key] . ' = ?', array_keys($input))) . ', updated_at = UTC_TIMESTAMP() WHERE id = ?';
    $service->db->prepare($set)->execute([...array_values($input), $id]);
    if (array_key_exists('limit', $input)) $service->promoteReserved($id);
    $updated = $service->requestRow($id);
    request_update_notifications($service, $updated, $changes['plansChanged']);
    if (!$wasFull && $updated['participant_limit'] !== null && $service->participantCount($id) >= (int)$updated['participant_limit']) notify_request_full($service->db, $updated);
    return $service->requestView($updated);
}

/**
 * Отменяет либо завершает свою активную заявку, прекращает устаревшие отправки и сохраняет историю ответов.
 *
 * Читает: notifications. Изменяет: email_outbox, max_outbox, requests. Может записать уведомления и задания выбранного канала; сеть выполняет отдельный worker.
 *
 * @param WorkspaceService $service Сервис с текущим доверенным viewer и общим PDO; для изменений нужна внешняя транзакция.
 * @param string $id Идентификатор заявки или предмета операции, выбранный маршрутом API.
 * @param string $action Только cancel либо complete, выбранное проверенным маршрутом; не произвольный lifecycle.
 * @return array Заявка в формате requestView() с новым lifecycle.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function changeRequestLifecycle(WorkspaceService $service, string $id, string $action): array
{
    if (!$id || !$action) {
        problem(422, 'VALIDATION_ERROR', 'Отсутствуют необходимые данные для обновления статуса заявки');
    }
    $request = $service->requestRow($id);
    if ($service->viewer['id'] !== $request['author_id']) {
        problem(403, 'FORBIDDEN', 'Попытка получения доступа к чужой заявке с возможностью редактирования');
    }
    if ($action !== 'cancel' && $action !== 'complete') {
        problem(422, 'VALIDATION_ERROR', 'Ошибка в данных - попытка использования с иными значениями');
    }

    if ($request['lifecycle'] !== 'active') {
        problem(409, 'STATE_CHANGED', 'Попытка отмены заявки вне статуса активной');
    }
    $set = 'UPDATE requests SET lifecycle = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?';
    if ($action === 'cancel') {
        $params = ['cancelled', $request['id']];
    }
    else if ($action === 'complete') {
        $params = ['completed', $request['id']];
    }
    $service->db->prepare($set)->execute($params);
    // Устаревшие приглашения/статусы не должны приходить после закрытия заявки.
    execute_sql($service->db, "UPDATE max_outbox o JOIN notifications n ON n.id = o.notification_id SET o.state = 'cancelled' WHERE n.request_id = ? AND o.state = 'pending'", [$id]);
    execute_sql($service->db, "UPDATE email_outbox o JOIN notifications n ON n.id = o.notification_id SET o.state = 'cancelled', o.last_error = 'REQUEST_CLOSED' WHERE n.request_id = ? AND o.state = 'pending'", [$id]);
    $title = $action === 'cancel' ? 'Заявка отменена' : 'Мероприятие завершено';
    foreach (request_notification_recipients($service, $id) as $recipientId) {
        notify_user($service->db, $recipientId, $id, $title, $request['title'], 'lifecycle:' . $id . ':' . $action);
    }
    // Ответы студентов сохраняются для истории, доступность действий вычисляется по lifecycle.
    return $service->requestView($service->requestRow($id));
}

/**
 * Находит участников; для прежнего approval-процесса также текущих ответственных групп.
 *
 * Читает: group_approvals, invitations, study_groups.
 *
 * @param WorkspaceService $service Сервис с текущим доверенным viewer и общим PDO; для изменений нужна внешняя транзакция.
 * @param string $id Идентификатор заявки или предмета операции, выбранный маршрутом API.
 * @return list<string> Уникальные внутренние идентификаторы участников и ответственных групп.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function request_notification_recipients(WorkspaceService $service, string $id): array
{
    $recipients = rows($service->db, "SELECT user_id AS recipient_id FROM invitations WHERE request_id = ?
        UNION SELECT COALESCE(g.curator_id, g.leader_id) AS recipient_id FROM group_approvals a
        JOIN study_groups g ON g.id = a.group_id JOIN requests r ON r.id=a.request_id
        WHERE a.request_id = ? AND r.workflow <> 'direct'", [$id, $id]);
    return array_values(array_filter(array_column($recipients, 'recipient_id'), static fn($value) => $value !== null));
}

/**
 * Записывает событие правки заявки; внешняя рассылка допускается только для фактического изменения места.
 *
 * Может записать уведомления и задания выбранного канала; сеть выполняет отдельный worker.
 *
 * @param WorkspaceService $service Сервис с текущим доверенным viewer и общим PDO; для изменений нужна внешняя транзакция.
 * @param array $request Запись requests из БД: id, author_id, lifecycle, starts_at, ends_at, participant_limit и содержимое заявки.
 * @param bool $plansChanged true только при фактическом изменении места, влияющем на планы участников.
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 */
function request_update_notifications(WorkspaceService $service, array $request, bool $plansChanged): void
{
    $eventKey = ($plansChanged ? 'plans-updated:' : 'updated:') . $request['id'] . ':' . new_id();
    $title = $plansChanged ? 'Изменилось место мероприятия' : 'Обновлена информация о заявке';
    $text = $plansChanged ? $request['title'] . ': новое место — ' . ($request['location'] !== '' ? $request['location'] : 'уточняется') . '.' : $request['title'];
    foreach (request_notification_recipients($service, $request['id']) as $recipientId) notify_user($service->db, $recipientId, $request['id'], $title, $text, $eventKey);
}
