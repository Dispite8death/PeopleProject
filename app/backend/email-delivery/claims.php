<?php
declare(strict_types=1);

/** Обработка очереди email с повторной проверкой политики и квоты. Внутренний модуль «claims»; загружается фасадом ../email-delivery.php. */

/**
 * Под блокировкой выбирает следующее письмо, проверяет профиль и событие, резервирует квоту и захватывает задание.
 *
 * Читает: email_outbox, notifications, users. Изменяет: email_outbox.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $settings Проверенные настройки соответствующей подсистемы, загруженные на сервере.
 * @return array|null Захваченное письмо с recipient_name/attempts/quota_id, признак skip либо quotaDeferred; null означает пустую очередь.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function email_claim_next(PDO $db, array $settings): ?array
{
    $item = row($db, "SELECT o.*, n.title, n.text, n.request_id, n.event_key AS notification_event FROM email_outbox o JOIN notifications n ON n.id = o.notification_id WHERE o.state = 'pending' AND o.available_at <= UTC_TIMESTAMP() ORDER BY o.dispatch_order LIMIT 1 FOR UPDATE");
    if (!$item) return null;
    $user = row($db, 'SELECT name, email, active, directory_enabled FROM users WHERE id = ?', [$item['user_id']]);
    $reason = !$user || !(bool)$user['active'] || !(bool)$user['directory_enabled'] ? 'USER_INACTIVE'
        : (notification_recipient_email($db, $item['user_id'], $user['email']) !== $item['recipient_email'] ? 'EMAIL_CHANGED'
        : (notification_channel($db, $item['user_id']) !== 'email' ? 'CHANNEL_CHANGED'
        : (!email_notification_current($db, $item) ? 'NOTIFICATION_OBSOLETE' : null)));
    if ($reason !== null) {
        execute_sql($db, "UPDATE email_outbox SET state = 'cancelled', last_error = ? WHERE id = ?", [$reason, $item['id']]);
        $item['skip'] = true;
        return $item;
    }
    $item['recipient_name'] = $user['name'];
    $item['attempts'] = (int)$item['attempts'] + 1;
    $item['quota_id'] = email_quota_reserve($db, $settings, $item['id'], $item['attempts']);
    if ($item['quota_id'] === null) return ['quotaDeferred' => true];
    execute_sql($db, "UPDATE email_outbox SET state = 'sending', attempts = attempts + 1, lease_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 MINUTE) WHERE id = ?", [$item['id']]);
    return $item;
}

/**
 * Атомарно фиксирует результат письма вместе с состоянием квоты и, для повтора, временем следующей попытки.
 *
 * Изменяет: email_outbox.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $item Строка задания доставки с идентификаторами, состоянием, попытками и контекстом уведомления.
 * @param string $state Новое разрешённое состояние записи; значение выбирает обработчик, а не произвольный клиент.
 * @param string $quotaState Итог слота accepted, uncertain или released, независимый от очистки очереди.
 * @param ?string $code Стабильный машинный код прикладной ошибки.
 * @param ?int $delay Задержка известного безопасного повтора в секундах; null для терминального результата.
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function email_finish_item(PDO $db, array $item, string $state, string $quotaState, ?string $code, ?int $delay = null): void
{
    email_atomic($db, static function () use ($db, $item, $state, $quotaState, $code, $delay): void {
        email_quota_finish($db, $item['quota_id'], $quotaState);
        if ($state === 'sent') {
            execute_sql($db, "UPDATE email_outbox SET state = 'sent', sent_at = UTC_TIMESTAMP(), lease_until = NULL, last_error = NULL WHERE id = ?", [$item['id']]);
        } elseif ($state === 'pending') {
            execute_sql($db, "UPDATE email_outbox SET state = 'pending', available_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND), lease_until = NULL, last_error = ? WHERE id = ?", [$delay, $code, $item['id']]);
        } else {
            execute_sql($db, 'UPDATE email_outbox SET state = ?, lease_until = NULL, last_error = ? WHERE id = ?', [$state, $code, $item['id']]);
        }
    });
}
