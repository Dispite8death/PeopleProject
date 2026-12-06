<?php
declare(strict_types=1);

/** Привязки MAX, команды пользователя и ответы бота. Внутренний модуль «updates»; загружается фасадом ../max-link.php. */

/**
 * Различает callback и текстовые события MAX; неизвестные типы не выполняют действий.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $update Событие официального MAX API/webhook; сетевой источник проверяется до обработчика.
 * @param ?MaxTransport $client Транспорт API MAX; null оставляет ACK обычному доставщику очереди.
 * @return bool true означает успешную проверку/обработку; false — отсутствие разрешённого результата.
 */
function max_process_update(PDO $db, array $update, ?MaxTransport $client = null): bool
{
    if (($update['update_type'] ?? '') === 'message_callback') {
        require_once dirname(__DIR__) . '/max-actions.php';
        return max_process_callback($db, $update, $client);
    }
    $parsed = max_update_parse($update);
    return $parsed !== null && max_atomic($db, fn() => max_process_command($db, $parsed));
}

/**
 * Проверяет личный диалог и идентификаторы текстового события, формируя ключ дедупликации.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $update Событие официального MAX API/webhook; сетевой источник проверяется до обработчика.
 * @return array|null type/sender/text/eventKey либо null для неизвестного/небезопасного события.
 */
function max_update_parse(array $update): ?array
{
    $type = $update['update_type'] ?? '';
    if (!in_array($type, ['bot_started', 'bot_stopped', 'message_created'], true)) return null;
    $message = $update['message'] ?? [];
    if (!is_array($message)) return null;
    if ($type === 'message_created') {
        if (($message['recipient']['chat_type'] ?? null) !== 'dialog' || ($message['sender']['is_bot'] ?? false)) return null;
        $sender = max_numeric_id($message['sender']['user_id'] ?? null);
        $text = $message['body']['text'] ?? '';
        if (!is_string($text)) return null;
    } else {
        $sender = max_numeric_id($update['user']['user_id'] ?? $update['user_id'] ?? null);
        $text = $type === 'bot_started' ? '/start' : '/off';
        $payload = $update['payload'] ?? '';
        if ($type === 'bot_started' && is_string($payload) && preg_match('/^[0-9]{12}$/D', $payload)) $text = $payload;
    }
    if (!$sender) return null;
    $mid = $message['body']['mid'] ?? null;
    if ($type === 'message_created' && (!is_string($mid) || $mid === '')) return null;
    $eventKey = hash('sha256', $type . ':' . ($mid ?? json_encode($update, JSON_THROW_ON_ERROR)));
    return compact('type', 'sender', 'text', 'eventKey');
}

/**
 * Однократно применяет текстовую команду и ставит ответ, кроме системного bot_stopped.
 *
 * Читает: max_bot_confirmations, max_links, max_processed_updates, users. Изменяет: max_bot_confirmations, max_processed_updates.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $parsed Проверенные данные входящего события: отправитель, ключ, текст либо payload и callbackId.
 * @return bool true означает успешную проверку/обработку; false — отсутствие разрешённого результата.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_process_command(PDO $db, array $parsed): bool
{
    ['sender' => $sender, 'text' => $text, 'eventKey' => $eventKey, 'type' => $type] = $parsed;
    if (row($db, 'SELECT event_key FROM max_processed_updates WHERE event_key = ?', [$eventKey])) return false;
    execute_sql($db, 'INSERT INTO max_processed_updates (event_key) VALUES (?)', [$eventKey]);
    $text = trim($text);
    $link = row($db, 'SELECT l.* FROM max_links l JOIN users u ON u.id = l.user_id WHERE l.max_user_id = ? AND u.active = 1 AND u.directory_enabled = 1', [$sender]);
    $confirmation = row($db, 'SELECT user_id, expires_at FROM max_bot_confirmations WHERE max_user_id = ?', [$sender]);
    execute_sql($db, 'DELETE FROM max_bot_confirmations WHERE max_user_id = ?', [$sender]);
    [$reply, $confirmUnlink] = max_command_reply($db, $sender, $text, $link, $confirmation);
    if ($type !== 'bot_stopped') max_queue_reply($db, $sender, $reply, $eventKey, $confirmUnlink);
    return true;
}
