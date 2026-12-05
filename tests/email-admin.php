<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !getenv('POKEMON_CONFIG')) exit(1);
require dirname(__DIR__) . '/app/database.php';
require dirname(__DIR__) . '/app/backend/service.php';
require dirname(__DIR__) . '/app/backend/email-admin.php';
$config = app_config();
if (!str_ends_with($config['database']['name'], '_test')
    || ($config['mail']['username'] ?? null) !== 'fake-mail-user-never-send'
    || ($config['max']['botToken'] ?? null) !== 'fake-test-token-never-send') {
    throw new RuntimeException('Only a dedicated test database and fake transports are allowed.');
}
$db = database();
$checks = 0;
function queue_verify(bool $value, string $label): void
{
    global $checks;
    if (!$value) throw new RuntimeException($label);
    $checks++;
}
function queue_problem(callable $operation, int $status, string $code = 'VALIDATION_ERROR'): void
{
    try { $operation(); } catch (ApiProblem $error) {
        queue_verify($error->status === $status && $error->errorCode === $code, 'Expected safe API error');
        return;
    }
    throw new RuntimeException('Operation unexpectedly succeeded');
}
function queue_as(PDO $db, string $id): WorkspaceService
{
    $user = row($db, 'SELECT * FROM users WHERE id = ?', [$id]);
    $_SESSION = ['user_id' => $id, 'session_version' => (int)$user['session_version']];
    return new WorkspaceService($db, user_view($db, $user));
}
function queue_mutate(WorkspaceService $service, string $id, array $input, ?string $key = null): array
{
    $key ??= 'queue-admin-' . new_id();
    return $service->command($key, hash('sha256', $id . json_encode($input)), 200,
        fn() => email_admin_update($service->db, $service->viewer, $id, $input))['data'];
}
function queue_notice(PDO $db, string $key, string $title = 'Письмо очереди', ?string $request = null): array
{
    email_atomic($db, fn() => notify_user($db, 'student', $request, $title, str_repeat('Текст безопасного уведомления. ', 30), $key));
    return row($db, 'SELECT o.* FROM email_outbox o JOIN notifications n ON n.id = o.notification_id WHERE n.event_key = ?', [$key]);
}
/** Historical request-scoped row created before the delivery policy changed. */
function queue_legacy_notice(PDO $db, string $key, string $request): array
{
    email_atomic($db, fn() => notify_user($db, 'student', $request, 'Личный статус участия', 'Историческое уведомление до изменения правил.', $key));
    $item = row($db, 'SELECT o.* FROM email_outbox o JOIN notifications n ON n.id = o.notification_id WHERE n.event_key = ?', [$key]);
    if ($item) return $item;
    $notice = row($db, 'SELECT id FROM notifications WHERE event_key = ? AND user_id = ?', [$key, 'student']);
    $id = new_id();
    execute_sql($db, 'INSERT INTO email_outbox (id,event_key,user_id,notification_id,recipient_email) VALUES (?,?,?,?,?)', [$id,'legacy:' . $id,'student',$notice['id'],'student@example.test']);
    return row($db, 'SELECT * FROM email_outbox WHERE id = ?', [$id]);
}
function queue_view(PDO $db, WorkspaceService $admin, array $item): array
{
    return email_admin_item($db, $admin->viewer, $item['id']);
}
final class QueueFakeTransport implements MailTransport
{
    public array $calls = [];
    public function __construct(private array $results = []) {}
    public function send(array $message): void
    {
        if (!str_ends_with($message['toEmail'], '@example.test')) throw new RuntimeException('Real address in fake test');
        $this->calls[] = $message;
        $result = array_shift($this->results);
        if ($result instanceof Throwable) throw $result;
    }
}

$admin = queue_as($db, 'admin');
$viewer = $admin->viewer;
$teacher = user_view($db, row($db, "SELECT * FROM users WHERE id = 'teacher'"));
queue_problem(fn() => email_admin_queue($db, $teacher, []), 403, 'FORBIDDEN');
queue_problem(fn() => email_admin_item($db, $teacher, 'absent'), 403, 'FORBIDDEN');
foreach ([['state' => 'magic'], ['page' => '0'], ['page' => 1.5], ['page' => '1 OR 1'], ['perPage' => 101], ['search' => ['bad']], ['search' => str_repeat('a', 201)], ['recipient' => 'injected']] as $query) {
    queue_problem(fn() => email_admin_queue($db, $viewer, $query), 422);
}
queue_problem(fn() => email_admin_item($db, $viewer, 'absent'), 404, 'NOT_FOUND');
queue_problem(fn() => email_admin_item($db, $viewer, '../oops'), 404, 'NOT_FOUND');
$a = queue_notice($db, 'admin-queue-a', 'Первая заявка 100%_');
$b = queue_notice($db, 'admin-queue-b', 'Вторая заявка');
$c = queue_notice($db, 'admin-queue-c', 'Третья заявка');
$list = email_admin_queue($db, $viewer, ['perPage' => '2', 'page' => '1', 'state' => 'pending']);
queue_verify($list['pagination'] === ['page' => 1, 'perPage' => 2, 'total' => 3, 'pages' => 2] && count($list['items']) === 2, 'Bounded deterministic pagination');
queue_verify($list['items'][0]['id'] === $c['id'] && $list['items'][1]['id'] === $b['id'], 'Newest first uses unique dispatch order');
queue_verify(email_admin_queue($db, $viewer, ['perPage' => 2, 'page' => 2])['items'][0]['id'] === $a['id'], 'Following page contains remaining item');
queue_verify(email_admin_queue($db, $viewer, ['page' => 100])['items'] === [], 'Out-of-range page is safely empty');
queue_verify(email_admin_queue($db, $viewer, ['search' => '100%_'])['pagination']['total'] === 1, 'LIKE metacharacters are searched literally');
queue_verify(email_admin_queue($db, $viewer, ['search' => '%'])['pagination']['total'] === 1, 'Percent cannot expand search to whole queue');
queue_verify(email_admin_queue($db, $viewer, ['search' => "' OR 1=1 --"])['pagination']['total'] === 0, 'Search stays prepared data');
queue_verify(email_admin_queue($db, $viewer, ['search' => 'student@example.test'])['pagination']['total'] === 3, 'Recipient search');
$detail = queue_view($db, $admin, $a);
queue_verify(mb_strlen($list['items'][0]['notification']['text']) <= 240 && mb_strlen($detail['notification']['text']) > 240, 'List is truncated; detail retains useful message');
queue_verify($detail['allowedActions'] === ['reschedule', 'cancel'] && strlen($detail['version']) === 64, 'Pending actions and version returned');
queue_verify(!str_contains(json_encode($detail), 'fake-mail-password') && !str_contains(json_encode($list), 'fake-test-token'), 'Queue response never contains transport secrets');
queue_verify(preg_match('/Z$/D', $list['serverTime']) === 1 && preg_match('/Z$/D', $detail['availableAt']) === 1, 'Queue timestamps explicitly UTC');

foreach ([
    ['action' => 'cancel'],
    ['action' => 'delete', 'expectedVersion' => $detail['version']],
    ['action' => 'cancel', 'expectedVersion' => $detail['version'], 'recipient' => 'other@example.test'],
    ['action' => 'cancel', 'expectedVersion' => $detail['version'], 'deliverAfter' => 'tomorrow'],
    ['action' => 'reschedule', 'expectedVersion' => $detail['version']],
    ['action' => 'reschedule', 'expectedVersion' => $detail['version'], 'deliverAfter' => 'tomorrow'],
    ['action' => 'reschedule', 'expectedVersion' => $detail['version'], 'deliverAfter' => gmdate('Y-m-d\TH:i:s\Z', time() - 10)],
    ['action' => 'reschedule', 'expectedVersion' => $detail['version'], 'deliverAfter' => gmdate('Y-m-d\TH:i:s\Z', time() + 31 * 86400)],
] as $input) queue_problem(fn() => queue_mutate($admin, $a['id'], $input), 422);
$future = gmdate('Y-m-d\TH:i:s', time() + 3600) . '.000Z';
$input = ['action' => 'reschedule', 'expectedVersion' => $detail['version'], 'deliverAfter' => $future];
$changed = queue_mutate($admin, $a['id'], $input, 'queue-idempotent-reschedule')['item'];
queue_verify(str_starts_with($changed['availableAt'], substr($future, 0, 19)) && $changed['version'] !== $detail['version'], 'Reschedule saves future UTC and changes version');
queue_verify($changed['attempts'] === 0 && email_quota_status($db)['used'] === 0, 'Moving an unsent item consumes neither attempt nor quota');
$repeat = queue_mutate($admin, $a['id'], $input, 'queue-idempotent-reschedule');
queue_verify($repeat['item']['version'] === $changed['version'], 'Same idempotency key returns original successful result');
queue_problem(fn() => queue_mutate($admin, $a['id'], ['action' => 'cancel', 'expectedVersion' => $detail['version']]), 409, 'STATE_CHANGED');
$cancelled = queue_mutate($admin, $a['id'], ['action' => 'cancel', 'expectedVersion' => $changed['version']])['item'];
queue_verify($cancelled['state'] === 'cancelled' && $cancelled['lastError'] === 'ADMIN_CANCELLED' && $cancelled['allowedActions'] === [], 'Cancel preserves history without resumable action');
queue_problem(fn() => queue_mutate($admin, $a['id'], ['action' => 'retry', 'expectedVersion' => $cancelled['version']]), 409, 'STATE_CHANGED');

// Worker wins an optimistic race: old admin form cannot cancel/reschedule sent mail.
$before = queue_view($db, $admin, $b);
$fake = new QueueFakeTransport();
email_deliver($db, $fake);
queue_verify(count($fake->calls) === 2, 'Worker sends pending items, never cancelled item');
queue_problem(fn() => queue_mutate($admin, $b['id'], ['action' => 'cancel', 'expectedVersion' => $before['version']]), 409, 'STATE_CHANGED');
$sent = queue_view($db, $admin, $b);
queue_verify($sent['state'] === 'sent' && $sent['allowedActions'] === [], 'Sent is immutable');
queue_problem(fn() => queue_mutate($admin, $b['id'], ['action' => 'retry', 'expectedVersion' => $sent['version']]), 409, 'STATE_CHANGED');

$d = queue_notice($db, 'admin-queue-retry');
email_deliver($db, new QueueFakeTransport([new MailDeliveryException('SMTP_RECIPIENT_REJECTED')]));
$failed = queue_view($db, $admin, $d);
queue_verify($failed['state'] === 'failed' && in_array('retry', $failed['allowedActions'], true), 'Only known negative failure exposes manual retry');
$priorUsed = email_quota_status($db)['used'];
$retry = queue_mutate($admin, $d['id'], ['action' => 'retry', 'expectedVersion' => $failed['version']])['item'];
queue_verify($retry['state'] === 'pending' && $retry['attempts'] === $failed['attempts'] && $retry['lastError'] === 'MANUAL_RETRY_REQUESTED', 'Manual retry preserves monotonic attempt identity and marks one-shot mode');
queue_verify(email_quota_status($db)['used'] === $priorUsed, 'Retry scheduling itself does not spend quota');
$fake = new QueueFakeTransport([new MailDeliveryException('SMTP_TEMPORARY_FAILURE', true)]);
$stats = email_deliver($db, $fake);
queue_verify($stats['failed'] === 1 && $stats['retried'] === 0 && count($fake->calls) === 1, 'Manual retry is exactly one attempt even when a temporary error normally allows retries');
queue_verify(queue_view($db, $admin, $d)['attempts'] === 2 && email_quota_status($db)['used'] === $priorUsed, 'Second rejected attempt has unique released ledger entry');
$failed = queue_view($db, $admin, $d);
queue_mutate($admin, $d['id'], ['action' => 'retry', 'expectedVersion' => $failed['version']]);
$fake = new QueueFakeTransport();
queue_verify(email_deliver($db, $fake)['sent'] === 1 && queue_view($db, $admin, $d)['attempts'] === 3, 'Another explicitly requested retry may succeed without ledger collisions');

foreach (['uncertain', 'sending'] as $state) {
    $item = queue_notice($db, 'admin-queue-' . $state);
    execute_sql($db, 'UPDATE email_outbox SET state = ?, lease_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE id = ?', [$state, $item['id']]);
    $view = queue_view($db, $admin, $item);
    queue_verify($view['allowedActions'] === [], 'In-flight or unknown result is immutable');
    foreach (['retry', 'cancel', 'reschedule'] as $action) {
        $input = ['action' => $action, 'expectedVersion' => $view['version']];
        if ($action === 'reschedule') $input['deliverAfter'] = $future;
        queue_problem(fn() => queue_mutate($admin, $item['id'], $input), 409, 'STATE_CHANGED');
    }
}

foreach (['SMTP_SOMETHING_NEW', 'raw transcript secret@example.test'] as $code) {
    $item = queue_notice($db, 'admin-queue-unknown-' . new_id());
    execute_sql($db, "UPDATE email_outbox SET state = 'failed', last_error = ? WHERE id = ?", [$code, $item['id']]);
    $view = queue_view($db, $admin, $item);
    queue_verify(!in_array('retry', $view['allowedActions'], true), 'Unknown error cannot be retried');
    queue_verify($view['lastError'] === 'UNKNOWN_ERROR', 'Unknown codes and raw diagnostics are redacted');
    queue_problem(fn() => queue_mutate($admin, $item['id'], ['action' => 'retry', 'expectedVersion' => $view['version']]), 409, 'STATE_CHANGED');
    queue_verify(queue_mutate($admin, $item['id'], ['action' => 'cancel', 'expectedVersion' => $view['version']])['item']['state'] === 'cancelled', 'Failed item can still be archived by cancelling');
}

execute_sql($db, "INSERT INTO requests (id, author_id, title, description, type, location, starts_at, ends_at, audience, participant_limit) VALUES ('email-admin-event', 'teacher', 'Актуальность приглашения', 'Тест', 'help', '', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 HOUR), 'selected', 2)");
execute_sql($db, "INSERT INTO group_approvals (id, request_id, group_id, decision) VALUES ('email-admin-approval', 'email-admin-event', 'g1', 'approved')");
execute_sql($db, "INSERT INTO invitations (id, request_id, user_id, group_id) VALUES ('email-admin-invitation', 'email-admin-event', 'student', 'g1')");
$eventItem = queue_notice($db, 'invitation:email-admin-event:student', 'Приглашение', 'email-admin-event');
execute_sql($db, "UPDATE email_outbox SET state = 'failed', last_error = 'SMTP_RECIPIENT_REJECTED' WHERE id = ?", [$eventItem['id']]);
queue_verify(in_array('retry', queue_view($db, $admin, $eventItem)['allowedActions'], true), 'An unanswered future invitation can be retried after known rejection');
foreach (['reservation:' => 'reserved', 'reservation-promoted:' => 'accepted'] as $prefix => $requiredResponse) {
    $personal = queue_legacy_notice($db, $prefix . 'email-admin-invitation', 'email-admin-event');
    execute_sql($db, "UPDATE email_outbox SET state = 'failed', last_error = 'SMTP_RECIPIENT_REJECTED' WHERE id = ?", [$personal['id']]);
    foreach (['pending', 'reserved', 'accepted', 'declined', 'withdrawn'] as $response) {
        execute_sql($db, "UPDATE invitations SET response = ?, reserved_at = CASE WHEN ? = 'reserved' THEN UTC_TIMESTAMP(6) ELSE NULL END WHERE id = 'email-admin-invitation'", [$response, $response]);
        $personalView = queue_view($db, $admin, $personal);
        $retryAllowed = $prefix === 'reservation-promoted:' && $response === $requiredResponse;
        queue_verify(in_array('retry', $personalView['allowedActions'], true) === $retryAllowed, 'Legacy self-confirmation never retries; automatic promotion requires its exact accepted response');
        if (!$retryAllowed) queue_problem(fn() => queue_mutate($admin, $personal['id'], ['action' => 'retry', 'expectedVersion' => $personalView['version']]), 409, 'STATE_CHANGED');
    }
}
// State may change after admin schedules the retry but before worker delivery.
execute_sql($db, "UPDATE invitations SET response = 'accepted', reserved_at = NULL WHERE id = 'email-admin-invitation'");
$personal = row($db, "SELECT o.* FROM email_outbox o JOIN notifications n ON n.id = o.notification_id WHERE n.event_key = 'reservation-promoted:email-admin-invitation'");
$personalView = queue_view($db, $admin, $personal);
queue_mutate($admin, $personal['id'], ['action' => 'retry', 'expectedVersion' => $personalView['version']]);
execute_sql($db, "UPDATE invitations SET response = 'withdrawn', reserved_at = NULL WHERE id = 'email-admin-invitation'");
$personalFake = new QueueFakeTransport();
$personalStats = email_deliver($db, $personalFake);
queue_verify($personalStats['cancelled'] === 1 && $personalFake->calls === [], 'Worker cancels newly obsolete automatic promotion before SMTP');
queue_verify(queue_view($db, $admin, $personal)['attempts'] === 0, 'Obsolete manual retry consumes neither delivery attempt nor quota');
foreach (['answered', 'started', 'closed'] as $change) {
    if ($change === 'answered') execute_sql($db, "UPDATE invitations SET response = 'declined' WHERE id = 'email-admin-invitation'");
    if ($change === 'started') {
        execute_sql($db, "UPDATE invitations SET response = 'pending' WHERE id = 'email-admin-invitation'");
        execute_sql($db, "UPDATE requests SET starts_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE id = 'email-admin-event'");
    }
    if ($change === 'closed') execute_sql($db, "UPDATE requests SET lifecycle = 'cancelled' WHERE id = 'email-admin-event'");
    $view = queue_view($db, $admin, $eventItem);
    queue_verify(!in_array('retry', $view['allowedActions'], true), 'An obsolete invitation never exposes retry');
    queue_problem(fn() => queue_mutate($admin, $eventItem['id'], ['action' => 'retry', 'expectedVersion' => $view['version']]), 409, 'STATE_CHANGED');
}

$item = queue_notice($db, 'admin-queue-stale-recipient');
execute_sql($db, "UPDATE email_outbox SET state = 'failed', last_error = 'SMTP_RECIPIENT_REJECTED' WHERE id = ?", [$item['id']]);
foreach (['email', 'active', 'channel'] as $change) {
    if ($change === 'email') execute_sql($db, "UPDATE users SET email = 'changed@example.test' WHERE id = 'student'");
    if ($change === 'active') execute_sql($db, "UPDATE users SET active = 0 WHERE id = 'student'");
    if ($change === 'channel') execute_sql($db, "INSERT INTO notification_preferences (user_id, channel) VALUES ('student','none') ON DUPLICATE KEY UPDATE channel = 'none'");
    $view = queue_view($db, $admin, $item);
    queue_verify(!in_array('retry', $view['allowedActions'], true) && $view['blockedReason'] !== null, 'Changed recipient context blocks retry');
    queue_problem(fn() => queue_mutate($admin, $item['id'], ['action' => 'retry', 'expectedVersion' => $view['version']]), 409, 'STATE_CHANGED');
    execute_sql($db, "UPDATE users SET active = 1, email = 'student@example.test' WHERE id = 'student'");
    execute_sql($db, "DELETE FROM notification_preferences WHERE user_id = 'student'");
}
// Even a forged failed state with a known code is insufficient if the ledger has
// already accepted/uncertain/reserved history for this message.
$held = email_atomic($db, fn() => email_quota_reserve($db, mail_settings(), $item['id'], 1));
$view = queue_view($db, $admin, $item);
queue_verify(!in_array('retry', $view['allowedActions'], true), 'Reserved historical outcome blocks an unsafe duplicate');
queue_problem(fn() => queue_mutate($admin, $item['id'], ['action' => 'retry', 'expectedVersion' => $view['version']]), 409, 'STATE_CHANGED');
email_atomic($db, fn() => email_quota_finish($db, $held, 'released'));
// A tampered/reset attempt counter must not collide with a released ledger key.
$view = queue_view($db, $admin, $item);
queue_verify(!in_array('retry', $view['allowedActions'], true), 'Inconsistent attempt counter requires inspection');

// Quota remains authoritative for manually retried messages.
$item = queue_notice($db, 'admin-queue-quota-full');
execute_sql($db, "UPDATE email_outbox SET state = 'failed', attempts = 5, last_error = 'SMTP_TEMPORARY_FAILURE' WHERE id = ?", [$item['id']]);
$view = queue_view($db, $admin, $item);
queue_mutate($admin, $item['id'], ['action' => 'retry', 'expectedVersion' => $view['version']]);
$used = email_quota_status($db)['used'];
for ($index = $used; $index < 300; $index++) email_quota_record_external($db, mail_settings(), 'admin-fill-' . $index, 'now');
// Cancel any unrelated pending records, keep this item for quota deferral.
execute_sql($db, "UPDATE email_outbox SET state = 'cancelled' WHERE state = 'pending' AND id <> ?", [$item['id']]);
$fake = new QueueFakeTransport();
$stats = email_deliver($db, $fake);
queue_verify($stats['quotaDeferred'] === 1 && $fake->calls === [], 'Admin retry never overrides exhausted quota');
queue_verify(queue_view($db, $admin, $item)['attempts'] === 5, 'Waiting manual retry still consumes no attempt');

// Rights revoked while a command is waiting cannot be supplied via an old viewer.
$view = queue_view($db, $admin, $item);
execute_sql($db, "DELETE FROM user_roles WHERE user_id = 'admin' AND role = 'admin'");
queue_problem(fn() => queue_mutate($admin, $item['id'], ['action' => 'cancel', 'expectedVersion' => $view['version']]), 403, 'FORBIDDEN');
execute_sql($db, "INSERT INTO user_roles (user_id, role) VALUES ('admin','admin')");

echo "PASS: $checks email admin checks (fake transport, dedicated test database, no network)\n";
