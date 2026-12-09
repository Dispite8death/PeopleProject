<?php
declare(strict_types=1);
require_once __DIR__ . '/support.php';

/**
 * Определяет разрешённость внешнего события для канала и получателя по чистой политике без обращения к БД.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param string $channel Один канал email, max или none; параллельная доставка в два канала не выполняется.
 * @param string $eventKey Устойчивый ключ доменного события для дедупликации и проверки политики.
 * @param ?string $requestId Внутренний идентификатор заявки, а не идентификатор HTTP-запроса.
 * @param string $recipientId Внутренний идентификатор получателя.
 * @param ?string $authorId Идентификатор автора заявки либо null для уведомления без заявки.
 * @param bool $responsible Признак текущего назначения ответственным за согласование группы.
 * @return bool true означает успешную проверку/обработку; false — отсутствие разрешённого результата.
 */
function notification_external_policy(string $channel, string $eventKey, ?string $requestId, string $recipientId, ?string $authorId, bool $responsible = false): bool
{
    if (!in_array($channel, ['email', 'max'], true)) return false;
    if ($requestId === null) return true; // Non-request account/system notifications.
    if (str_starts_with($eventKey, 'approval:')) return $responsible;
    if (str_starts_with($eventKey, 'invitation:')) return true;
    if (str_starts_with($eventKey, 'full:')) return $recipientId === $authorId;
    // Автор видит решения и отдельные ответы в кабинете; внешняя рассылка по каждому ответу не нужна.
    if ($recipientId === $authorId) return false;
    if (str_starts_with($eventKey, 'plans-updated:')) return true;
    if (str_starts_with($eventKey, 'lifecycle:' . $requestId . ':cancel')) return $eventKey === 'lifecycle:' . $requestId . ':cancel';
    if ($eventKey === 'lifecycle:' . $requestId . ':complete') return $channel === 'max' || $responsible;
    // Автоматическое изменение нужно сообщить: студент сам его не выполнял.
    if (str_starts_with($eventKey, 'reservation-promoted:') || str_starts_with($eventKey, 'reservation-unavailable:')) return true;
    return false;
}

/**
 * Повторно проверяет актуальное состояние заявки, ответа, роли и назначения перед внешней отправкой.
 *
 * Читает: group_approvals, invitations, requests, study_groups.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $userId Внутренний идентификатор пользователя платформы, не MAX-id и не внешний логин.
 * @param ?string $requestId Внутренний идентификатор заявки, а не идентификатор HTTP-запроса.
 * @param string $eventKey Устойчивый ключ доменного события для дедупликации и проверки политики.
 * @param string $channel Один канал email, max или none; параллельная доставка в два канала не выполняется.
 * @return bool true означает успешную проверку/обработку; false — отсутствие разрешённого результата.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function notification_external_allowed(PDO $db, string $userId, ?string $requestId, string $eventKey, string $channel): bool
{
    if ($requestId === null) return notification_external_policy($channel, $eventKey, null, $userId, null);
    $request = row($db, 'SELECT author_id,workflow FROM requests WHERE id = ?', [$requestId]);
    if (!$request) return false;
    $responsible = $request['workflow'] !== 'direct' && row($db, 'SELECT a.id FROM group_approvals a JOIN study_groups g ON g.id = a.group_id WHERE a.request_id = ? AND COALESCE(g.curator_id, g.leader_id) = ? LIMIT 1', [$requestId, $userId]) !== null;
    if (!notification_external_policy($channel, $eventKey, $requestId, $userId, $request['author_id'], $responsible)) return false;
    $invitation = row($db, 'SELECT id, response FROM invitations WHERE request_id = ? AND user_id = ?', [$requestId, $userId]);
    if (str_starts_with($eventKey, 'full:')) return true; // Author acting in their organizer role.
    if (str_starts_with($eventKey, 'approval:')) {
        return row($db, "SELECT a.id FROM group_approvals a JOIN study_groups g ON g.id = a.group_id WHERE a.request_id = ? AND a.decision = 'pending' AND COALESCE(g.curator_id,g.leader_id) = ? AND CONCAT('approval:',a.request_id,':',a.group_id) = ?", [$requestId,$userId,$eventKey]) !== null;
    }
    if (str_starts_with($eventKey, 'invitation:')) return ($invitation['response'] ?? null) === 'pending';
    if (str_starts_with($eventKey, 'reservation-promoted:')) return $invitation !== null
        && $eventKey === 'reservation-promoted:' . $invitation['id'] && $invitation['response'] === 'accepted';
    // После автоматического отказа разрешено одно объяснение причины исключения.
    if (str_starts_with($eventKey, 'reservation-unavailable:')) return $invitation !== null
        && $eventKey === 'reservation-unavailable:' . $invitation['id'] && $invitation['response'] === 'declined';
    if ($invitation && in_array($invitation['response'], ['declined', 'withdrawn'], true)) return false;
    if ($eventKey === 'lifecycle:' . $requestId . ':complete') return $responsible
        || ($invitation !== null && in_array($invitation['response'], ['accepted', 'reserved'], true));
    return $responsible || ($invitation !== null && in_array($invitation['response'], ['pending', 'accepted', 'reserved'], true));
}

/**
 * Отменяет ожидающие email/MAX-задания, запрещённые действующей политикой, не трогая историю и уже доставленные сообщения.
 *
 * Читает: command_mutex, notifications.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @return array{email:int,max:int} Количество отменённых pending-заданий каждого канала; история уведомлений сохраняется.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function notification_cancel_disallowed_pending(PDO $db): array
{
    $owned = !$db->inTransaction();
    if ($owned) $db->beginTransaction();
    try {
        row($db, 'SELECT id FROM command_mutex WHERE id = 1 FOR UPDATE');
        $counts = ['email' => 0, 'max' => 0];
        foreach (['email' => 'email_outbox', 'max' => 'max_outbox'] as $channel => $table) {
            foreach (rows($db, "SELECT o.id,n.user_id,n.request_id,n.event_key FROM $table o JOIN notifications n ON n.id=o.notification_id WHERE o.state='pending' ORDER BY o.id") as $item) {
                if (notification_external_allowed($db,$item['user_id'],$item['request_id'],$item['event_key'],$channel)) continue;
                execute_sql($db,"UPDATE $table SET state='cancelled',last_error='POLICY_SUPPRESSED' WHERE id=? AND state='pending'",[$item['id']]);
                $counts[$channel]++;
            }
        }
        if ($owned) $db->commit();
        return $counts;
    } catch (Throwable $e) {
        if ($owned && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
