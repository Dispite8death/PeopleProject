<?php
declare(strict_types=1);

/** Обработка очереди email с повторной проверкой политики и квоты. Внутренний модуль «worker»; загружается фасадом ../email-delivery.php. */

/**
 * Обрабатывает ограниченную партию писем одним worker-ом; сеть выполняет вне бизнес-транзакции.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param MailTransport $transport Реализация MailTransport; сетевой вызов выполняется вне бизнес-транзакции.
 * @param int $limit Максимальное число обрабатываемых элементов или символов; ограничивается конкретной операцией.
 * @return array{sent:int,failed:int,cancelled:int,uncertain:int,retried:int,quotaDeferred:int} Счётчики фактически обработанной партии и отложенных по квоте писем.
 * @throws PDOException Не удалось прочитать или изменить БД.
 * @throws InvalidArgumentException Операция не может быть выполнена по проверенному внутреннему контракту.
 * @throws LogicException Операция не может быть выполнена по проверенному внутреннему контракту.
 */
function email_deliver(PDO $db, MailTransport $transport, int $limit = 20): array
{
    $stats = ['sent' => 0, 'failed' => 0, 'cancelled' => 0, 'uncertain' => 0, 'retried' => 0, 'quotaDeferred' => 0];
    if ($limit < 1 || $limit > 100) throw new InvalidArgumentException('Размер партии: от 1 до 100.');
    if ($db->inTransaction()) throw new LogicException('Отправка писем не допускается внутри бизнес-транзакции.');
    if (!mail_configured()) return $stats;
    $settings = mail_settings();
    $lock = 'pokemon_email_delivery_' . substr(hash('sha256', (string)$db->query('SELECT DATABASE()')->fetchColumn()), 0, 16);
    if ((int)row($db, 'SELECT GET_LOCK(?, 0) AS acquired', [$lock])['acquired'] !== 1) return $stats;
    try {
        $stats['uncertain'] += email_atomic($db, fn() => email_recover_interrupted($db));
        for ($index = 0; $index < $limit; $index++) {
            $item = email_atomic($db, fn() => email_claim_next($db, $settings));
            if ($item === null) break;
            if ($item['quotaDeferred'] ?? false) {
                $stats['quotaDeferred'] = email_quota_status($db, $settings)['pending'];
                break;
            }
            if ($item['skip'] ?? false) { $stats['cancelled']++; continue; }
            [$stat, $stop] = email_send_item($db, $transport, $item, $settings);
            $stats[$stat]++;
            if ($stop) break;
        }
    } finally {
        row($db, 'SELECT RELEASE_LOCK(?) AS released', [$lock]);
    }
    return $stats;
}

/**
 * Переводит прерванные отправки в uncertain и восстанавливает связанные резервы квоты без повторной доставки.
 *
 * Изменяет: email_outbox.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @return int Целочисленный счётчик результата.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function email_recover_interrupted(PDO $db): int
{
    $query = $db->prepare("UPDATE email_outbox SET state = 'uncertain', lease_until = NULL, last_error = 'WORKER_INTERRUPTED' WHERE state = 'sending' AND (lease_until IS NULL OR lease_until <= UTC_TIMESTAMP())");
    $query->execute();
    email_quota_recover($db);
    return $query->rowCount();
}

/**
 * Готовит одно письмо, вызывает транспорт и фиксирует результат, сохраняя Message-ID и защиту от дубликатов.
 *
 * Может выполнить внешний сетевой запрос с ограничением времени.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param MailTransport $transport Реализация MailTransport; сетевой вызов выполняется вне бизнес-транзакции.
 * @param array $item Строка задания доставки с идентификаторами, состоянием, попытками и контекстом уведомления.
 * @param array $settings Проверенные настройки соответствующей подсистемы, загруженные на сервере.
 * @return array{0:string,1:bool} Имя счётчика результата и признак остановить текущую партию.
 */
function email_send_item(PDO $db, MailTransport $transport, array $item, array $settings): array
{
    try {
        $message = mail_render_notification($item, ['name' => $item['recipient_name'], 'email' => $item['recipient_email']], $settings)
            + ['toEmail' => $item['recipient_email'], 'toName' => $item['recipient_name'], 'messageId' => '<notification-' . $item['id'] . '@peopleproject.invalid>'];
    } catch (Throwable) {
        email_finish_item($db, $item, 'failed', 'released', 'TEMPLATE_ERROR');
        return ['failed', false];
    }
    try {
        $transport->send($message);
        email_finish_item($db, $item, 'sent', 'accepted', null);
        return ['sent', false];
    } catch (MailDeliveryException $error) {
        return email_send_failure($db, $item, $error);
    } catch (Throwable) {
        email_finish_item($db, $item, 'uncertain', 'uncertain', 'UNEXPECTED_DELIVERY_ERROR');
        return ['uncertain', false];
    }
}
