<?php
declare(strict_types=1);

/** Обработка очереди email с повторной проверкой политики и квоты. Внутренний модуль «policy»; загружается фасадом ../email-delivery.php. */

/**
 * Выполняет короткое изменение email-очереди под общей блокировкой, не удерживая её во время сетевой отправки.
 *
 * Читает: command_mutex.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param callable $operation Операция без аргументов; её результат возвращается, исключение откатывает собственную транзакцию.
 * @return mixed Результат переданной операции без дополнительного преобразования.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function email_atomic(PDO $db, callable $operation): mixed
{
    if ($db->inTransaction()) return $operation();
    $db->beginTransaction();
    try {
        row($db, 'SELECT id FROM command_mutex WHERE id = 1 FOR UPDATE');
        $result = $operation();
        $db->commit();
        return $result;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

/**
 * Проверяет, что событие email ещё соответствует текущей заявке, ответу, сроку начала и полномочиям получателя.
 *
 * Читает: group_approvals, invitations, requests, study_groups, user_roles.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $item Строка задания доставки с идентификаторами, состоянием, попытками и контекстом уведомления.
 * @return bool true означает успешную проверку/обработку; false — отсутствие разрешённого результата.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function email_notification_current(PDO $db, array $item): bool
{
    if (!notification_external_allowed($db, $item['user_id'], $item['request_id'], $item['notification_event'], 'email')) return false;
    if ($item['request_id'] === null) return true;
    $request = row($db, 'SELECT id, lifecycle, author_id, participant_limit, starts_at FROM requests WHERE id = ?', [$item['request_id']]);
    if (!$request) return false;
    $event = $item['notification_event'];
    if ($request['lifecycle'] !== 'active' && !str_starts_with($event, 'lifecycle:' . $request['id'] . ':')) return false;
    if ((str_starts_with($event, 'approval:') || str_starts_with($event, 'invitation:'))
        && new DateTimeImmutable($request['starts_at'], new DateTimeZone('UTC')) <= new DateTimeImmutable('now', new DateTimeZone('UTC'))) return false;
    if (str_starts_with($event, 'full:')) {
        $accepted = (int)row($db, "SELECT COUNT(*) AS n FROM invitations WHERE request_id = ? AND response = 'accepted'", [$request['id']])['n'];
        if ($request['participant_limit'] === null || $accepted < (int)$request['participant_limit']) return false;
    }
    if (str_starts_with($event, 'approval:')) {
        return row($db, "SELECT a.id FROM group_approvals a JOIN study_groups g ON g.id = a.group_id WHERE a.request_id = ? AND a.decision = 'pending' AND COALESCE(g.curator_id, g.leader_id) = ? AND CONCAT('approval:', a.request_id, ':', a.group_id) = ?", [$request['id'], $item['user_id'], $event]) !== null;
    }
    if (str_starts_with($event, 'invitation:')) {
        return row($db, "SELECT i.id FROM invitations i JOIN group_approvals a ON a.request_id = i.request_id AND a.group_id = i.group_id JOIN user_roles ur ON ur.user_id = i.user_id AND ur.role = 'student' WHERE i.request_id = ? AND i.user_id = ? AND i.response = 'pending' AND a.decision = 'approved'", [$request['id'], $item['user_id']]) !== null;
    }
    // Личное сообщение об участии устаревает после повышения из резерва или выхода.
    // Сначала проверяем точный префикс и приглашение, затем общий путь уведомлений автора.
    foreach (['reservation:' => 'reserved', 'reservation-promoted:' => 'accepted'] as $prefix => $response) {
        if (str_starts_with($event, $prefix)) {
            return row($db, 'SELECT id FROM invitations WHERE id = ? AND request_id = ? AND user_id = ? AND response = ?',
                [substr($event, strlen($prefix)), $request['id'], $item['user_id'], $response]) !== null;
        }
    }
    if ($request['author_id'] === $item['user_id']) return true;
    return row($db, 'SELECT id FROM invitations WHERE request_id = ? AND user_id = ?', [$request['id'], $item['user_id']]) !== null
        || row($db, 'SELECT a.id FROM group_approvals a JOIN study_groups g ON g.id = a.group_id WHERE a.request_id = ? AND COALESCE(g.curator_id, g.leader_id) = ?', [$request['id'], $item['user_id']]) !== null;
}
