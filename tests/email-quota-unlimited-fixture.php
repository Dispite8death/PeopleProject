<?php
declare(strict_types=1);

/** Только синтетическая *_test БД и подменённый транспорт; никакого настоящего SMTP. */
if (PHP_SAPI !== 'cli' || !getenv('POKEMON_CONFIG')) exit(1);
require dirname(__DIR__) . '/app/database.php';
require dirname(__DIR__) . '/app/backend/email-admin.php';
require dirname(__DIR__) . '/app/backend/notifications.php';
$config = app_config();
if (!str_ends_with($config['database']['name'], '_test')
    || ($config['mail']['username'] ?? '') !== 'fake-mail-user-never-send'
    || !array_key_exists('dailyLimit', $config['mail']) || $config['mail']['dailyLimit'] !== null) {
    throw new RuntimeException('Только выделенная *_test БД, fake SMTP и явный null-limit.');
}
$db = database();
$settings = mail_settings();
$checks = 0;

/** @param bool $value Наблюдаемое условие. @param string $label Безопасная метка. @return void Учитывает тест либо бросает RuntimeException. */
function unlimited_verify(bool $value, string $label): void
{
    global $checks;
    if (!$value) throw new RuntimeException($label);
    $checks++;
}

/** @param PDO $db Синтетическая БД. @param string $key Уникальный event key. @return array Новое задание; сеть не выполняется. */
function unlimited_notice(PDO $db, string $key): array
{
    email_atomic($db, fn() => notify_user($db, 'student', null, 'Проверка без квоты', 'Синтетические данные.', $key));
    return row($db, 'SELECT o.* FROM email_outbox o JOIN notifications n ON n.id=o.notification_id WHERE n.event_key=?', [$key]);
}

/** @param PDO $db Синтетическая БД. @return void Стирает только тестовый почтовый ledger/очередь между независимыми сценариями. */
function unlimited_reset(PDO $db): void
{
    execute_sql($db, 'DELETE FROM email_outbox');
    execute_sql($db, 'DELETE FROM notifications');
    execute_sql($db, 'DELETE FROM email_quota_usage');
    execute_sql($db, 'DELETE FROM email_quota_accounts');
}

/** @param PDO $db Тестовая БД. @param array $settings Конечная политика. @param array $item Задание. @param bool $expired Просрочить lease. @return string ID ledger; сеть не выполняется. */
function unlimited_hold(PDO $db, array $settings, array $item, bool $expired): string
{
    return email_atomic($db, function () use ($db, $settings, $item, $expired): string {
        $id = email_quota_reserve($db, $settings, $item['id'], 1);
        $lease = $expired ? 'DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND)' : 'DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR)';
        execute_sql($db, "UPDATE email_outbox SET state='sending',attempts=1,lease_until=$lease WHERE id=?", [$item['id']]);
        return $id;
    });
}

/** Фиктивный транспорт не открывает сеть и запрещает любые настоящие адреса. */
final class UnlimitedFakeTransport implements MailTransport
{
    public array $calls = [];
    /** @param array $message Готовое письмо только в example.test. @return void Записывает вызов в память; LogicException при настоящем адресе. */
    public function send(array $message): void
    {
        if (!str_ends_with($message['toEmail'], '@example.test')) throw new LogicException('Настоящий адрес запрещён.');
        $this->calls[] = $message;
    }
}
