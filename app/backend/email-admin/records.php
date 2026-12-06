<?php
declare(strict_types=1);

/** Административное чтение и управление почтовой очередью. Внутренний модуль «records»; загружается фасадом ../email-admin.php. */

/**
 * Возвращает допустимые состояния почтовой очереди для фильтра и проверки административного ввода.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @return list<string> pending/sending/sent/failed/cancelled/uncertain.
 */
function email_admin_states(): array
{
    return ['pending', 'sending', 'sent', 'failed', 'cancelled', 'uncertain'];
}

/**
 * Перечисляет безопасные коды ошибок, для которых возможна ограниченная ручная попытка.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @return list<string> Явно разрешённые коды доказанного непринятия SMTP.
 */
function email_admin_retry_codes(): array
{
    return ['SMTP_TEMPORARY_FAILURE', 'SMTP_AUTH_FAILED', 'SMTP_RECIPIENT_REJECTED',
        'SMTP_SENDER_REJECTED', 'SMTP_REJECTED', 'SMTP_CONNECTION_FAILED', 'TEMPLATE_ERROR'];
}

/**
 * Возвращает фиксированную SQL-основу чтения очереди с уведомлением и данными получателя.
 *
 * Читает: email_outbox, notification_preferences, notifications, users.
 *
 * @return string Проверенная строка результата, описанного в назначении функции.
 */
function email_admin_select(): string
{
    return "SELECT o.*, n.title, n.text, n.request_id, n.event_key AS notification_event,
        u.name AS recipient_name, u.email AS current_email, u.active AS recipient_active,
        u.directory_enabled AS recipient_directory_enabled,
        COALESCE(p.channel, 'email') AS current_channel
        FROM email_outbox o JOIN notifications n ON n.id = o.notification_id
        JOIN users u ON u.id = o.user_id LEFT JOIN notification_preferences p ON p.user_id = o.user_id";
}

/**
 * Читает одну запись почтовой очереди, при необходимости с блокировкой строки для изменения.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $id Идентификатор письма в email_outbox.
 * @param bool $lock true добавляет FOR UPDATE; вызывать только внутри транзакции.
 * @return array Строка email_outbox с присоединёнными title/text/request_id и данными получателя.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function email_admin_record(PDO $db, string $id, bool $lock = false): array
{
    if (!preg_match('/^[A-Za-z0-9_-]{1,36}$/D', $id)) problem(404, 'NOT_FOUND', 'Письмо в очереди не найдено.');
    $item = row($db, email_admin_select() . ' WHERE o.id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id]);
    if (!$item) problem(404, 'NOT_FOUND', 'Письмо в очереди не найдено.');
    return $item;
}

/**
 * Вычисляет версию административной карточки письма для обнаружения параллельного изменения доставщиком.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $item Строка задания доставки с идентификаторами, состоянием, попытками и контекстом уведомления.
 * @return string Проверенная строка результата, описанного в назначении функции.
 */
function email_admin_version(array $item): string
{
    $values = [];
    foreach (['id', 'state', 'attempts', 'available_at', 'lease_until', 'last_error', 'sent_at', 'recipient_email'] as $field) {
        $values[$field] = $field === 'attempts' ? (int)$item[$field] : $item[$field];
    }
    return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
}

/**
 * Ограничивает текст административного списка, сохраняя валидную строку Unicode.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param string $value Значение до проверки; не приводится молча к требуемому типу.
 * @param int $max Включительная верхняя граница длины либо значения, указанная вызывающим кодом.
 * @return string Проверенная строка результата, описанного в назначении функции.
 */
function email_admin_text(string $value, int $max): string
{
    $value = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', '', $value) ?? '';
    return mb_strlen($value) > $max ? mb_substr($value, 0, $max - 1) . '…' : $value;
}
