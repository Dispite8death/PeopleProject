<?php
declare(strict_types=1);
require_once __DIR__ . '/support.php';
require_once __DIR__ . '/notification-preferences.php';
require_once __DIR__ . '/max-action-ui.php';
require_once __DIR__ . '/notification-policy.php';
require_once __DIR__ . '/notification-recipient.php';

/**
 * Записывает событие в личную историю и, если оно разрешено политикой, ставит доставку ровно в выбранный канал.
 *
 * Читает: max_links, notifications, users. Изменяет: email_outbox, max_outbox, notifications.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $userId Внутренний идентификатор пользователя платформы, не MAX-id и не внешний логин.
 * @param ?string $requestId Внутренний идентификатор заявки, а не идентификатор HTTP-запроса.
 * @param string $title Краткий заголовок уведомления без списка чужих ответов.
 * @param string $text Человеческий текст события/ответа; не пароль и не секрет авторизации.
 * @param string $eventKey Устойчивый ключ доменного события для дедупликации и проверки политики.
 * @param ?array $actionContext Проверяемый конверт кнопки kind/id; null означает обычное уведомление без действия.
 * @param bool $external Разрешить внешнюю постановку после проверки политики; личная история сохраняется независимо.
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function notify_user(PDO $db, string $userId, ?string $requestId, string $title, string $text, string $eventKey, ?array $actionContext = null, bool $external = true): void
{
    if (row($db, 'SELECT id FROM notifications WHERE user_id = ? AND event_key = ?', [$userId, $eventKey])) return;
    $id = new_id();
    execute_sql($db, 'INSERT INTO notifications (id, user_id, request_id, event_key, title, text) VALUES (?, ?, ?, ?, ?, ?)', [$id, $userId, $requestId, $eventKey, $title, $text]);
    if (!$external) return;
    $channel = notification_channel($db, $userId);
    if (!notification_external_allowed($db, $userId, $requestId, $eventKey, $channel)) return;
    if ($channel === 'max') {
        $link = row($db, 'SELECT l.max_user_id FROM max_links l JOIN users u ON u.id = l.user_id WHERE l.user_id = ? AND l.enabled = 1 AND u.active = 1 AND u.directory_enabled = 1', [$userId]);
        if ($link) {
            $context = max_ui_action_context($actionContext);
            $message = max_notification_message($db, ['id' => $id, 'user_id' => $userId, 'request_id' => $requestId, 'title' => $title, 'text' => $text], $link['max_user_id'], $context);
            $snapshot = $context === null ? $message['attachments'] : ['version' => 1, 'action' => $context, 'attachments' => $message['attachments']];
            execute_sql($db, 'INSERT INTO max_outbox (id, event_key, user_id, notification_id, max_user_id, text, attachments_json) VALUES (?, ?, ?, ?, ?, ?, ?)', [new_id(), 'notification:' . $id, $userId, $id, $link['max_user_id'], $message['text'], json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        }
    } elseif ($channel === 'email' && mail_configured()) {
        $recipient = row($db, 'SELECT email FROM users WHERE id = ? AND active = 1 AND directory_enabled = 1', [$userId]);
        $email = $recipient ? notification_recipient_email($db, $userId, $recipient['email']) : null;
        if ($email !== null) {
            execute_sql($db, 'INSERT INTO email_outbox (id, event_key, user_id, notification_id, recipient_email) VALUES (?, ?, ?, ?, ?)', [new_id(), 'notification:' . $id, $userId, $id, $email]);
        }
    }
}

/**
 * Возобновляет только ещё не отправленное уведомление о полном наборе после временного освобождения мест.
 *
 * Читает: notifications.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $request Запись requests из БД: id, author_id, lifecycle, starts_at, ends_at, participant_limit и содержимое заявки.
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function notification_resume_unseen_full(PDO $db, array $request): void
{
    $channel = notification_channel($db, $request['author_id']);
    if (!in_array($channel, ['email', 'max'], true)) return;
    $key = 'full:' . $request['id'];
    foreach (['email_outbox', 'max_outbox'] as $table) {
        if (row($db, "SELECT o.id FROM $table o JOIN notifications n ON n.id=o.notification_id WHERE n.user_id=? AND n.request_id=? AND (n.event_key=? OR n.event_key LIKE ?) AND o.state IN ('sent','sending','uncertain') LIMIT 1", [$request['author_id'],$request['id'],$key,$key.':%'])) return;
    }
    $table = $channel === 'email' ? 'email_outbox' : 'max_outbox';
    foreach (rows($db, "SELECT o.id,n.event_key FROM $table o JOIN notifications n ON n.id=o.notification_id WHERE n.user_id=? AND n.request_id=? AND (n.event_key=? OR n.event_key LIKE ?) AND o.state='cancelled' AND o.last_error IN ('CAPACITY_REOPENED','NOTIFICATION_OBSOLETE') ORDER BY o.dispatch_order LIMIT 1", [$request['author_id'],$request['id'],$key,$key.':%']) as $item) {
        if (!notification_external_allowed($db,$request['author_id'],$request['id'],$item['event_key'],$channel)) return;
        execute_sql($db, "UPDATE $table SET state='pending',available_at=UTC_TIMESTAMP(),lease_until=NULL,last_error=NULL WHERE id=? AND state='cancelled'", [$item['id']]);
    }
}

/**
 * Идемпотентно уведомляет автора о впервые заполненном наборе; участникам массовую копию не создаёт.
 *
 * Читает: notifications. Может записать уведомления и задания выбранного канала; сеть выполняет отдельный worker.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $request Запись requests из БД: id, author_id, lifecycle, starts_at, ends_at, participant_limit и содержимое заявки.
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function notify_request_full(PDO $db, array $request): void
{
    $recipients = [['user_id' => $request['author_id']]];
    // Одно сообщение о полном наборе на получателя и заявку, включая старые ключи
    // со случайным суффиксом. Освобождение и повторное заполнение места не должно
    // запускать повторную массовую рассылку.
    $eventKey = 'full:' . $request['id'];
    foreach ($recipients as $recipient) {
        if ($recipient['user_id'] === null) continue;
        if (row($db, 'SELECT id FROM notifications WHERE user_id = ? AND request_id = ? AND (event_key = ? OR event_key LIKE ?) LIMIT 1', [$recipient['user_id'], $request['id'], $eventKey, $eventKey . ':%'])) { notification_resume_unseen_full($db, $request); continue; }
        notify_user($db, $recipient['user_id'], $request['id'], 'Места заполнены', $request['title'], $eventKey);
    }
}

/**
 * Возвращает историю уведомлений конкретного владельца в формате кабинета.
 *
 * Читает: notifications.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $userId Внутренний идентификатор пользователя платформы, не MAX-id и не внешний логин.
 * @return list<array> Последние личные уведомления в безопасном формате интерфейса; без чужих получателей.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function notification_views(PDO $db, string $userId): array
{
    return array_map(fn($n) => [
        'id' => $n['id'], 'title' => $n['title'], 'text' => $n['text'],
        'requestId' => $n['request_id'], 'createdAt' => str_replace(' ', 'T', $n['created_at']) . 'Z',
    ], rows($db, 'SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 50', [$userId]));
}
