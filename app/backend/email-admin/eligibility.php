<?php
declare(strict_types=1);

/** Административное чтение и управление почтовой очередью. Внутренний модуль «eligibility»; загружается фасадом ../email-admin.php. */

/**
 * Возвращает причину, по которой письмо больше нельзя отправлять текущему получателю, либо null.
 *
 * Адрес повторно разрешается так же, как worker: email профиля либо контакт проекции источника.
 * Снимок адреса задания не меняется; смена/удаление контакта запрещают повтор старого письма.
 * Прямой записи в БД и сетевой отправки не выполняет.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $item Строка задания доставки с идентификаторами, состоянием, попытками и контекстом уведомления.
 * @return ?string Строка результата либо null, если применимого значения нет.
 */
function email_admin_current_reason(PDO $db, array $item): ?string
{
    if (!(bool)$item['recipient_active']) return 'Профиль получателя выключен.';
    if (!(bool)$item['recipient_directory_enabled']) return 'Учётная запись получателя отключена университетом.';
    $currentEmail = notification_recipient_email($db, $item['user_id'], $item['current_email']);
    if ($currentEmail !== $item['recipient_email']) return 'Email получателя изменился. Это письмо сохранено для прежнего адреса; адрес в очереди не подменяется.';
    if ($item['current_channel'] !== 'email') return 'Получатель выбрал другой канал уведомлений.';
    if (!email_notification_current($db, $item)) return 'Уведомление утратило актуальность: состояние заявки, согласования или приглашения изменилось.';
    return null;
}

/**
 * Разрешает ручной повтор только после доказанного непринятия письма и сохраняет защиту от повторов uncertain.
 *
 * Читает: email_quota_usage.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $item Строка задания доставки с идентификаторами, состоянием, попытками и контекстом уведомления.
 * @return ?string Строка результата либо null, если применимого значения нет.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function email_admin_retry_reason(PDO $db, array $item): ?string
{
    if ($item['state'] !== 'failed') return 'Повтор доступен только для письма с доказанным отказом доставки.';
    if (!in_array($item['last_error'], email_admin_retry_codes(), true)) return 'Нет подтверждения, что SMTP не принял письмо. Безопасный повтор недоступен.';
    $history = row($db, "SELECT COALESCE(SUM(state IN ('reserved','accepted','uncertain')),0) AS risky,
        MAX(attempt_number) AS last_attempt FROM email_quota_usage WHERE outbox_id = ?", [$item['id']]);
    if ((int)$history['risky'] > 0 || (int)$history['last_attempt'] > (int)$item['attempts']) {
        return 'История попыток требует проверки. Повтор может доставить дубликат и недоступен.';
    }
    if (!mail_configured()) return 'SMTP выключен или настроен некорректно. Сначала восстановите отправку.';
    return email_admin_current_reason($db, $item);
}
