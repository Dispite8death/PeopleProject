<?php
declare(strict_types=1);

// Only the isolated *_test database and an in-memory MAX transport.
if (PHP_SAPI !== 'cli' || !getenv('POKEMON_CONFIG')) exit(1);
require dirname(__DIR__) . '/app/database.php';
require dirname(__DIR__) . '/app/backend/max-actions.php';
require_once dirname(__DIR__) . '/app/backend/max-delivery.php';
require_once dirname(__DIR__) . '/API/V1/student-tasks.php';
if (!str_ends_with(app_config()['database']['name'], '_test') || max_settings()['botToken'] !== 'fake-test-token-never-send') {
    throw new RuntimeException('Only a dedicated test database and fake MAX configuration are allowed.');
}
$db = database();
$checks = 0;
$sequence = 0;
$maxUsers = ['teacher' => '880001', 'student' => '880002', 'student2' => '880003', 'outsider' => '880004', 'admin' => '880005'];

function action_verify(bool $condition, string $label): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($label);
    $checks++;
}

final class ActionMaxTransport implements MaxTransport
{
    public array $calls = [];
    public function __construct(public bool $failAnswers = false) {}
    public function request(string $method, string $path, array $query = [], ?array $body = null, int $timeout = 40): array
    {
        $this->calls[] = compact('method', 'path', 'query', 'body', 'timeout');
        if ($path === '/answers' && $this->failAnswers) throw new MaxApiException(503, 'FIXTURE_ANSWER_FAILURE');
        return $path === '/messages' ? ['message' => ['body' => ['mid' => 'fake-action-' . count($this->calls)]]] : ['success' => true];
    }
}

function action_actor(PDO $db, string $id): WorkspaceService
{
    $user = row($db, 'SELECT * FROM users WHERE id = ?', [$id]);
    $_SESSION = ['user_id' => $id, 'session_version' => (int)$user['session_version']];
    return new WorkspaceService($db, user_view($db, $user));
}

function action_command(WorkspaceService $service, callable $operation): array
{
    $key = 'actions_' . bin2hex(random_bytes(12));
    return $service->command($key, hash('sha256', $key), 200, $operation)['data'];
}

function action_link(PDO $db, string $userId, string $maxId): void
{
    execute_sql($db, 'INSERT INTO max_links (user_id, max_user_id, enabled) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE max_user_id = VALUES(max_user_id), enabled = 1', [$userId, $maxId]);
    max_atomic($db, fn() => notification_set_channel($db, $userId, 'max'));
}

function action_create(PDO $db, string $label, ?int $limit = null, ?array $sameTime = null): array
{
    global $sequence;
    $start = (new DateTimeImmutable('2031-05-10T01:00:00+11:00'))->modify('+' . ($sequence++ * 3) . ' hours');
    $source = [
        'title' => $label, 'description' => 'Описание приглашения: помочь провести практическую встречу.',
        'type' => 'help', 'location' => 'Корпус 2, аудитория 301', 'audience' => 'selected', 'groupIds' => ['g1'],
        'startsAt' => $start->format(DateTimeInterface::ATOM), 'endsAt' => $start->modify('+90 minutes')->format(DateTimeInterface::ATOM), 'limit' => $limit,
    ];
    if ($sameTime !== null) {
        $source['startsAt'] = $sameTime['startsAt'];
        $source['endsAt'] = $sameTime['endsAt'];
    }
    $teacher = action_actor($db, 'teacher');
    return action_command($teacher, fn() => $teacher->create($source));
}

function action_approve(PDO $db, array $request): void
{
    $teacher = action_actor($db, 'teacher');
    $approval = row($db, 'SELECT id FROM group_approvals WHERE request_id = ?', [$request['id']]);
    action_command($teacher, fn() => $teacher->decide($approval['id'], ['decision' => 'approved']));
}

function action_source(PDO $db, array $request, string $userId, string $kind, bool $sent = true, ?string $eventKey = null): array
{
    $subject = $kind === 'approval'
        ? row($db, 'SELECT * FROM group_approvals WHERE request_id = ?', [$request['id']])
        : row($db, 'SELECT * FROM invitations WHERE request_id = ? AND user_id = ?', [$request['id'], $userId]);
    $event = $eventKey ?? ($kind === 'approval' ? 'approval:' . $request['id'] . ':' . $subject['group_id'] : 'invitation:' . $request['id'] . ':' . $userId);
    $notification = row($db, 'SELECT * FROM notifications WHERE user_id = ? AND event_key = ?', [$userId, $event]);
    $outbox = row($db, 'SELECT * FROM max_outbox WHERE notification_id = ?', [$notification['id']]);
    if ($outbox === null && str_starts_with($event, 'reservation:')) {
        // The new policy keeps self-action confirmation inside UI/ACK. Retain
        // coverage for buttons on a reservation message delivered by the old version.
        global $maxUsers;
        $context = ['kind' => $kind, 'id' => $subject['id']];
        $message = max_notification_message($db, $notification, $maxUsers[$userId], $context);
        $id = new_id();
        execute_sql($db, 'INSERT INTO max_outbox (id,event_key,user_id,notification_id,max_user_id,text,attachments_json) VALUES (?,?,?,?,?,?,?)',
            [$id,'legacy:' . $id,$userId,$notification['id'],$maxUsers[$userId],$message['text'],json_encode(['version'=>1,'action'=>$context,'attachments'=>$message['attachments']],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        $outbox = row($db, 'SELECT * FROM max_outbox WHERE id = ?', [$id]);
    }
    action_verify($outbox !== null, 'Domain invitation/system notification or explicit historical reservation has a MAX source row');
    if ($sent) execute_sql($db, "UPDATE max_outbox SET state = 'sent', sent_at = UTC_TIMESTAMP() WHERE id = ?", [$outbox['id']]);
    return ['kind' => $kind, 'subject' => $subject, 'notification' => $notification, 'outbox' => $outbox, 'userId' => $userId];
}

function action_payload(array $source, string $action): string
{
    return 'pp1:' . $source['kind'] . ':' . $source['subject']['id'] . ':' . $source['notification']['id'] . ':' . $action;
}

function action_buttons(array $attachments): array
{
    $buttons = [];
    foreach ($attachments as $attachment) {
        if (($attachment['type'] ?? null) !== 'inline_keyboard') continue;
        foreach ($attachment['payload']['buttons'] ?? [] as $line) foreach ($line as $button) {
            if (($button['type'] ?? null) === 'callback') $buttons[] = $button;
        }
    }
    return $buttons;
}

function action_update(array $source, string $action, string $maxUserId, ?string $callbackId = null): array
{
    static $number = 0;
    $number++;
    return [
        'update_type' => 'message_callback',
        'callback' => ['callback_id' => $callbackId ?? 'fixture-callback-' . $number, 'timestamp' => 1900000000000 + $number,
            'payload' => action_payload($source, $action), 'user' => ['user_id' => (int)$maxUserId, 'is_bot' => false]],
        'message' => ['sender' => ['user_id' => 77777777, 'is_bot' => true],
            'recipient' => ['chat_type' => 'dialog', 'user_id' => (int)$maxUserId, 'chat_id' => (int)$maxUserId],
            'body' => ['mid' => 'fixture-message-' . $source['notification']['id'], 'text' => 'Исходное личное сообщение бота']],
    ];
}

function action_answer(ActionMaxTransport $client): array
{
    $answers = array_values(array_filter($client->calls, fn($call) => $call['path'] === '/answers'));
    action_verify(count($answers) > 0, 'Callback receives an API answer');
    $answer = $answers[count($answers) - 1];
    action_verify($answer['method'] === 'POST' && is_string($answer['query']['callback_id'] ?? null), 'Answer addresses the callback through the supported endpoint');
    $text = $answer['body']['notification'] ?? $answer['body']['message']['text'] ?? '';
    action_verify(is_string($text) && trim($text) !== '' && !str_starts_with(ltrim($text), '{'), 'Callback answer is understandable text rather than raw JSON');
    $visible = $text . "\n" . ($answer['body']['message']['text'] ?? '');
    action_verify(!preg_match('/PDOException|password_hash|code_hash|SQLSTATE|ApiProblem|\b(?:FORBIDDEN|STATE_CHANGED|EVENT_STARTED|EVENT_ENDED|CAPACITY_FULL|TIME_CONFLICT|NOT_FOUND|VALIDATION_ERROR)\b/', $visible), 'Callback answer hides raw error codes, internal exceptions and secrets');
    return $answer;
}

function action_snapshot(PDO $db): array
{
    return [
        'requests' => rows($db, 'SELECT id, lifecycle, needs_refill FROM requests ORDER BY id'),
        'approvals' => rows($db, 'SELECT id, decision, decided_by, decided_role, decided_at FROM group_approvals ORDER BY id'),
        'invitations' => rows($db, 'SELECT id, response FROM invitations ORDER BY id'),
        'notifications' => rows($db, 'SELECT id FROM notifications ORDER BY id'),
    ];
}

function action_rejected(PDO $db, array $update, string $label, bool $answer = true): void
{
    // Each case isolates its own access/state guard. The dedicated rate scenario
    // below covers the actual limit without silently testing the limit instead.
    $sender = max_numeric_id($update['callback']['user']['user_id'] ?? null);
    if ($sender !== null) execute_sql($db, 'DELETE FROM max_rate_limits WHERE bucket = ?', [hash('sha256', 'callback:' . $sender)]);
    $before = action_snapshot($db);
    $client = new ActionMaxTransport();
    max_process_update($db, $update, $client);
    action_verify(action_snapshot($db) === $before, $label);
    if ($answer) action_answer($client);
}

function action_terminal_responses(PDO $db): void
{
    global $maxUsers;
    action_link($db, 'student', $maxUsers['student']);
    foreach (['decline' => 'declined', 'withdraw' => 'withdrawn'] as $action => $expected) {
        execute_sql($db, 'DELETE FROM max_rate_limits WHERE bucket = ?', [hash('sha256', 'callback:' . $maxUsers['student'])]);
        $request = action_create($db, 'Окончательный ответ MAX ' . $action);
        action_approve($db, $request);
        $source = action_source($db, $request, 'student', 'invitation');
        $originalAccept = null;
        if ($action === 'withdraw') {
            $originalAccept = action_update($source, 'accept', $maxUsers['student']);
            max_process_update($db, $originalAccept, new ActionMaxTransport());
        }
        max_process_update($db, action_update($source, $action, $maxUsers['student']), new ActionMaxTransport());
        $before = action_snapshot($db);
        $client = new ActionMaxTransport();
        max_process_update($db, action_update($source, 'accept', $maxUsers['student']), $client);
        $answer = action_answer($client);
        action_verify(action_snapshot($db) === $before, 'Old accept button cannot change a final MAX refusal');
        action_verify(row($db, 'SELECT response FROM invitations WHERE id = ?', [$source['subject']['id']])['response'] === $expected, 'MAX refusal keeps its terminal database response');
        action_verify(action_buttons($answer['body']['message']['attachments'] ?? []) === [], 'Stale accept button is replaced with a card without participation actions');
        action_verify(str_contains(mb_strtolower($answer['body']['notification']), $action === 'decline' ? 'отказ' : 'отмен'), 'Bot explains the existing refusal or withdrawal in plain language');
        if ($originalAccept !== null) {
            action_rejected($db, $originalAccept, 'Redelivering the original successful accept after withdrawal cannot re-enrol');
        }
        $student = action_actor($db, 'student');
        $view = $student->invitationView(row($db, 'SELECT * FROM invitations WHERE id = ?', [$source['subject']['id']]));
        action_verify($view['allowedActions'] === [], 'HTTP and MAX use the same empty allowedActions after refusal');
        $other = action_create($db, 'Другая заявка после отказа MAX ' . $action);
        action_approve($db, $other);
        $otherSource = action_source($db, $other, 'student', 'invitation');
        max_process_update($db, action_update($otherSource, 'accept', $maxUsers['student']), new ActionMaxTransport());
        action_verify(row($db, 'SELECT response FROM invitations WHERE id = ?', [$otherSource['subject']['id']])['response'] === 'accepted', 'Final refusal does not prevent MAX participation in another request');
    }
}

function action_reserve_flow(PDO $db): void
{
    global $maxUsers;
    foreach (['student', 'student2', 'outsider'] as $actor) {
        action_link($db, $actor, $maxUsers[$actor]);
        execute_sql($db, 'DELETE FROM max_rate_limits WHERE bucket = ?', [hash('sha256', 'callback:' . $maxUsers[$actor])]);
    }
    // Three synthetic invitees allow a primary participant and two queue positions.
    execute_sql($db, "INSERT INTO group_memberships (user_id, group_id) VALUES ('outsider', 'g1') ON DUPLICATE KEY UPDATE group_id = VALUES(group_id)");
    $request = action_create($db, 'Очередь резерва MAX', 1);
    action_approve($db, $request);
    $primary = action_source($db, $request, 'student', 'invitation');
    $waiting = action_source($db, $request, 'student2', 'invitation');
    $last = action_source($db, $request, 'outsider', 'invitation');
    max_process_update($db, action_update($primary, 'accept', $maxUsers['student']), new ActionMaxTransport());

    $before = action_snapshot($db);
    $client = new ActionMaxTransport();
    max_process_update($db, action_update($waiting, 'accept', $maxUsers['student2']), $client);
    $answer = action_answer($client);
    action_verify(action_snapshot($db) === $before, 'Old ordinary accept cannot silently join a reserve queue when full');
    $buttons = array_column(action_buttons($answer['body']['message']['attachments'] ?? []), 'payload');
    action_verify(in_array(action_payload($waiting, 'reserve_prompt'), $buttons, true)
        && !in_array(action_payload($waiting, 'reserve'), $buttons, true), 'Full invitation first offers the reserve warning, not direct enrollment');

    $prompt = action_update($waiting, 'reserve_prompt', $maxUsers['student2']);
    $client = new ActionMaxTransport();
    max_process_update($db, $prompt, $client);
    $answer = action_answer($client);
    action_verify(action_snapshot($db) === $before, 'Opening the warning does not record participation or send domain notifications');
    $text = $answer['body']['message']['text'] ?? '';
    foreach (['Основных мест', 'резерв', 'автоматически', 'сразу'] as $fragment) action_verify(str_contains($text, $fragment), 'Reserve warning explains no main slot, automatic promotion and a possible freed slot');
    action_verify(array_column(action_buttons($answer['body']['message']['attachments'] ?? []), 'payload')
        === [action_payload($waiting, 'reserve'), action_payload($waiting, 'reserve_back')], 'Warning requires explicit confirmation and offers a non-mutating way back');
    max_process_update($db, $prompt, new ActionMaxTransport());
    action_verify(action_snapshot($db) === $before, 'Redelivering a warning callback cannot reserve a place');
    max_process_update($db, action_update($waiting, 'reserve_back', $maxUsers['student2']), new ActionMaxTransport());
    action_verify(action_snapshot($db) === $before, 'Back from a reserve warning leaves the invitation pending');

    $client = new ActionMaxTransport();
    $confirmation = action_update($waiting, 'reserve', $maxUsers['student2']);
    max_process_update($db, $confirmation, $client);
    $answer = action_answer($client);
    action_verify(row($db, 'SELECT response FROM invitations WHERE id = ?', [$waiting['subject']['id']])['response'] === 'reserved', 'Only explicit reserve confirmation joins the queue');
    action_verify(str_contains($answer['body']['message']['text'] ?? '', 'Ваша позиция в очереди: 1.'), 'Reserved student sees own first queue position');
    action_verify(array_column(action_buttons($answer['body']['message']['attachments'] ?? []), 'payload') === [action_payload($waiting, 'withdraw')], 'A reserve card offers exit rather than another accept');
    $reserved = action_snapshot($db);
    max_process_update($db, $confirmation, new ActionMaxTransport());
    action_verify(action_snapshot($db) === $reserved, 'The same reserve confirmation cannot duplicate queue entries or domain notifications');

    max_process_update($db, action_update($last, 'reserve_prompt', $maxUsers['outsider']), new ActionMaxTransport());
    $client = new ActionMaxTransport();
    max_process_update($db, action_update($last, 'reserve', $maxUsers['outsider']), $client);
    $answer = action_answer($client);
    action_verify(str_contains($answer['body']['message']['text'] ?? '', 'Ваша позиция в очереди: 2.'), 'Second reserve student sees own FIFO position');
    $visible = json_encode($answer['body'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    action_verify(!str_contains($visible, $waiting['subject']['id']) && !str_contains($visible, $maxUsers['student2'])
        && !str_contains($visible, 'student2'), 'Reserve cards expose no other student identity or invitation');

    $lastReservation = action_source($db, $request, 'outsider', 'invitation', true, 'reservation:' . $last['subject']['id']);
    execute_sql($db, 'UPDATE notifications SET event_key = ? WHERE id = ?', ['reservation:' . $last['subject']['id'] . ':unexpected', $lastReservation['notification']['id']]);
    try {
        action_rejected($db, action_update($lastReservation, 'withdraw', $maxUsers['outsider']), 'A reservation event prefix without an exact key is not trusted');
    } finally {
        execute_sql($db, 'UPDATE notifications SET event_key = ? WHERE id = ?', ['reservation:' . $last['subject']['id'], $lastReservation['notification']['id']]);
    }
    max_process_update($db, action_update($lastReservation, 'withdraw', $maxUsers['outsider']), new ActionMaxTransport());
    action_verify(row($db, 'SELECT response FROM invitations WHERE id = ?', [$last['subject']['id']])['response'] === 'withdrawn', 'A delivered reservation notification can exit its own queue entry');
    foreach (['reserve', 'accept', 'reserve_prompt'] as $action) {
        $before = action_snapshot($db);
        $client = new ActionMaxTransport();
        max_process_update($db, action_update($last, $action, $maxUsers['outsider']), $client);
        $answer = action_answer($client);
        action_verify(action_snapshot($db) === $before, 'Leaving reserve is terminal even for old reserve, prompt or accept buttons');
        action_verify(action_buttons($answer['body']['message']['attachments'] ?? []) === [], 'A final queue withdrawal cannot expose a confirmation or enrollment button');
    }

    max_process_update($db, action_update($primary, 'withdraw', $maxUsers['student']), new ActionMaxTransport());
    action_verify(row($db, 'SELECT response FROM invitations WHERE id = ?', [$waiting['subject']['id']])['response'] === 'accepted', 'Freed primary slot automatically promotes the first reserve student');
    $promoted = action_source($db, $request, 'student2', 'invitation', true, 'reservation-promoted:' . $waiting['subject']['id']);
    $viewer = user_view($db, row($db, 'SELECT * FROM users WHERE id = ?', ['student2']));
    $message = max_action_presentation($db, 'invitation', $waiting['subject']['id'], $promoted['notification']['id'], $viewer);
    action_verify(str_starts_with($message['text'], 'Место освободилось, участие подтверждено')
        && str_contains($message['text'], 'автоматически переведены'), 'Promotion notification explicitly explains automatic confirmed participation');
    execute_sql($db, 'UPDATE notifications SET event_key = ? WHERE id = ?', ['reservation-promoted:' . $waiting['subject']['id'] . ':unexpected', $promoted['notification']['id']]);
    try {
        action_rejected($db, action_update($promoted, 'withdraw', $maxUsers['student2']), 'A promotion event prefix without an exact key is not trusted');
    } finally {
        execute_sql($db, 'UPDATE notifications SET event_key = ? WHERE id = ?', ['reservation-promoted:' . $waiting['subject']['id'], $promoted['notification']['id']]);
    }
    max_process_update($db, action_update($promoted, 'withdraw', $maxUsers['student2']), new ActionMaxTransport());
    action_verify(row($db, 'SELECT response FROM invitations WHERE id = ?', [$waiting['subject']['id']])['response'] === 'withdrawn', 'A delivered promotion notification retains the normal own-participation action');

    // A slot may become free while the user is reading the reserve warning.
    $race = action_create($db, 'Место освободилось во время предупреждения MAX', 1);
    action_approve($db, $race);
    $racePrimary = action_source($db, $race, 'student', 'invitation');
    $raceWaiting = action_source($db, $race, 'student2', 'invitation');
    max_process_update($db, action_update($racePrimary, 'accept', $maxUsers['student']), new ActionMaxTransport());
    max_process_update($db, action_update($raceWaiting, 'reserve_prompt', $maxUsers['student2']), new ActionMaxTransport());
    max_process_update($db, action_update($racePrimary, 'withdraw', $maxUsers['student']), new ActionMaxTransport());
    max_process_update($db, action_update($raceWaiting, 'reserve', $maxUsers['student2']), new ActionMaxTransport());
    action_verify(row($db, 'SELECT response FROM invitations WHERE id = ?', [$raceWaiting['subject']['id']])['response'] === 'accepted', 'Explicit consent may immediately confirm participation when the slot was freed during the warning');
}

function action_start_boundary(PDO $db): void
{
    global $maxUsers;
    foreach (['student', 'student2', 'outsider'] as $actor) {
        action_link($db, $actor, $maxUsers[$actor]);
        execute_sql($db, 'DELETE FROM max_rate_limits WHERE bucket = ?', [hash('sha256', 'callback:' . $maxUsers[$actor])]);
    }
    execute_sql($db, "INSERT INTO group_memberships (user_id, group_id) VALUES ('outsider', 'g1') ON DUPLICATE KEY UPDATE group_id = VALUES(group_id)");
    $request = action_create($db, 'Начало закрывает запись и изменения MAX', 1);
    action_approve($db, $request);
    $primary = action_source($db, $request, 'student', 'invitation');
    $reserve = action_source($db, $request, 'student2', 'invitation');
    $pending = action_source($db, $request, 'outsider', 'invitation');
    max_process_update($db, action_update($primary, 'accept', $maxUsers['student']), new ActionMaxTransport());
    max_process_update($db, action_update($reserve, 'reserve', $maxUsers['student2']), new ActionMaxTransport());
    $service = action_actor($db, 'student');
    $context = max_action_context($db, $maxUsers['student'], max_action_payload(action_payload($primary, 'withdraw')));
    action_verify(str_contains(max_action_current_text($context), 'До начала'), 'Before start the bot states the actual withdrawal deadline');
    execute_sql($db, 'UPDATE requests SET starts_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE), ends_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE id = ?', [$request['id']]);
    $before = action_snapshot($db);
    foreach ([[$primary, 'student', []], [$reserve, 'student2', []], [$pending, 'outsider', [action_payload($pending, 'decline')]]] as [$source, $actor, $expectedButtons]) {
        $viewer = action_actor($db, $actor)->viewer;
        $message = max_action_presentation($db, 'invitation', $source['subject']['id'], $source['notification']['id'], $viewer, true);
        action_verify(str_starts_with($message['text'], 'Мероприятие началось'), 'Started invitation card has an explicit current-state heading');
        action_verify(array_column(action_buttons($message['attachments']), 'payload') === $expectedButtons, 'Started cards keep only pending refusal, never participation or reserve confirmation');
        action_verify(!preg_match('/можно отменить|можно выйти|система автоматически подтвердит|Записаться в резерв\?|Нажмите «Участвую»/u', $message['text']), 'Started cards do not promise enrollment, promotion or withdrawal');
    }
    foreach ([[$primary, 'student', 'withdraw'], [$reserve, 'student2', 'withdraw'], [$pending, 'outsider', 'accept'], [$pending, 'outsider', 'reserve'], [$pending, 'outsider', 'reserve_prompt'], [$pending, 'outsider', 'reserve_back']] as [$source, $actor, $action]) {
        $client = new ActionMaxTransport();
        max_process_update($db, action_update($source, $action, $maxUsers[$actor]), $client);
        $answer = action_answer($client);
        action_verify(action_snapshot($db) === $before, 'Stale MAX participation and reserve controls cannot mutate a started event');
        action_verify(str_contains($answer['body']['notification'], 'уже началось'), 'Started actions receive a readable explanation rather than a raw error code');
        $expected = $actor === 'outsider' ? [action_payload($pending, 'decline')] : [];
        action_verify(array_column(action_buttons($answer['body']['message']['attachments'] ?? []), 'payload') === $expected, 'Stale controls are replaced with the current started-event buttons');
    }
    max_process_update($db, action_update($pending, 'decline', $maxUsers['outsider']), new ActionMaxTransport());
    action_verify(row($db, 'SELECT response FROM invitations WHERE id = ?', [$pending['subject']['id']])['response'] === 'declined', 'Pending participant may still record refusal after start and before end');
    action_verify(row($db, 'SELECT response FROM invitations WHERE id = ?', [$primary['subject']['id']])['response'] === 'accepted'
        && row($db, 'SELECT response FROM invitations WHERE id = ?', [$reserve['subject']['id']])['response'] === 'reserved', 'Started primary and reserve membership remain unchanged by pending refusal');
    execute_sql($db, 'UPDATE requests SET ends_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE id = ?', [$request['id']]);
    $before = action_snapshot($db);
    foreach ([[$pending, 'outsider', 'decline'], [$primary, 'student', 'withdraw']] as [$source, $actor, $action]) {
        $client = new ActionMaxTransport();
        max_process_update($db, action_update($source, $action, $maxUsers[$actor]), $client);
        $answer = action_answer($client);
        action_verify(action_snapshot($db) === $before, 'Ended events reject even pending refusal without changing state');
        action_verify(str_contains($answer['body']['notification'], 'уже закончилось'), 'Ended-event explanation takes precedence over started-event explanation');
        action_verify(action_buttons($answer['body']['message']['attachments'] ?? []) === [], 'Ended cards expose no participation actions');
    }
}

foreach ($maxUsers as $userId => $maxId) action_link($db, $userId, $maxId);

if (in_array('--start-only', $argv, true)) {
    action_start_boundary($db);
    echo "PASS: $checks start-boundary MAX callback/action checks (fake transport, no network)\n";
    exit;
}

if (in_array('--reserve-only', $argv, true)) {
    action_reserve_flow($db);
    echo "PASS: $checks reserve MAX callback/action checks (fake transport, no network)\n";
    exit;
}

if (in_array('--terminal-only', $argv, true)) {
    action_terminal_responses($db);
    echo "PASS: $checks terminal MAX callback/action checks (fake transport, no network)\n";
    exit;
}

// Complete callback chain, with the first source delivered through the real outbox code.
$request = action_create($db, 'Полная цепочка кнопок MAX');
$source = action_source($db, $request, 'teacher', 'approval', false);
$client = new ActionMaxTransport();
max_deliver($db, $client);
$messages = array_values(array_filter($client->calls, fn($call) => $call['path'] === '/messages' && (string)($call['query']['user_id'] ?? '') === $maxUsers['teacher']));
action_verify(count($messages) === 1, 'Representative receives one actionable approval message');
$message = $messages[0]['body'];
foreach (['Полная цепочка кнопок MAX', 'Описание приглашения', 'Корпус 2, аудитория 301', '2031', '01:00', '02:30'] as $text) {
    action_verify(str_contains($message['text'], $text), 'Approval message includes title, description, place and event time');
}
$buttons = action_buttons($message['attachments']);
action_verify(array_column($buttons, 'payload') === [action_payload($source, 'approve'), action_payload($source, 'reject')], 'Approval buttons carry the bounded notification-bound payload');
$approve = action_update($source, 'approve', $maxUsers['teacher']);
$client = new ActionMaxTransport();
max_process_update($db, $approve, $client);
action_answer($client);
action_verify(row($db, 'SELECT decision FROM group_approvals WHERE id = ?', [$source['subject']['id']])['decision'] === 'approved', 'Approve callback commits the representative decision');
action_verify((int)row($db, 'SELECT COUNT(*) AS n FROM invitations WHERE request_id = ?', [$request['id']])['n'] === 2, 'Approve callback creates student invitations');
$afterApprove = action_snapshot($db);
$rateBefore = row($db, 'SELECT attempts FROM max_rate_limits WHERE bucket = ?', [hash('sha256', 'callback:' . $maxUsers['teacher'])])['attempts'];
max_process_update($db, $approve, new ActionMaxTransport());
action_verify(action_snapshot($db) === $afterApprove, 'Redelivery of one identical callback does not apply a second decision');
action_verify(row($db, 'SELECT attempts FROM max_rate_limits WHERE bucket = ?', [hash('sha256', 'callback:' . $maxUsers['teacher'])])['attempts'] === $rateBefore, 'Exact duplicate does not consume callback rate budget');
action_rejected($db, action_update($source, 'reject', $maxUsers['teacher']), 'Another callback after a decision cannot reverse it');

$studentSource = action_source($db, $request, 'student', 'invitation');
$viewer = user_view($db, row($db, 'SELECT * FROM users WHERE id = ?', ['student']));
$presentation = max_action_presentation($db, 'invitation', $studentSource['subject']['id'], $studentSource['notification']['id'], $viewer);
action_verify(array_column(action_buttons($presentation['attachments']), 'payload') === [action_payload($studentSource, 'accept'), action_payload($studentSource, 'decline')], 'Student gets accept/decline callback actions');
foreach (['Описание приглашения', 'Корпус 2, аудитория 301', '2031'] as $text) action_verify(str_contains($presentation['text'], $text), 'Student sees original event details before choosing');
$accept = action_update($studentSource, 'accept', $maxUsers['student'], 'shared-keyboard-id');
$client = new ActionMaxTransport();
max_process_update($db, $accept, $client);
$answer = action_answer($client);
action_verify(row($db, 'SELECT response FROM invitations WHERE id = ?', [$studentSource['subject']['id']])['response'] === 'accepted', 'Accept callback reserves a place');
action_verify(in_array(action_payload($studentSource, 'withdraw'), array_column(action_buttons($answer['body']['message']['attachments'] ?? []), 'payload'), true), 'Accepted message exposes cancellation of own participation');
$accepted = action_snapshot($db);
max_process_update($db, $accept, new ActionMaxTransport());
action_verify(action_snapshot($db) === $accepted, 'Repeated accept event does not add notifications or reserve twice');
action_rejected($db, action_update($studentSource, 'accept', $maxUsers['student']), 'Another accept after the answer is already accepted does not mutate history');
$withdraw = action_update($studentSource, 'withdraw', $maxUsers['student'], 'shared-keyboard-id');
$client = new ActionMaxTransport();
max_process_update($db, $withdraw, $client);
action_answer($client);
action_verify(row($db, 'SELECT response FROM invitations WHERE id = ?', [$studentSource['subject']['id']])['response'] === 'withdrawn', 'Same keyboard callback id with a new payload/time permits a later explicit withdrawal');
action_verify(row($db, 'SELECT needs_refill FROM requests WHERE id = ?', [$request['id']])['needs_refill'] == 0, 'An unlimited request does not retain a fixed-capacity refill warning');
$second = action_source($db, $request, 'student2', 'invitation');
max_process_update($db, action_update($second, 'decline', $maxUsers['student2']), new ActionMaxTransport());
action_verify(row($db, 'SELECT response FROM invitations WHERE id = ?', [$second['subject']['id']])['response'] === 'declined', 'Decline callback saves only the current student answer');

$rejected = action_create($db, 'Отклонение рассылки');
$source = action_source($db, $rejected, 'teacher', 'approval');
max_process_update($db, action_update($source, 'reject', $maxUsers['teacher']), new ActionMaxTransport());
action_verify(row($db, 'SELECT decision FROM group_approvals WHERE id = ?', [$source['subject']['id']])['decision'] === 'rejected', 'Reject callback saves refusal of distribution');
action_verify((int)row($db, 'SELECT COUNT(*) AS n FROM invitations WHERE request_id = ?', [$rejected['id']])['n'] === 0, 'Reject never creates student invitations');

// Security matrix against real notification/outbox ownership, with no network.
$secured = action_create($db, 'Проверка границ доступа');
action_approve($db, $secured);
$source = action_source($db, $secured, 'student', 'invitation');
action_rejected($db, action_update($source, 'accept', $maxUsers['outsider']), 'Another linked student cannot act on a foreign notification');
$otherSource = action_source($db, $secured, 'student2', 'invitation');
$forged = action_update($source, 'accept', $maxUsers['student']);
$forged['callback']['payload'] = 'pp1:invitation:' . $source['subject']['id'] . ':' . $otherSource['notification']['id'] . ':accept';
action_rejected($db, $forged, 'A real notification for another user cannot replace the bound nonce');
$otherRequest = action_create($db, 'Подмена предмета кнопки');
action_approve($db, $otherRequest);
$ownOtherSource = action_source($db, $otherRequest, 'student', 'invitation');
$forged = action_update($source, 'accept', $maxUsers['student']);
$forged['callback']['payload'] = 'pp1:invitation:' . $ownOtherSource['subject']['id'] . ':' . $source['notification']['id'] . ':accept';
action_rejected($db, $forged, 'A valid own notification cannot authorize another request subject');
$forged = action_update($source, 'accept', $maxUsers['student']);
$forged['callback']['payload'] = 'pp1:invitation:' . $source['subject']['id'] . ':' . new_id() . ':accept';
action_rejected($db, $forged, 'Unknown notification id cannot authorize an action');
$originalEnvelope = row($db, 'SELECT attachments_json FROM max_outbox WHERE notification_id = ?', [$source['notification']['id']])['attachments_json'];
$changedEnvelope = json_decode($originalEnvelope, true, 512, JSON_THROW_ON_ERROR);
$changedEnvelope['action']['id'] = 'another-subject';
execute_sql($db, 'UPDATE max_outbox SET attachments_json = ? WHERE notification_id = ?', [json_encode($changedEnvelope, JSON_THROW_ON_ERROR), $source['notification']['id']]);
try { action_rejected($db, action_update($source, 'accept', $maxUsers['student']), 'Delivered action metadata must identify the same subject'); }
finally { execute_sql($db, 'UPDATE max_outbox SET attachments_json = ? WHERE notification_id = ?', [$originalEnvelope, $source['notification']['id']]); }
foreach (['pp1:invitation:x:y:approve', 'pp1:approval:x:y:accept', 'pp1:invitation:x:y:accept:admin', 'pp1:invitation:../x:y:accept', '{"role":"admin","action":"accept"}', 'pp2:invitation:x:y:accept', ''] as $payload) {
    $forged = action_update($source, 'accept', $maxUsers['student']);
    $forged['callback']['payload'] = $payload;
    action_rejected($db, $forged, 'Arbitrary payload cannot supply role or authority');
}
foreach (['group', 'nonbot', 'foreign-recipient', 'bot-user', 'string-timestamp', 'missing-timestamp'] as $case) {
    $bad = action_update($source, 'accept', $maxUsers['student']);
    if ($case === 'group') $bad['message']['recipient']['chat_type'] = 'chat';
    if ($case === 'nonbot') $bad['message']['sender']['is_bot'] = false;
    if ($case === 'foreign-recipient') $bad['message']['recipient']['user_id'] = (int)$maxUsers['outsider'];
    if ($case === 'bot-user') $bad['callback']['user']['is_bot'] = true;
    if ($case === 'string-timestamp') $bad['callback']['timestamp'] = '1900000000001';
    if ($case === 'missing-timestamp') unset($bad['callback']['timestamp']);
    action_rejected($db, $bad, 'Untrusted callback source is ignored: ' . $case, false);
}
execute_sql($db, "DELETE FROM user_roles WHERE user_id = 'student' AND role = 'student'");
try {
    $bad = action_update($source, 'accept', $maxUsers['student']);
    $bad['callback']['user']['roles'] = ['student', 'admin'];
    action_rejected($db, $bad, 'Current database role, not callback metadata, controls participation');
} finally {
    execute_sql($db, "INSERT INTO user_roles (user_id, role) VALUES ('student', 'student')");
}
execute_sql($db, "UPDATE users SET active = 0 WHERE id = 'student'");
try { action_rejected($db, action_update($source, 'accept', $maxUsers['student']), 'Inactive account cannot use an old card'); }
finally { execute_sql($db, "UPDATE users SET active = 1 WHERE id = 'student'"); }
max_atomic($db, fn() => max_unlink($db, 'student'));
action_rejected($db, action_update($source, 'accept', $maxUsers['student']), 'Unlinked MAX identity cannot use an old card');
action_link($db, 'student', $maxUsers['student']);
execute_sql($db, "UPDATE max_links SET max_user_id = '880099' WHERE user_id = 'student'");
try { action_rejected($db, action_update($source, 'accept', '880099'), 'Rebinding to another MAX identity does not transfer a delivered notification'); }
finally { execute_sql($db, 'UPDATE max_links SET max_user_id = ? WHERE user_id = ?', [$maxUsers['student'], 'student']); }
execute_sql($db, "UPDATE max_outbox SET state = 'pending' WHERE notification_id = ?", [$source['notification']['id']]);
action_rejected($db, action_update($source, 'accept', $maxUsers['student']), 'A never-delivered outbox source cannot authorize a callback');
execute_sql($db, "UPDATE max_outbox SET state = 'sent' WHERE notification_id = ?", [$source['notification']['id']]);
$adminSession = action_actor($db, 'admin');
$session = $_SESSION;
max_atomic($db, fn() => max_update_preferences($db, 'student', ['enabled' => false]));
$client = new ActionMaxTransport();
max_process_update($db, action_update($source, 'accept', $maxUsers['student']), $client);
action_answer($client);
action_verify(row($db, 'SELECT response FROM invitations WHERE id = ?', [$source['subject']['id']])['response'] === 'accepted', 'Turning notifications off does not prohibit an explicit action on a delivered card');
action_verify(notification_channel($db, 'student') === 'none', 'Explicit callback does not silently re-enable subscriptions');
action_verify($_SESSION === $session, 'Callback identity cannot inherit or replace a browser administrator session');
action_link($db, 'student', $maxUsers['student']);

$changed = action_create($db, 'Смена ответственного');
$approvalSource = action_source($db, $changed, 'teacher', 'approval');
execute_sql($db, "INSERT IGNORE INTO user_roles (user_id, role) VALUES ('admin', 'curator')");
execute_sql($db, "UPDATE study_groups SET curator_id = 'admin' WHERE id = 'g1'");
try { action_rejected($db, action_update($approvalSource, 'approve', $maxUsers['teacher']), 'Former representative cannot use a stale approval card'); }
finally { execute_sql($db, "UPDATE study_groups SET curator_id = 'teacher' WHERE id = 'g1'"); }

$expiredApproval = action_create($db, 'Согласование после окончания');
$expiredSource = action_source($db, $expiredApproval, 'teacher', 'approval');
execute_sql($db, 'UPDATE requests SET starts_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR), ends_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE id = ?', [$expiredApproval['id']]);
action_rejected($db, action_update($expiredSource, 'approve', $maxUsers['teacher']), 'Representative cannot approve after the event has ended');
$viewer = user_view($db, row($db, 'SELECT * FROM users WHERE id = ?', ['teacher']));
$expiredCard = max_action_presentation($db, 'approval', $expiredSource['subject']['id'], $expiredSource['notification']['id'], $viewer);
action_verify(action_buttons($expiredCard['attachments']) === [], 'Expired representative card does not keep decision buttons');

foreach (['cancel', 'complete', 'ended', 'missing'] as $case) {
    $closed = action_create($db, 'Недоступная заявка: ' . $case);
    action_approve($db, $closed);
    $source = action_source($db, $closed, 'student', 'invitation');
    if (in_array($case, ['cancel', 'complete'], true)) {
        $teacher = action_actor($db, 'teacher');
        action_command($teacher, fn() => changeRequestLifecycle($teacher, $closed['id'], $case));
    } elseif ($case === 'ended') {
        execute_sql($db, 'UPDATE requests SET starts_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR), ends_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE id = ?', [$closed['id']]);
    } else {
        execute_sql($db, 'DELETE FROM invitations WHERE id = ?', [$source['subject']['id']]);
    }
    action_rejected($db, action_update($source, 'accept', $maxUsers['student']), 'Closed, expired or removed target remains unchanged: ' . $case);
}

$full = action_create($db, 'Последнее место', 1);
action_approve($db, $full);
$fullStudent = action_source($db, $full, 'student', 'invitation');
$fullOther = action_source($db, $full, 'student2', 'invitation');
max_process_update($db, action_update($fullStudent, 'accept', $maxUsers['student']), new ActionMaxTransport());
action_verify(row($db, 'SELECT response FROM invitations WHERE id = ?', [$fullStudent['subject']['id']])['response'] === 'accepted', 'First callback reserves the sole place before testing the competing accept');
action_rejected($db, action_update($fullOther, 'accept', $maxUsers['student2']), 'Last place cannot be accepted by another callback after capacity fills');

$overlap = action_create($db, 'Пересечение участия', null, $full);
action_approve($db, $overlap);
$overlapSource = action_source($db, $overlap, 'student', 'invitation');
action_rejected($db, action_update($overlapSource, 'accept', $maxUsers['student']), 'Current accepted overlap is checked for MAX just as for HTTP');

// Failure to acknowledge a committed action is not a reason to execute it twice.
$ack = action_create($db, 'Сбой подтверждения MAX');
$ackSource = action_source($db, $ack, 'teacher', 'approval');
$update = action_update($ackSource, 'approve', $maxUsers['teacher']);
$broken = new ActionMaxTransport(true);
try { max_process_update($db, $update, $broken); } catch (MaxApiException) {}
action_verify(row($db, 'SELECT decision FROM group_approvals WHERE id = ?', [$ackSource['subject']['id']])['decision'] === 'approved', 'API acknowledgement failure does not roll back the saved decision');
action_verify((int)row($db, 'SELECT COUNT(*) AS n FROM invitations WHERE request_id = ?', [$ack['id']])['n'] === 2, 'Acknowledgement failure preserves the created invitations');
$saved = action_snapshot($db);
action_verify((int)row($db, "SELECT COUNT(*) AS n FROM max_outbox WHERE notification_id IS NULL AND state = 'pending'")['n'] > 0, 'Failed acknowledgement preserves a durable fallback reply');
max_process_update($db, $update, new ActionMaxTransport());
action_verify(action_snapshot($db) === $saved, 'Redelivery after an acknowledgement failure cannot reapply the decision');

// The callback shares an existing transaction, so no API acknowledgement can
// escape before that transaction commits; an outer rollback removes its work.
$nested = action_create($db, 'Внешняя транзакция callback');
$nestedSource = action_source($db, $nested, 'teacher', 'approval');
$nestedUpdate = action_update($nestedSource, 'approve', $maxUsers['teacher']);
$beforeNested = action_snapshot($db);
$client = new ActionMaxTransport();
try {
    max_atomic($db, function () use ($db, $nestedUpdate, $nestedSource, $client) {
        max_process_update($db, $nestedUpdate, $client);
        action_verify($db->inTransaction() && $client->calls === [], 'Nested callback does not acknowledge through MAX before outer commit');
        action_verify(row($db, 'SELECT decision FROM group_approvals WHERE id = ?', [$nestedSource['subject']['id']])['decision'] === 'approved', 'Nested callback participates in its caller transaction');
        throw new RuntimeException('ROLLBACK_FIXTURE_OUTER_TRANSACTION');
    });
} catch (RuntimeException $error) {
    action_verify($error->getMessage() === 'ROLLBACK_FIXTURE_OUTER_TRANSACTION', 'Expected outer transaction rollback');
}
action_verify(action_snapshot($db) === $beforeNested, 'Outer rollback removes callback decision, invitations and notifications');
max_process_update($db, $nestedUpdate, new ActionMaxTransport());
action_verify(row($db, 'SELECT decision FROM group_approvals WHERE id = ?', [$nestedSource['subject']['id']])['decision'] === 'approved', 'Rollback did not persist a dedupe marker that would lose a later retry');

// Twenty deliberate new callback events are permitted, exact duplicates cost
// nothing, and a new withdrawal beyond the limit must not change participation.
$limited = action_create($db, 'Лимит нажатий callback');
action_approve($db, $limited);
$limitedSource = action_source($db, $limited, 'student', 'invitation');
$bucket = hash('sha256', 'callback:' . $maxUsers['student']);
execute_sql($db, 'DELETE FROM max_rate_limits WHERE bucket = ?', [$bucket]);
$first = action_update($limitedSource, 'accept', $maxUsers['student']);
max_process_update($db, $first, new ActionMaxTransport());
for ($index = 1; $index < 20; $index++) max_process_update($db, action_update($limitedSource, 'accept', $maxUsers['student']), new ActionMaxTransport());
action_verify((int)row($db, 'SELECT attempts FROM max_rate_limits WHERE bucket = ?', [$bucket])['attempts'] === 20, 'New callback attempts reach the explicit twenty-per-minute limit');
max_process_update($db, $first, new ActionMaxTransport());
action_verify((int)row($db, 'SELECT attempts FROM max_rate_limits WHERE bucket = ?', [$bucket])['attempts'] === 20, 'Exact duplicate remains free even after the rate budget is exhausted');
$beforeLimited = action_snapshot($db);
$client = new ActionMaxTransport();
max_process_update($db, action_update($limitedSource, 'withdraw', $maxUsers['student']), $client);
action_answer($client);
action_verify(action_snapshot($db) === $beforeLimited, 'Rate-limited callback cannot withdraw or create business notifications');
execute_sql($db, 'UPDATE max_rate_limits SET window_started = ? WHERE bucket = ?', [time() - 61, $bucket]);
max_process_update($db, action_update($limitedSource, 'withdraw', $maxUsers['student']), new ActionMaxTransport());
action_verify(row($db, 'SELECT response FROM invitations WHERE id = ?', [$limitedSource['subject']['id']])['response'] === 'withdrawn', 'A fresh callback works again after the rate window expires');

// A delayed acknowledgement must not deliver an obsolete "accepted" assertion
// after a later withdrawal and request cancellation have already succeeded.
$late = action_create($db, 'Запоздавший ответ после отмены');
action_approve($db, $late);
$lateSource = action_source($db, $late, 'student', 'invitation');
max_process_update($db, action_update($lateSource, 'accept', $maxUsers['student']), new ActionMaxTransport(true));
action_verify(row($db, 'SELECT response FROM invitations WHERE id = ?', [$lateSource['subject']['id']])['response'] === 'accepted', 'Acceptance is committed even though the immediate MAX acknowledgement failed');
$fallback = row($db, "SELECT id FROM max_outbox WHERE notification_id IS NULL AND max_user_id = ? AND event_key LIKE 'reply:callback:%' AND state = 'pending' ORDER BY dispatch_order DESC LIMIT 1", [$maxUsers['student']]);
action_verify($fallback !== null, 'Failed acceptance acknowledgement left a durable pending fallback');
max_process_update($db, action_update($lateSource, 'withdraw', $maxUsers['student']), new ActionMaxTransport());
action_verify(row($db, 'SELECT response FROM invitations WHERE id = ?', [$lateSource['subject']['id']])['response'] === 'withdrawn', 'A later callback successfully withdraws that participation');
$teacher = action_actor($db, 'teacher');
action_command($teacher, fn() => changeRequestLifecycle($teacher, $late['id'], 'cancel'));
action_verify(row($db, 'SELECT lifecycle FROM requests WHERE id = ?', [$late['id']])['lifecycle'] === 'cancelled', 'The request can also close before the old fallback is delivered');
// Isolate this one old callback reply; other fixture messages are not part of
// this delivery assertion and no real recipient/transport is involved.
execute_sql($db, "UPDATE max_outbox SET state = 'cancelled' WHERE state = 'pending' AND id <> ?", [$fallback['id']]);
execute_sql($db, 'UPDATE max_outbox SET available_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE id = ?', [$fallback['id']]);
$delivery = new ActionMaxTransport();
$stats = max_deliver($db, $delivery);
$messages = array_values(array_filter($delivery->calls, fn($call) => $call['path'] === '/messages'));
action_verify($stats['sent'] === 1 && count($messages) === 1, 'The delayed callback fallback is delivered through the fake outbox transport');
$text = $messages[0]['body']['text'];
action_verify(is_string($text) && trim($text) !== '' && !str_starts_with(ltrim($text), '{'), 'Delayed fallback remains readable plain text');
action_verify(!preg_match('/(?:ваше\s+)?участие\s+подтверждено/ui', $text), 'Delayed fallback never claims the obsolete accepted participation');
action_verify((bool)preg_match('/актуальн|текущ|статус|карточк|кабинет|повтор/ui', $text), 'Delayed fallback explains how to obtain the current result');
action_verify(!preg_match('/PDOException|SQLSTATE|ApiProblem|\b(?:STATE_CHANGED|EVENT_ENDED|CAPACITY_FULL|TIME_CONFLICT)\b/', $text), 'Delayed fallback does not expose raw internal errors');

action_terminal_responses($db);
action_reserve_flow($db);
action_start_boundary($db);
echo "PASS: $checks MAX callback/action checks (fake transport, no network)\n";
