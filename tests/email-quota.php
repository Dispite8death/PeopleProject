<?php
declare(strict_types=1);

// No SMTP implementation is instantiated here. The integration phase additionally
// requires a dedicated *_test database and explicitly fake email/MAX settings.
if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/backend/email-delivery.php';
require_once dirname(__DIR__) . '/app/backend/notifications.php';

$checks = 0;
function quota_verify(bool $condition, string $label): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($label);
    $checks++;
}

$base = ['host' => 'smtp.example.test', 'username' => 'mail@example.test'];
quota_verify(email_quota_policy($base)['limit'] === 300, 'Default is 300');
quota_verify(!email_quota_policy($base)['unlimited'], 'Missing policy remains limited');
quota_verify(email_quota_policy($base + ['dailyLimit' => null])['unlimited'] && email_quota_policy($base + ['dailyLimit' => null])['limit'] === null, 'Explicit null is unlimited, never default300');
quota_verify(email_quota_policy($base)['windowSeconds'] === 86400, 'Fixed rolling 24 hours');
quota_verify(email_quota_policy($base + ['dailyLimit' => 2])['limit'] === 2, 'A stricter local limit is supported');
foreach ([0, -1, 301, '300', 'null', '', [], 3.5, true, false] as $bad) {
    try {
        email_quota_policy($base + ['dailyLimit' => $bad]);
        throw new RuntimeException('Invalid policy accepted');
    } catch (InvalidArgumentException) { $checks++; }
}
$smtpSettings = $base + ['enabled' => true, 'port' => 465, 'encryption' => 'smtps',
    'password' => 'fake-password-never-send', 'fromAddress' => 'sender@example.test',
    'fromName' => 'Тест', 'appUrl' => 'https://example.test/', 'caFile' => ''];
quota_verify(mail_settings_valid($smtpSettings), 'Missing dailyLimit remains valid');
quota_verify(mail_settings_valid($smtpSettings + ['dailyLimit' => null]), 'Explicit unlimited is valid SMTP configuration');
foreach ([false, 0, 'null', '300', 300.0] as $bad) {
    quota_verify(!mail_settings_valid($smtpSettings + ['dailyLimit' => $bad]), 'Wrong type cannot accidentally disable quota');
}
$key = email_quota_account_key($base);
quota_verify(strlen($key) === 64, 'Account key is a hash');
quota_verify($key === email_quota_account_key(['host' => ' SMTP.EXAMPLE.TEST. ', 'username' => ' MAIL@example.test ', 'password' => 'different', 'port' => 587, 'fromAddress' => 'alias@example.test']), 'Credentials rotation/From/port cannot reset allowance');
quota_verify($key !== email_quota_account_key(array_replace($base, ['host' => 'different.example.test'])), 'Different endpoint has different namespace');
// Array union preserves existing keys: use replacement to test a different user.
quota_verify($key !== email_quota_account_key(array_replace($base, ['username' => 'other@example.test'])), 'Different login has its own allowance');
quota_verify(email_quota_iso('2026-12-05 12:08:00.123456') === '2026-12-05T12:08:00.123Z', 'Status dates use browser-compatible UTC milliseconds');
quota_verify(email_quota_iso(null) === null, 'No expiry is represented by null');
if (($argv[1] ?? '') === '--pure') {
    echo "PASS: $checks pure email quota checks (no database or network)\n";
    exit;
}

$config = app_config();
if (!getenv('POKEMON_CONFIG') || !str_ends_with($config['database']['name'], '_test')
    || ($config['mail']['username'] ?? null) !== 'fake-mail-user-never-send'
    || ($config['max']['botToken'] ?? null) !== 'fake-test-token-never-send') {
    throw new RuntimeException('Dedicated *_test database and fake email/MAX markers are required.');
}
$db = database();
$settings = mail_settings();
quota_verify(mail_configured(), 'Fake settings are configured');
quota_verify($settings['dailyLimit'] === 300, 'Integration exercises the actual 300-message limit');

if (($argv[1] ?? '') === '--reserve-child') {
    // Deliberately bypass email_atomic/worker GET_LOCK here: independently prove
    // the account row serializes budget reservations by separate PHP processes.
    $db->beginTransaction();
    try {
        $id = email_quota_reserve($db, array_replace($settings, ['dailyLimit' => 1]), $argv[2], 1);
        usleep(100000);
        if ($id !== null) email_quota_finish($db, $id, 'accepted');
        $db->commit();
        echo json_encode(['reserved' => $id !== null], JSON_THROW_ON_ERROR), PHP_EOL;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
    exit;
}

final class QuotaFakeTransport implements MailTransport
{
    public array $calls = [];
    public function __construct(private array $results = []) {}
    public function send(array $message): void
    {
        if (!str_ends_with($message['toEmail'], '@example.test')) throw new RuntimeException('Real recipient in fake test');
        $this->calls[] = $message;
        $result = array_shift($this->results);
        if ($result instanceof Throwable) throw $result;
    }
}

function quota_reset(PDO $db): void
{
    execute_sql($db, 'DELETE FROM email_outbox');
    execute_sql($db, 'DELETE FROM max_outbox');
    execute_sql($db, 'DELETE FROM notifications');
    execute_sql($db, 'DELETE FROM notification_preferences');
    execute_sql($db, 'DELETE FROM email_quota_usage');
    execute_sql($db, 'DELETE FROM email_quota_accounts');
    execute_sql($db, "UPDATE users SET active = 1, email = CONCAT(id, '@example.test')");
}

function quota_notice(PDO $db, string $key, ?string $requestId = null, string $user = 'student'): array
{
    email_atomic($db, fn() => notify_user($db, $user, $requestId, 'Проверка квоты', 'Тест без внешней сети', $key));
    return row($db, 'SELECT o.* FROM email_outbox o JOIN notifications n ON n.id = o.notification_id WHERE n.event_key = ? AND o.user_id = ?', [$key, $user]);
}

function quota_item(PDO $db, string $id): array
{
    return row($db, 'SELECT * FROM email_outbox WHERE id = ?', [$id]);
}

function quota_fill(PDO $db, array $settings, int $n): void
{
    for ($index = 0; $index < $n; $index++) email_quota_record_external($db, $settings, 'external-' . $index, 'now');
}

quota_reset($db);
$first = email_quota_record_external($db, $settings, '<prior-1@example.test>', 'now');
$again = email_quota_record_external($db, $settings, '<prior-1@example.test>', 'now');
$second = email_quota_record_external($db, $settings, '<prior-2@example.test>', 'now');
quota_verify($first['used'] === 1 && $again['used'] === 1 && $second['used'] === 2, 'Prior manual sends are idempotently accounted');
quota_verify(email_quota_status(database())['used'] === 2, 'Usage persists across a new database connection/worker restart');
quota_verify(email_quota_status($db, array_replace($settings, ['password' => 'rotated', 'port' => 587]))['used'] === 2, 'Rotating authentication does not bypass quota');
quota_verify(email_quota_status($db, array_replace($settings, ['username' => 'another-account']))['used'] === 0, 'Independent SMTP account has an independent ledger');
quota_verify(!str_contains(json_encode(email_quota_status($db)), 'fake-mail') && !str_contains(json_encode(email_quota_status($db)), '@'), 'Status has no secret, login or recipient');

quota_reset($db);
for ($index = 0; $index < 301; $index++) quota_notice($db, 'quota-300-' . $index);
$fake = new QuotaFakeTransport();
for ($batch = 0; $batch < 3; $batch++) quota_verify(email_deliver($db, $fake, 100)['sent'] === 100, 'A hundred valid messages fit');
$stats = email_deliver($db, $fake, 100);
$pending = row($db, "SELECT * FROM email_outbox WHERE state = 'pending'");
$status = email_quota_status($db);
quota_verify(count($fake->calls) === 300 && $stats['quotaDeferred'] === 1, 'Message 301 never reaches transport');
quota_verify($stats['failed'] === 0 && $stats['retried'] === 0 && (int)$pending['attempts'] === 0, 'Quota wait is not a failed/retried SMTP attempt');
quota_verify($status['used'] === 300 && $status['remaining'] === 0 && $status['pending'] === 1 && $status['nextAvailableAt'] !== null, 'Full allowance exposes deferred queue and next expiry');
quota_verify(count(array_filter($stats, fn($value) => !is_int($value))) === 0, 'Delivery stats remain numeric');
email_deliver(database(), $fake, 100);
quota_verify(count($fake->calls) === 300, 'Restart cannot bypass the full allowance');
execute_sql($db, "UPDATE email_quota_usage SET counted_at = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 86401 SECOND) WHERE id = (SELECT id FROM (SELECT id FROM email_quota_usage ORDER BY counted_at, id LIMIT 1) q)");
quota_verify(email_quota_status($db)['remaining'] === 1, 'Only attempts older than rolling 24 hours expire');
quota_verify(email_deliver($db, $fake)['sent'] === 1 && count($fake->calls) === 301, 'Waiting message resumes when a slot expires');
execute_sql($db, 'DELETE FROM email_outbox');
execute_sql($db, 'DELETE FROM notifications');
quota_verify(email_quota_status($db)['used'] === 300, 'Deleting queue/history cannot reset accounting');

foreach ([
    [new MailDeliveryException('SMTP_RECIPIENT_REJECTED'), 'failed', 'released', 0],
    [new MailDeliveryException('SMTP_TEMPORARY_FAILURE', true), 'pending', 'released', 0],
    [new MailDeliveryException('SMTP_REPLY_LOST', false, true), 'uncertain', 'uncertain', 1],
    [new RuntimeException('Unclassified transport outcome'), 'uncertain', 'uncertain', 1],
] as [$error, $outcome, $ledgerState, $used]) {
    quota_reset($db);
    $item = quota_notice($db, 'quota-outcome');
    email_deliver($db, new QuotaFakeTransport([$error]));
    quota_verify(quota_item($db, $item['id'])['state'] === $outcome, 'SMTP result updates outbox correctly');
    quota_verify(row($db, 'SELECT state FROM email_quota_usage')['state'] === $ledgerState && email_quota_status($db)['used'] === $used, 'Known rejection frees slot; unknown delivery holds it');
}

quota_reset($db);
$item = quota_notice($db, 'quota-retry');
$fake = new QuotaFakeTransport([new MailDeliveryException('SMTP_TEMPORARY_FAILURE', true), null]);
email_deliver($db, $fake);
execute_sql($db, "UPDATE email_outbox SET available_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE id = ?", [$item['id']]);
email_deliver($db, $fake);
quota_verify(email_quota_status($db)['used'] === 1 && (int)row($db, 'SELECT COUNT(*) AS n FROM email_quota_usage')['n'] === 2, 'Retry creates a distinct attempt, but rejected attempt consumes no slot');
quota_verify($fake->calls[0]['messageId'] === $fake->calls[1]['messageId'], 'Retry retains message identity');

quota_reset($db);
$item = quota_notice($db, 'quota-interrupted');
$reservedId = email_atomic($db, function () use ($db, $settings, $item): string {
    $id = email_quota_reserve($db, $settings, $item['id'], 1);
    execute_sql($db, "UPDATE email_outbox SET state = 'sending', attempts = 1, lease_until = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE id = ?", [$item['id']]);
    return $id;
});
$fake = new QuotaFakeTransport();
$stats = email_deliver(database(), $fake);
quota_verify($stats['uncertain'] === 1 && $fake->calls === [], 'Crashed attempt is not resent');
quota_verify(row($db, 'SELECT state FROM email_quota_usage WHERE id = ?', [$reservedId])['state'] === 'uncertain' && email_quota_status($db)['used'] === 1, 'Crash holds a conservative 24-hour allowance');

quota_reset($db);
$item = quota_notice($db, 'quota-reservation-rollback');
try {
    email_atomic($db, function () use ($db, $settings, $item): void {
        email_quota_reserve($db, $settings, $item['id'], 1);
        throw new RuntimeException('rollback');
    });
} catch (RuntimeException) {}
quota_verify(email_quota_status($db)['used'] === 0 && (int)quota_item($db, $item['id'])['attempts'] === 0, 'Rolled back claim reserves neither attempt nor budget');
$held = email_atomic($db, fn() => email_quota_reserve($db, $settings, $item['id'], 1));
try {
    email_atomic($db, fn() => email_quota_reserve($db, $settings, $item['id'], 1));
    throw new RuntimeException('Duplicate reservation accepted');
} catch (LogicException) { $checks++; }
execute_sql($db, 'DELETE FROM email_outbox WHERE id = ?', [$item['id']]);
email_atomic($db, fn() => email_quota_recover($db));
quota_verify(email_quota_status($db)['used'] === 1 && row($db, 'SELECT state FROM email_quota_usage WHERE id = ?', [$held])['state'] === 'uncertain', 'Deleting an in-flight queue entry does not silently release its allowance');

quota_reset($db);
quota_fill($db, $settings, 300);
execute_sql($db, "INSERT INTO requests (id, author_id, title, description, type, location, starts_at, ends_at, audience, participant_limit) VALUES ('quota-expired-event', 'teacher', 'Событие началось', 'Тест', 'help', '', DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR), 'selected', 1)");
execute_sql($db, "INSERT INTO group_approvals (id, request_id, group_id, decision) VALUES ('quota-approval', 'quota-expired-event', 'g1', 'pending')");
$approval = quota_notice($db, 'approval:quota-expired-event:g1', 'quota-expired-event', 'teacher');
execute_sql($db, "UPDATE group_approvals SET decision = 'approved' WHERE id = 'quota-approval'");
execute_sql($db, "INSERT INTO invitations (id, request_id, user_id, group_id) VALUES ('quota-invitation', 'quota-expired-event', 'student', 'g1')");
$invitation = quota_notice($db, 'invitation:quota-expired-event:student', 'quota-expired-event');
// Both reasons are obsolete before budget reservation. Keep approval pending so
// its cancellation tests time rather than the already-decided guard.
execute_sql($db, "UPDATE group_approvals SET decision = 'pending' WHERE id = 'quota-approval'");
$fake = new QuotaFakeTransport();
$stats = email_deliver($db, $fake);
quota_verify($stats['cancelled'] === 2 && $fake->calls === [], 'Obsolete after-start invitations/approvals are cancelled even while quota is full');
quota_verify((int)quota_item($db, $approval['id'])['attempts'] === 0 && (int)quota_item($db, $invitation['id'])['attempts'] === 0, 'Obsolete messages use neither SMTP attempts nor allowance');
execute_sql($db, "UPDATE group_approvals SET decision = 'approved' WHERE id = 'quota-approval'");
quota_verify(!email_notification_current($db, ['request_id' => 'quota-expired-event', 'notification_event' => 'invitation:quota-expired-event:student', 'user_id' => 'student']), 'Even an otherwise valid invitation is obsolete after start');
execute_sql($db, "DELETE FROM invitations WHERE request_id = 'quota-expired-event'");
execute_sql($db, "DELETE FROM group_approvals WHERE request_id = 'quota-expired-event'");
execute_sql($db, "DELETE o FROM email_outbox o JOIN notifications n ON n.id = o.notification_id WHERE n.request_id = 'quota-expired-event'");
execute_sql($db, "DELETE FROM notifications WHERE request_id = 'quota-expired-event'");
execute_sql($db, "DELETE FROM requests WHERE id = 'quota-expired-event'");

quota_reset($db);
quota_fill($db, $settings, 299);
$first = quota_notice($db, 'quota-lock-first');
$second = quota_notice($db, 'quota-lock-second');
$otherDb = database();
$lock = 'pokemon_email_delivery_' . substr(hash('sha256', $config['database']['name']), 0, 16);
quota_verify((int)row($otherDb, 'SELECT GET_LOCK(?, 0) AS n', [$lock])['n'] === 1, 'A different worker connection can own delivery lock');
$fake = new QuotaFakeTransport();
quota_verify(array_sum(email_deliver($db, $fake)) === 0 && $fake->calls === [], 'Concurrent worker cannot claim/send while delivery lock is held');
row($otherDb, 'SELECT RELEASE_LOCK(?) AS n', [$lock]);
$stats = email_deliver($db, $fake);
quota_verify($stats['sent'] === 1 && $stats['quotaDeferred'] === 1 && count($fake->calls) === 1, 'After lock release only remaining budget is sent');
quota_verify(email_quota_status($otherDb)['used'] === 300 && (int)quota_item($db, $second['id'])['attempts'] === 0, 'All connections observe one shared allowance');

quota_reset($db);
$first = quota_notice($db, 'quota-concurrent-first');
$second = quota_notice($db, 'quota-concurrent-second');
$children = [];
foreach ([$first['id'], $second['id']] as $outboxId) {
    $args = ['bash', dirname(__DIR__) . '/scripts/php.sh', __FILE__, '--reserve-child', $outboxId];
    $process = proc_open($args, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Cannot start local fake reservation process');
    fclose($pipes[0]);
    $children[] = [$process, $pipes];
}
$acquired = 0;
foreach ($children as [$process, $pipes]) {
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) throw new RuntimeException('Fake reservation child failed: ' . $error . $output);
    $acquired += (int)json_decode($output, true, 32, JSON_THROW_ON_ERROR)['reserved'];
}
quota_verify($acquired === 1 && email_quota_status($db)['used'] === 1, 'Two simultaneous processes cannot both reserve the final slot even without worker lock');

echo "PASS: $checks email quota checks (fake transport, dedicated test database, no network)\n";
