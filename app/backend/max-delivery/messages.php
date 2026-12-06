<?php
declare(strict_types=1);

/** Доставщик сообщений MAX и классификация результатов API. Внутренний модуль «messages»; загружается фасадом ../max-delivery.php. */

/**
 * Строит отправляемый текст и клавиатуру из актуального контекста; старым меню не добавляет новые полномочия.
 *
 * Читает: notifications.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $item Строка задания доставки с идентификаторами, состоянием, попытками и контекстом уведомления.
 * @return array{text:string,attachments:array} Текст и вложения MAX, пересчитанные по актуальным правам и состоянию события.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_prepare_delivery_message(PDO $db, array $item): array
{
    $decoded = $item['attachments_json'] !== null ? json_decode($item['attachments_json'], true, 512, JSON_THROW_ON_ERROR) : null;
    if ($item['attachments_json'] !== null && str_starts_with(ltrim($item['attachments_json']), '{')) {
        $context = max_ui_envelope_context($decoded);
        $notification = $item['notification_id'] !== null ? row($db, 'SELECT * FROM notifications WHERE id = ?', [$item['notification_id']]) : null;
        return $context !== null && $notification ? max_notification_message($db, $notification, $item['max_user_id'], $context) : max_ui_unavailable();
    }
    return ['text' => $item['text'], 'attachments' => is_array($decoded) ? $decoded : max_reply_keyboard($db, $item['max_user_id'])];
}

/**
 * Отправляет одно сообщение MAX и сохраняет подтверждённый, неопределённый либо ошибочный результат.
 *
 * Изменяет: max_outbox. Может выполнить внешний сетевой запрос с ограничением времени.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param MaxTransport $client Транспорт API MAX; null оставляет ACK обычному доставщику очереди.
 * @param array $item Строка задания доставки с идентификаторами, состоянием, попытками и контекстом уведомления.
 * @return array{0:string,1:bool} Имя итогового счётчика и необходимость прервать партию.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_send_delivery(PDO $db, MaxTransport $client, array $item): array
{
    try {
        $client->request('POST', '/messages', ['user_id' => $item['max_user_id']], $item['message'] + ['notify' => true], 15);
        execute_sql($db, "UPDATE max_outbox SET state = 'sent', sent_at = UTC_TIMESTAMP(), lease_until = NULL, last_error = NULL WHERE id = ?", [$item['id']]);
        return ['sent', false];
    } catch (MaxApiException $error) {
        return max_delivery_api_failure($db, $item, $error);
    } catch (Throwable) {
        execute_sql($db, "UPDATE max_outbox SET state = 'uncertain', lease_until = NULL, last_error = 'UNEXPECTED_DELIVERY_ERROR' WHERE id = ?", [$item['id']]);
        return ['uncertain', false];
    }
}

/**
 * Разделяет 429, окончательный отказ и неопределённую доставку MAX, не повторяя потенциально доставленное сообщение.
 *
 * Изменяет: max_outbox.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $item Строка задания доставки с идентификаторами, состоянием, попытками и контекстом уведомления.
 * @param MaxApiException $error Классифицированная ошибка транспорта без пароля, тела письма и SMTP-транскрипта.
 * @return array{0:string,1:bool} Имя итогового счётчика и необходимость прервать партию.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_delivery_api_failure(PDO $db, array $item, MaxApiException $error): array
{
    if ($error->httpStatus === 429 && (int)$item['attempts'] + 1 < 5) {
        execute_sql($db, "UPDATE max_outbox SET state = 'pending', available_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 60 SECOND), lease_until = NULL, last_error = ? WHERE id = ?", [$error->apiCode, $item['id']]);
        return ['retried', true];
    }
    $unreadableSuccess = $error->httpStatus >= 200 && $error->httpStatus < 300 && $error->apiCode === 'INVALID_RESPONSE';
    $state = $error->httpStatus === 0 || $error->httpStatus >= 500 || $unreadableSuccess ? 'uncertain' : 'failed';
    execute_sql($db, 'UPDATE max_outbox SET state = ?, lease_until = NULL, last_error = ? WHERE id = ?', [$state, $error->apiCode, $item['id']]);
    return [$state, $error->httpStatus === 401];
}
