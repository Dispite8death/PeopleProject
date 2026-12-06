<?php
declare(strict_types=1);

/** Доставщик сообщений MAX и классификация результатов API. Внутренний модуль «worker»; загружается фасадом ../max-delivery.php. */

/**
 * Последовательно обрабатывает партию MAX с общей блокировкой worker-а и ограничением частоты отправок.
 *
 * Изменяет: max_outbox.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param MaxTransport $client Транспорт API MAX; null оставляет ACK обычному доставщику очереди.
 * @param int $limit Максимальное число обрабатываемых элементов или символов; ограничивается конкретной операцией.
 * @return array{sent:int,failed:int,cancelled:int,uncertain:int,retried:int} Счётчики обработанной партии MAX.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_deliver(PDO $db, MaxTransport $client, int $limit = 20): array
{
    $stats = ['sent' => 0, 'failed' => 0, 'cancelled' => 0, 'uncertain' => 0, 'retried' => 0];
    $lock = 'pokemon_max_delivery_' . substr(hash('sha256', (string)$db->query('SELECT DATABASE()')->fetchColumn()), 0, 16);
    if ((int)row($db, 'SELECT GET_LOCK(?, 0) AS acquired', [$lock])['acquired'] !== 1) return $stats;
    try {
        execute_sql($db, "UPDATE max_outbox SET state = 'uncertain', last_error = 'WORKER_INTERRUPTED' WHERE state = 'sending' AND lease_until < UTC_TIMESTAMP()");
        for ($index = 0; $index < $limit; $index++) {
            $item = max_atomic($db, fn() => max_claim_next($db));
            if (!$item) break;
            if ($item['skip'] ?? false) { $stats[$item['skipState'] ?? 'cancelled']++; continue; }
            [$stat, $stop] = max_send_delivery($db, $client, $item);
            $stats[$stat]++;
            if ($stop) break;
            usleep(600000);
        }
    } finally {
        row($db, 'SELECT RELEASE_LOCK(?) AS released', [$lock]);
    }
    return $stats;
}

/**
 * Выбирает ожидающее MAX-задание, повторно проверяет привязку, политику и клавиатуру, затем ставит lease отправки.
 *
 * Читает: max_links, max_outbox, notifications, users. Изменяет: max_outbox.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @return array|null Задание MAX с message либо skip/skipState; null означает пустую очередь.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_claim_next(PDO $db): ?array
{
    $item = row($db, "SELECT * FROM max_outbox WHERE state = 'pending' AND available_at <= UTC_TIMESTAMP() ORDER BY dispatch_order LIMIT 1 FOR UPDATE");
    if (!$item) return null;
    if ($item['user_id'] !== null) {
        $link = row($db, 'SELECT l.max_user_id FROM max_links l JOIN users u ON u.id = l.user_id WHERE l.user_id = ? AND l.enabled = 1 AND u.active = 1 AND u.directory_enabled = 1', [$item['user_id']]);
        if (!$link || $link['max_user_id'] !== $item['max_user_id'] || ($item['notification_id'] !== null && notification_channel($db, $item['user_id']) !== 'max')) {
            execute_sql($db, "UPDATE max_outbox SET state = 'cancelled' WHERE id = ?", [$item['id']]);
            return $item + ['skip' => true];
        }
    }
    if ($item['notification_id'] !== null) {
        $notification = row($db, 'SELECT * FROM notifications WHERE id = ?', [$item['notification_id']]);
        if (!$notification || $item['user_id'] !== $notification['user_id'] || !notification_external_allowed($db, $notification['user_id'], $notification['request_id'], $notification['event_key'], 'max')) {
            execute_sql($db, "UPDATE max_outbox SET state='cancelled',last_error='POLICY_SUPPRESSED' WHERE id=?", [$item['id']]);
            return $item + ['skip' => true];
        }
    }
    try {
        $item['message'] = max_prepare_delivery_message($db, $item);
    } catch (JsonException) {
        execute_sql($db, "UPDATE max_outbox SET state = 'failed', lease_until = NULL, last_error = 'INVALID_ATTACHMENTS' WHERE id = ?", [$item['id']]);
        return $item + ['skip' => true, 'skipState' => 'failed'];
    }
    execute_sql($db, "UPDATE max_outbox SET state = 'sending', attempts = attempts + 1, lease_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 MINUTE) WHERE id = ?", [$item['id']]);
    return $item;
}
