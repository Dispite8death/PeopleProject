<?php
declare(strict_types=1);

/** Обработка очереди email с повторной проверкой политики и квоты. Внутренний модуль «failures»; загружается фасадом ../email-delivery.php. */

/**
 * Классифицирует известную ошибку SMTP: неопределённый исход, отложенный повтор либо окончательный отказ.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $item Строка задания доставки с идентификаторами, состоянием, попытками и контекстом уведомления.
 * @param MailDeliveryException $error Классифицированная ошибка транспорта без пароля, тела письма и SMTP-транскрипта.
 * @return array{0:string,1:bool} Имя счётчика результата и признак остановки партии после ошибки.
 */
function email_send_failure(PDO $db, array $item, MailDeliveryException $error): array
{
    $code = preg_match('/^[A-Z0-9_]{1,80}$/D', $error->codeKey) ? $error->codeKey : 'SMTP_DELIVERY_ERROR';
    if ($error->uncertain) {
        email_finish_item($db, $item, 'uncertain', 'uncertain', $code);
        return ['uncertain', false];
    }
    if ($error->retryable && $item['attempts'] < 5 && $item['last_error'] !== 'MANUAL_RETRY_REQUESTED') {
        email_finish_item($db, $item, 'pending', 'released', $code, [60, 300, 900, 3600][$item['attempts'] - 1]);
        return ['retried', true];
    }
    email_finish_item($db, $item, 'failed', 'released', $code);
    return ['failed', in_array($code, ['SMTP_AUTH_FAILED', 'MAIL_CONFIG_INVALID', 'SMTP_CONNECT_FAILED', 'SMTP_CONNECTION_FAILED'], true)];
}
