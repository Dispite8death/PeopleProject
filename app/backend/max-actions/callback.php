<?php
declare(strict_types=1);

/** Проверка и выполнение действий по callback MAX. Внутренний модуль «callback»; загружается фасадом ../max-actions.php. */

/**
 * Обрабатывает проверенное нажатие MAX, выполняет бизнес-действие однократно и отдельно пытается отправить ACK.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $update Событие официального MAX API/webhook; сетевой источник проверяется до обработчика.
 * @param ?MaxTransport $client Транспорт API MAX; null оставляет ACK обычному доставщику очереди.
 * @return bool true означает успешную проверку/обработку; false — отсутствие разрешённого результата.
 */
function max_process_callback(PDO $db, #[SensitiveParameter] array $update, ?MaxTransport $client = null): bool
{
    $parsed = max_callback_parse($update);
    if ($parsed === null) return false;
    $outcome = max_atomic($db, fn() => max_callback_process($db, $parsed));
    if ($client !== null && !$db->inTransaction()) max_callback_answer($db, $client, $parsed['callbackId'], $outcome);
    return $outcome['processed'];
}

/**
 * Проверяет форму callback, диалог и отправителя-бота исходной карточки; формирует устойчивый ключ события.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $update Событие официального MAX API/webhook; сетевой источник проверяется до обработчика.
 * @return array|null sender/callbackId/originalExists/rawPayload/eventKey; null для непригодного callback.
 */
function max_callback_parse(#[SensitiveParameter] array $update): ?array
{
    $callback = $update['callback'] ?? null;
    if (!is_array($callback) || !is_array($callback['user'] ?? null) || ($callback['user']['is_bot'] ?? false) !== false) return null;
    $sender = max_numeric_id($callback['user']['user_id'] ?? null);
    $callbackId = $callback['callback_id'] ?? null;
    $timestamp = $callback['timestamp'] ?? null;
    if (!$sender || !is_string($callbackId) || trim($callbackId) === '' || strlen($callbackId) > 256
        || preg_match('/[\x00-\x1F\x7F]/', $callbackId) || !is_int($timestamp) || $timestamp < 0) return null;
    $message = $update['message'] ?? null;
    if ($message !== null) {
        if (!is_array($message) || ($message['recipient']['chat_type'] ?? null) !== 'dialog' || ($message['sender']['is_bot'] ?? null) !== true) return null;
        $recipient = $message['recipient']['user_id'] ?? null;
        if ($recipient !== null && max_numeric_id($recipient) !== $sender) return null;
    }
    $originalExists = is_array($message) && is_array($message['body'] ?? null) && is_string($message['body']['mid'] ?? null) && $message['body']['mid'] !== '';
    $rawPayload = $callback['payload'] ?? null;
    $eventKey = hash('sha256', json_encode(['message_callback', $callbackId, $sender, $rawPayload, $timestamp], JSON_THROW_ON_ERROR));
    return compact('sender', 'callbackId', 'originalExists', 'rawPayload', 'eventKey');
}

/**
 * Под блокировкой дедуплицирует callback, ограничивает частоту, проверяет полномочия и готовит ACK и резервный ответ.
 *
 * Читает: max_outbox, max_processed_updates. Изменяет: max_outbox, max_processed_updates.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $parsed Проверенные данные входящего события: отправитель, ключ, текст либо payload и callbackId.
 * @return array{processed:bool,text:string,message:?array,replyId:?string} Результат однократного действия и данные внешнего ACK.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_callback_process(PDO $db, array $parsed): array
{
    ['sender' => $sender, 'rawPayload' => $rawPayload, 'eventKey' => $eventKey, 'originalExists' => $originalExists] = $parsed;
    $duplicate = row($db, 'SELECT event_key FROM max_processed_updates WHERE event_key = ?', [$eventKey]) !== null;
    if (!$duplicate) execute_sql($db, 'INSERT INTO max_processed_updates (event_key) VALUES (?)', [$eventKey]);
    $rateAllowed = $duplicate || max_callback_rate_allowed($db, $sender);
    $payload = max_action_payload($rawPayload);
    $context = $originalExists && $payload && $rateAllowed ? max_action_context($db, $sender, $payload) : null;
    $text = !$rateAllowed ? 'Слишком много нажатий. Попробуйте позже.' : 'Действие недоступно. Проверьте привязку и откройте личный кабинет сайта.';
    $updatedMessage = null;
    if ($context) [$text, $updatedMessage] = max_callback_context_outcome($db, $payload, $context, $duplicate, $text);
    $fallbackText = $context !== null ? 'Нажатие получено. Если карточка не обновилась, нажмите кнопку ещё раз — бот проверит актуальное состояние.' : $text;
    $replyKey = 'reply:callback:' . $eventKey;
    $reply = row($db, 'SELECT id, state FROM max_outbox WHERE event_key = ?', [$replyKey]);
    if (!$reply) {
        max_queue_reply($db, $sender, $fallbackText, 'callback:' . $eventKey, false, 30, $context !== null && !$duplicate);
        $reply = row($db, 'SELECT id, state FROM max_outbox WHERE event_key = ?', [$replyKey]);
    } elseif ($reply['state'] === 'pending') {
        execute_sql($db, "UPDATE max_outbox SET state = 'pending', text = ?, available_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 SECOND) WHERE id = ?", [$fallbackText, $reply['id']]);
    }
    return ['processed' => !$duplicate, 'text' => $text, 'message' => $updatedMessage, 'replyId' => $reply['id'] ?? null];
}
