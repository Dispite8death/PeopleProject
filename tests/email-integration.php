<?php
declare(strict_types=1);

// Отдельная БД и только подменённый транспорт. Настоящий SMTP здесь не создаётся.
if (PHP_SAPI !== 'cli' || !getenv('POKEMON_CONFIG')) exit(1);
require dirname(__DIR__) . '/app/database.php';
$config = app_config();
if (!str_ends_with($config['database']['name'], '_test')
    || ($config['mail']['username'] ?? null) !== 'fake-mail-user-never-send'
    || ($config['max']['botToken'] ?? null) !== 'fake-test-token-never-send') {
    throw new RuntimeException('Нужны отдельная тестовая БД и фиктивные настройки email/MAX.');
}
require dirname(__DIR__) . '/app/backend/email-delivery.php';
require_once dirname(__DIR__) . '/app/backend/service.php';
require_once dirname(__DIR__) . '/API/V1/student-tasks.php';

$db = database();
$checks = 0;
function mail_verify(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}

final class FakeMailTransport implements MailTransport
{
    public array $calls = [];
    public function __construct(private array $results = [], private mixed $hook = null) {}
    public function send(array $message): void
    {
        // Даже при ошибке конфигурации нельзя незаметно превратить тест в рассылку.
        if (!str_ends_with($message['toEmail'], '@example.test')) {
            throw new RuntimeException('Тестовый транспорт получил настоящий адрес.');
        }
        $this->calls[] = $message;
        if ($this->hook) ($this->hook)($message);
        $result = array_shift($this->results);
        if ($result instanceof Throwable) throw $result;
    }
}

function mail_reset(PDO $db): void
{
    execute_sql($db, 'DELETE FROM email_outbox');
    execute_sql($db, 'DELETE FROM max_outbox');
    execute_sql($db, 'DELETE FROM notifications');
    execute_sql($db, 'DELETE FROM max_links');
    execute_sql($db, 'DELETE FROM notification_preferences');
    execute_sql($db, "UPDATE users SET active = 1, email = CONCAT(id, '@example.test')");
}

function mail_notice(PDO $db, string $eventKey, string $userId = 'student', ?string $requestId = null): array
{
    max_atomic($db, fn() => notify_user($db, $userId, $requestId, 'Новое приглашение', 'Тестовая заявка <помощь> & событие', $eventKey));
    return row($db, 'SELECT * FROM notifications WHERE user_id = ? AND event_key = ?', [$userId, $eventKey]);
}

function mail_queued(PDO $db, string $eventKey): ?array
{
    return row($db, 'SELECT o.* FROM email_outbox o JOIN notifications n ON n.id = o.notification_id WHERE n.event_key = ?', [$eventKey]);
}

function mail_age_pending(PDO $db): void
{
    execute_sql($db, "UPDATE email_outbox SET available_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE state = 'pending'");
}

function mail_act_as(PDO $db, string $id): WorkspaceService
{
    $user = row($db, 'SELECT * FROM users WHERE id = ?', [$id]);
    $_SESSION = ['user_id' => $id, 'session_version' => (int)$user['session_version']];
    return new WorkspaceService($db, user_view($db, $user));
}

function mail_command(WorkspaceService $service, string $key, callable $operation): array
{
    return $service->command($key, hash('sha256', $key), 200, $operation)['data'];
}

if (($argv[1] ?? '') === '--disabled') {
    mail_verify(!mail_configured(), 'Отключённая почта не считается настроенной');
    mail_notice($db, 'email-disabled');
    mail_verify(row($db, 'SELECT id FROM notifications WHERE event_key = ?', ['email-disabled']) !== null, 'При выключенной почте личная история сохраняется');
    mail_verify(mail_queued($db, 'email-disabled') === null, 'При выключенной почте внешняя очередь не создаётся');
    $fake = new FakeMailTransport();
    $stats = email_deliver($db, $fake);
    mail_verify(array_sum($stats) === 0 && $fake->calls === [], 'Отключённая почта не выполняет доставку');
    echo "PASS: $checks disabled email checks (fake transport, no network)\n";
    exit;
}

mail_verify(mail_configured(), 'Фиктивные настройки позволяют тестировать создание очереди без реального SMTP');
mail_verify(row($db, 'SELECT id FROM notifications WHERE event_key = ?', ['email-disabled']) !== null, 'Первая фаза сохранила уведомление без SMTP');
mail_notice($db, 'email-disabled');
mail_verify(mail_queued($db, 'email-disabled') === null, 'Включение SMTP и повтор события не рассылают старую историю');
mail_reset($db);
mail_verify(notification_channel($db, 'student') === 'email', 'По умолчанию внешние уведомления идут по email');
$notice = mail_notice($db, 'email-single');
$queued = mail_queued($db, 'email-single');
mail_verify($queued !== null && $queued['state'] === 'pending', 'Почта создаёт отдельное ожидающее задание');
mail_verify((int)row($db, 'SELECT COUNT(*) AS n FROM notifications')['n'] === 1, 'Внутреннее уведомление сохраняется вместе с почтовым');
mail_verify((int)row($db, 'SELECT COUNT(*) AS n FROM max_outbox')['n'] === 0, 'Пользователю без MAX не создаётся MAX-копия');
mail_notice($db, 'email-single');
mail_verify((int)row($db, 'SELECT COUNT(*) AS n FROM email_outbox')['n'] === 1, 'Повтор события не дублирует почту');
mail_verify((int)row($db, 'SELECT COUNT(*) AS n FROM notifications')['n'] === 1, 'Повтор события не дублирует историю');
try {
    max_atomic($db, function () use ($db) {
        notify_user($db, 'student', null, 'Не отправлять', 'Отменённая транзакция', 'email-rollback');
        throw new RuntimeException('test rollback');
    });
} catch (RuntimeException $error) {
    mail_verify($error->getMessage() === 'test rollback', 'Проверочная транзакция откатилась');
}
mail_verify(mail_queued($db, 'email-rollback') === null, 'Откат бизнес-транзакции откатывает почту');
mail_verify(row($db, 'SELECT id FROM notifications WHERE event_key = ?', ['email-rollback']) === null, 'Откат не оставляет внутреннее уведомление');

$fake = new FakeMailTransport();
$stats = email_deliver($db, $fake);
$sent = mail_queued($db, 'email-single');
mail_verify($stats['sent'] === 1 && count($fake->calls) === 1, 'Одно задание доставлено один раз');
mail_verify($sent['state'] === 'sent' && $sent['sent_at'] !== null && (int)$sent['attempts'] === 1, 'Успешная доставка сохраняет состояние и попытку');
mail_verify($fake->calls[0]['toEmail'] === 'student@example.test', 'Письмо адресовано нужному пользователю');
mail_verify(str_contains($fake->calls[0]['subject'], 'Новое приглашение'), 'Тема сохраняет вид уведомления');
mail_verify(str_contains($fake->calls[0]['text'], 'Тестовая заявка <помощь> & событие'), 'Текстовый вариант сохраняет исходный текст');
mail_verify(!str_contains($fake->calls[0]['html'], '<помощь>') && str_contains($fake->calls[0]['html'], '&lt;помощь&gt;'), 'HTML экранирует данные заявки');
mail_verify(str_contains($fake->calls[0]['html'], 'https://example.test/'), 'Письмо ведёт на настроенный сайт');
mail_verify(!str_contains(json_encode($fake->calls), 'fake-mail-password') && !str_contains(json_encode($fake->calls), 'fake-test-token'), 'Шаблон не содержит секретов SMTP/MAX');
mail_verify(isset($fake->calls[0]['messageId']) && strlen($fake->calls[0]['messageId']) > 10, 'Письмо получает Message-ID');
email_deliver($db, $fake);
mail_verify(count($fake->calls) === 1, 'Успешное письмо не отправляется повторно');

mail_reset($db);
mail_notice($db, 'email-max-preferred');
execute_sql($db, "INSERT INTO max_links (user_id, max_user_id, enabled) VALUES ('student2', '987654', 1)");
max_atomic($db, fn() => notification_set_channel($db, 'student2', 'max'));
mail_notice($db, 'email-max-linked', 'student2');
mail_verify(mail_queued($db, 'email-max-linked') === null, 'Включённый MAX используется вместо одновременной email-копии');
mail_verify((int)row($db, "SELECT COUNT(*) AS n FROM max_outbox WHERE user_id = 'student2'")['n'] === 1, 'Для подписанного MAX создано одно задание');

mail_reset($db);
mail_notice($db, 'email-optout-before');
$status = max_atomic($db, fn() => notification_set_channel($db, 'student', 'none'));
mail_verify($status['channel'] === 'none' && $status['emailAvailable'] === true, 'Отказ сохраняется независимо от доступности SMTP');
mail_verify(mail_queued($db, 'email-optout-before')['state'] === 'cancelled', 'Отказ отменяет неотправленное письмо');
mail_notice($db, 'email-optout-after');
mail_verify(mail_queued($db, 'email-optout-after') === null, 'После отказа новая почтовая очередь не создаётся');
mail_verify((int)row($db, 'SELECT COUNT(*) AS n FROM notifications')['n'] === 2, 'Отказ не удаляет личную историю на сайте');
max_atomic($db, fn() => notification_set_channel($db, 'student', 'email'));
mail_verify(mail_queued($db, 'email-optout-after') === null && mail_queued($db, 'email-optout-before')['state'] === 'cancelled', 'Повторное включение не рассылает старую историю');
mail_notice($db, 'email-optin-new');
mail_verify(mail_queued($db, 'email-optin-new')['state'] === 'pending', 'Повторное включение действует для новых уведомлений');

mail_reset($db);
execute_sql($db, "INSERT INTO max_links (user_id, max_user_id, enabled) VALUES ('student', '987656', 1)");
max_atomic($db, fn() => notification_set_channel($db, 'student', 'max'));
mail_notice($db, 'email-switch-from-max');
max_atomic($db, fn() => notification_set_channel($db, 'student', 'email'));
mail_verify((int)row($db, "SELECT enabled FROM max_links WHERE user_id = 'student'")['enabled'] === 0, 'Выбор email выключает MAX-доставку, сохраняя привязку');
mail_verify(row($db, "SELECT state FROM max_outbox WHERE user_id = 'student'")['state'] === 'cancelled', 'Выбор email отменяет ожидающую MAX-копию');
mail_notice($db, 'email-switch-new');
mail_verify(mail_queued($db, 'email-switch-new')['state'] === 'pending', 'После переключения новые уведомления создают email-копию');

mail_reset($db);
execute_sql($db, "UPDATE users SET active = 0 WHERE id = 'student'");
mail_notice($db, 'email-inactive-at-enqueue');
mail_verify(mail_queued($db, 'email-inactive-at-enqueue') === null, 'Для неактивного пользователя внешняя очередь не создаётся');
mail_verify(row($db, 'SELECT id FROM notifications WHERE event_key = ?', ['email-inactive-at-enqueue']) !== null, 'Внутренняя история сохраняется для неактивного пользователя');

// Дальнейшая проверка меняет только выделенную тестовую БД и fake transport.
mail_reset($db);
mail_notice($db, 'email-address-change');
execute_sql($db, "UPDATE users SET email = 'new-address@example.test' WHERE id = 'student'");
$fake = new FakeMailTransport();
$stats = email_deliver($db, $fake);
mail_verify($stats['cancelled'] === 1 && $fake->calls === [], 'После смены email старый адрес не используется');
mail_verify(mail_queued($db, 'email-address-change')['state'] === 'cancelled', 'Задание для старого адреса отменено');

mail_reset($db);
mail_notice($db, 'email-inactive');
execute_sql($db, "UPDATE users SET active = 0 WHERE id = 'student'");
$fake = new FakeMailTransport();
$stats = email_deliver($db, $fake);
mail_verify($stats['cancelled'] === 1 && $fake->calls === [], 'Неактивному аккаунту письмо не отправляется');

mail_reset($db);
mail_notice($db, 'email-prefer-new-max');
execute_sql($db, "INSERT INTO max_links (user_id, max_user_id, enabled) VALUES ('student', '987655', 1)");
// Прямая запись намеренно обходит eager-отмену set_channel: проверяем повторную
// проверку выбранного канала самим доставщиком перед сетевым действием.
execute_sql($db, "INSERT INTO notification_preferences (user_id, channel) VALUES ('student', 'max')");
$fake = new FakeMailTransport();
$stats = email_deliver($db, $fake);
mail_verify($stats['cancelled'] === 1 && $fake->calls === [], 'Новая активная привязка MAX подавляет старую email-копию');

mail_reset($db);
mail_notice($db, 'email-permanent');
$fake = new FakeMailTransport([new MailDeliveryException('SMTP_RECIPIENT_REJECTED')]);
$stats = email_deliver($db, $fake);
$failed = mail_queued($db, 'email-permanent');
mail_verify($stats['failed'] === 1 && $failed['state'] === 'failed', 'Постоянный отказ SMTP завершает задание ошибкой');
mail_verify($failed['last_error'] === 'SMTP_RECIPIENT_REJECTED', 'В журнале только безопасный код отказа');
email_deliver($db, $fake);
mail_verify(count($fake->calls) === 1, 'Окончательный отказ не повторяется автоматически');

mail_reset($db);
mail_notice($db, 'email-transient');
$fake = new FakeMailTransport([new MailDeliveryException('SMTP_TEMPORARY_FAILURE', true), null]);
$stats = email_deliver($db, $fake);
$retry = mail_queued($db, 'email-transient');
mail_verify($stats['retried'] === 1 && $retry['state'] === 'pending', 'Временный отказ остаётся для повторной доставки');
mail_verify(strtotime($retry['available_at'] . ' UTC') > time(), 'Повтор не выполняется немедленно');
email_deliver($db, $fake);
mail_verify(count($fake->calls) === 1, 'До срока повтора новый SMTP-запрос не создаётся');
mail_age_pending($db);
$stats = email_deliver($db, $fake);
mail_verify($stats['sent'] === 1 && mail_queued($db, 'email-transient')['state'] === 'sent', 'Повтор после временного отказа успешно доставляется');
mail_verify((int)mail_queued($db, 'email-transient')['attempts'] === 2, 'Попытки доставки учитываются точно');
mail_verify($fake->calls[0]['messageId'] === $fake->calls[1]['messageId'], 'Повтор сохраняет тот же Message-ID');

mail_reset($db);
mail_notice($db, 'email-exhausted');
for ($attempt = 0; $attempt < 10; $attempt++) {
    $fake = new FakeMailTransport([new MailDeliveryException('SMTP_TEMPORARY_FAILURE', true)]);
    email_deliver($db, $fake);
    if (mail_queued($db, 'email-exhausted')['state'] !== 'pending') break;
    mail_age_pending($db);
}
$exhausted = mail_queued($db, 'email-exhausted');
mail_verify($exhausted['state'] === 'failed' && (int)$exhausted['attempts'] > 1 && (int)$exhausted['attempts'] <= 10, 'Число автоматических повторов ограничено');

foreach ([new MailDeliveryException('SMTP_RESULT_UNKNOWN', true, true), new RuntimeException('Неожиданная ошибка с конфиденциальной подробностью')] as $index => $error) {
    mail_reset($db);
    mail_notice($db, 'email-uncertain-' . $index);
    $fake = new FakeMailTransport([$error]);
    $stats = email_deliver($db, $fake);
    $item = mail_queued($db, 'email-uncertain-' . $index);
    mail_verify($stats['uncertain'] === 1 && $item['state'] === 'uncertain', 'Неизвестный результат не считается безопасным повтором');
    mail_verify(!str_contains($item['last_error'], 'конфиденциальной'), 'Внутренние подробности исключения не сохраняются');
    email_deliver($db, $fake);
    mail_verify(count($fake->calls) === 1, 'Неопределённую доставку не повторяют вслепую');
}

mail_reset($db);
mail_notice($db, 'email-interrupted');
execute_sql($db, "UPDATE email_outbox SET state = 'sending', lease_until = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND)");
$fake = new FakeMailTransport();
$stats = email_deliver($db, $fake);
mail_verify(mail_queued($db, 'email-interrupted')['state'] === 'uncertain' && $fake->calls === [], 'Прерванный worker не создаёт повтор неизвестной отправки');

mail_reset($db);
mail_notice($db, 'email-lock-first');
mail_notice($db, 'email-lock-second');
$otherDb = database();
$nestedCalls = [];
$fake = new FakeMailTransport([], function () use ($otherDb, &$nestedCalls) {
    $second = new FakeMailTransport();
    $stats = email_deliver($otherDb, $second);
    $nestedCalls[] = ['stats' => $stats, 'calls' => $second->calls];
});
$stats = email_deliver($db, $fake, 1);
mail_verify($stats['sent'] === 1 && count($fake->calls) === 1, 'Лимит пачки ограничивает число доставок');
mail_verify(count($nestedCalls) === 1 && array_sum($nestedCalls[0]['stats']) === 0 && $nestedCalls[0]['calls'] === [], 'Другой worker не доставляет ту же очередь параллельно');
$fake = new FakeMailTransport();
mail_verify(email_deliver($db, $fake)['sent'] === 1 && count($fake->calls) === 1, 'После освобождения блокировки следующее письмо доступно');

mail_reset($db);
mail_notice($db, 'email-outside-transaction');
$fake = new FakeMailTransport([], function () use ($db) {
    mail_verify(!$db->inTransaction(), 'Сетевой транспорт вызывается после фиксации транзакции');
});
email_deliver($db, $fake);

// Сквозной сценарий домена: закрытие заявки отменяет устаревшую рассылку,
// но формирует новое уведомление об отмене и сохраняет приглашения для истории.
mail_reset($db);
$teacher = mail_act_as($db, 'teacher');
$request = mail_command($teacher, 'email-create-request', fn() => $teacher->create([
    'title' => 'Проверка отмены почтовой рассылки', 'description' => 'Только тестовые данные.',
    'type' => 'help', 'location' => '', 'audience' => 'selected', 'groupIds' => ['g1'],
    'startsAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400),
    'endsAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 90000), 'limit' => null,
]));
$approval = row($db, 'SELECT id FROM group_approvals WHERE request_id = ?', [$request['id']]);
mail_command($teacher, 'email-approve-request', fn() => $teacher->decide($approval['id'], ['decision' => 'approved']));
$before = rows($db, "SELECT id FROM email_outbox WHERE state = 'pending'");
mail_verify(count($before) >= 3, 'Согласование и приглашения подготовили почтовую очередь');
mail_command($teacher, 'email-cancel-request', fn() => changeRequestLifecycle($teacher, $request['id'], 'cancel'));
foreach ($before as $item) {
    mail_verify(row($db, 'SELECT state FROM email_outbox WHERE id = ?', [$item['id']])['state'] === 'cancelled', 'Отмена гасит старые почтовые приглашения/статусы');
}
mail_verify((int)row($db, 'SELECT COUNT(*) AS n FROM invitations WHERE request_id = ?', [$request['id']])['n'] === 2, 'Отмена сохраняет историю приглашений');
$pending = rows($db, "SELECT n.title, n.text, n.user_id FROM email_outbox o JOIN notifications n ON n.id = o.notification_id WHERE o.state = 'pending'");
mail_verify(count($pending) === 2, 'Отмена поставлена студентам; автору не дублируется его собственное закрытие');
foreach ($pending as $item) {
    mail_verify($item['title'] === 'Заявка отменена' && $item['text'] === $request['title'], 'После закрытия остаётся только новое сообщение об отмене');
}
$fake = new FakeMailTransport();
$stats = email_deliver($db, $fake);
mail_verify($stats['sent'] === 2 && count($fake->calls) === 2, 'Отмена доставляется заинтересованным студентам даже для уже закрытой заявки');
$beforeCount = (int)row($db, 'SELECT COUNT(*) AS n FROM email_outbox')['n'];
mail_command($teacher, 'email-cancel-request', fn() => changeRequestLifecycle($teacher, $request['id'], 'cancel'));
mail_verify((int)row($db, 'SELECT COUNT(*) AS n FROM email_outbox')['n'] === $beforeCount, 'Повтор ключа отмены не дублирует письма');

mail_reset($db);
$teacher = mail_act_as($db, 'teacher');
$source = [
    'title' => 'Актуальность адресатов почты', 'description' => 'Только тестовые данные.',
    'type' => 'help', 'location' => '', 'audience' => 'selected', 'groupIds' => ['g1'],
    'startsAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 172800),
    'endsAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 176400), 'limit' => null,
];
$staleApproval = mail_command($teacher, 'email-stale-approval', fn() => $teacher->create($source));
execute_sql($db, "UPDATE study_groups SET curator_id = NULL WHERE id = 'g1'");
try {
    $fake = new FakeMailTransport();
    $stats = email_deliver($db, $fake);
    mail_verify($stats['cancelled'] === 1 && $fake->calls === [], 'Согласование не отправляется прежнему ответственному группы');
} finally {
    execute_sql($db, "UPDATE study_groups SET curator_id = 'teacher' WHERE id = 'g1'");
}

mail_reset($db);
$respondedRequest = mail_command($teacher, 'email-responded-create', fn() => $teacher->create($source));
$approval = row($db, 'SELECT id FROM group_approvals WHERE request_id = ?', [$respondedRequest['id']]);
mail_command($teacher, 'email-responded-approve', fn() => $teacher->decide($approval['id'], ['decision' => 'approved']));
$student = mail_act_as($db, 'student');
$invitation = row($db, "SELECT id FROM invitations WHERE request_id = ? AND user_id = 'student'", [$respondedRequest['id']]);
mail_command($student, 'email-responded-decline', fn() => $student->respond($invitation['id'], ['action' => 'decline']));
$fake = new FakeMailTransport();
email_deliver($db, $fake);
mail_verify(mail_queued($db, 'invitation:' . $respondedRequest['id'] . ':student')['state'] === 'cancelled', 'После ответа студента старое приглашение не отправляется');
mail_verify(!in_array('student@example.test', array_column($fake->calls, 'toEmail'), true), 'Ответивший студент не получает устаревший призыв ответить');
mail_verify(row($db, 'SELECT response FROM invitations WHERE id = ?', [$invitation['id']])['response'] === 'declined', 'Проверка актуальности не меняет сохранённый ответ');

mail_reset($db);
$teacher = mail_act_as($db, 'teacher');
$limited = mail_command($teacher, 'email-full-create', fn() => $teacher->create(array_replace($source, ['limit' => 1])));
$approval = row($db, 'SELECT id FROM group_approvals WHERE request_id = ?', [$limited['id']]);
mail_command($teacher, 'email-full-approve', fn() => $teacher->decide($approval['id'], ['decision' => 'approved']));
$student = mail_act_as($db, 'student');
$invitation = row($db, "SELECT id FROM invitations WHERE request_id = ? AND user_id = 'student'", [$limited['id']]);
$accepted = mail_command($student, 'email-full-accept', fn() => $student->respond($invitation['id'], ['action' => 'accept']));
$full = rows($db, "SELECT user_id, id FROM notifications WHERE request_id = ? AND title = 'Места заполнены' ORDER BY user_id", [$limited['id']]);
mail_verify(array_column($full, 'user_id') === ['teacher'], 'Полный набор уведомляет только автора; студентам и ответственным массовая копия не создаётся');
foreach ($full as $notice) {
    mail_verify(row($db, 'SELECT state FROM email_outbox WHERE notification_id = ?', [$notice['id']])['state'] === 'pending', 'У каждого адресата заполнения есть почтовое задание');
}
mail_command($student, 'email-full-accept', fn() => $student->respond($invitation['id'], ['action' => 'accept']));
mail_verify((int)row($db, "SELECT COUNT(*) AS n FROM notifications WHERE request_id = ? AND title = 'Места заполнены'", [$limited['id']])['n'] === 1, 'Повтор принятия с тем же ключом не дублирует уведомление автора о заполнении');
$fake = new FakeMailTransport();
email_deliver($db, $fake);
$fullCalls = array_values(array_filter($fake->calls, fn($message) => str_contains($message['subject'], 'Места заполнены')));
$recipients = array_column($fullCalls, 'toEmail');
sort($recipients);
mail_verify($recipients === ['teacher@example.test'], 'Fake-доставка подтверждает полный набор только автору');

// Место освободилось до сетевой доставки: сообщение «места заполнены» уже ложно.
mail_reset($db);
$teacher = mail_act_as($db, 'teacher');
$staleFullSource = array_replace($source, [
    'title' => 'Место освободилось до доставки', 'limit' => 1,
    'startsAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 259200),
    'endsAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 262800),
]);
$staleFull = mail_command($teacher, 'email-stale-full-create', fn() => $teacher->create($staleFullSource));
$approval = row($db, 'SELECT id FROM group_approvals WHERE request_id = ?', [$staleFull['id']]);
mail_command($teacher, 'email-stale-full-approve', fn() => $teacher->decide($approval['id'], ['decision' => 'approved']));
$student = mail_act_as($db, 'student');
$invitation = row($db, "SELECT id FROM invitations WHERE request_id = ? AND user_id = 'student'", [$staleFull['id']]);
mail_command($student, 'email-stale-full-accept', fn() => $student->respond($invitation['id'], ['action' => 'accept']));
$staleFullIds = array_column(rows($db, "SELECT o.id FROM email_outbox o JOIN notifications n ON n.id = o.notification_id WHERE n.request_id = ? AND n.title = 'Места заполнены' AND o.state = 'pending'", [$staleFull['id']]), 'id');
mail_verify(count($staleFullIds) === 1, 'До отмены участия единственное уведомление полного набора ожидает автора');
mail_command($student, 'email-stale-full-withdraw', fn() => $student->respond($invitation['id'], ['action' => 'withdraw']));
mail_verify($student->participantCount($staleFull['id']) === 0, 'Отмена участия освобождает последнее место до почтовой доставки');
$fake = new FakeMailTransport();
email_deliver($db, $fake);
foreach ($staleFullIds as $id) {
    mail_verify(row($db, 'SELECT state FROM email_outbox WHERE id = ?', [$id])['state'] === 'cancelled', 'Устаревшее сообщение заполнения отменено для каждого адресата');
}
mail_verify(array_filter($fake->calls, fn($message) => str_contains($message['subject'], 'Места заполнены')) === [], 'После освобождения места почта не сообщает о заполненном лимите');

// Real edit hook: cosmetic edits stay in the cabinet, changed plans notify only
// still-interested recipients and never the acting author or a refused student.
mail_reset($db);
$teacher = mail_act_as($db, 'teacher');
$planSource = array_replace($source, [
    'title' => 'Проверка существенных правок', 'location' => 'Аудитория 101',
    'startsAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 345600),
    'endsAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 349200), 'limit' => null,
]);
$plan = mail_command($teacher, 'email-plans-create', fn() => $teacher->create($planSource));
$planApproval = row($db, 'SELECT id FROM group_approvals WHERE request_id = ?', [$plan['id']])['id'];
mail_command($teacher, 'email-plans-approve', fn() => $teacher->decide($planApproval, ['decision' => 'approved']));
$initialFake = new FakeMailTransport();
email_deliver($db, $initialFake);
$student = mail_act_as($db, 'student');
$declining = row($db, 'SELECT id FROM invitations WHERE request_id = ? AND user_id = ?', [$plan['id'], 'student'])['id'];
mail_command($student, 'email-plans-refusal', fn() => $student->respond($declining, ['action' => 'decline']));
mail_verify((int)row($db, "SELECT COUNT(*) AS n FROM email_outbox WHERE state = 'pending'")['n'] === 0, 'A student refusal does not create a separate email for the author or the student');
$teacher = mail_act_as($db, 'teacher');
mail_command($teacher, 'email-plans-title', fn() => updateRequest($teacher, $plan['id'], ['title' => 'Исправленное название']));
mail_command($teacher, 'email-plans-description', fn() => updateRequest($teacher, $plan['id'], ['description' => 'Исправленное описание']));
mail_command($teacher, 'email-plans-limit', fn() => updateRequest($teacher, $plan['id'], ['limit' => 2]));
mail_verify((int)row($db, "SELECT COUNT(*) AS n FROM email_outbox WHERE state = 'pending'")['n'] === 0, 'Title, description and limit edits create no mass email');
mail_command($teacher, 'email-plans-location', fn() => updateRequest($teacher, $plan['id'], ['location' => 'Аудитория 202']));
$planQueue = rows($db, "SELECT o.*,n.event_key AS notification_event FROM email_outbox o JOIN notifications n ON n.id=o.notification_id WHERE n.request_id = ? AND o.state = 'pending'", [$plan['id']]);
mail_verify(count($planQueue) === 1 && $planQueue[0]['user_id'] === 'student2', 'Changed location notifies the pending student, excluding refused student and acting author');
mail_verify(str_starts_with($planQueue[0]['notification_event'], 'plans-updated:'), 'Material changes use a persisted semantic event for delivery and retry policy');
$beforeNoop = (int)row($db, 'SELECT COUNT(*) AS n FROM notifications')['n'];
mail_command($teacher, 'email-plans-location-noop', fn() => updateRequest($teacher, $plan['id'], ['location' => '  Аудитория 202  ']));
mail_verify((int)row($db, 'SELECT COUNT(*) AS n FROM notifications')['n'] === $beforeNoop, 'Saving the unchanged location after normalization creates no extra notification');
$planFake = new FakeMailTransport();
$planStats = email_deliver($db, $planFake);
mail_verify($planStats['sent'] === 1 && array_column($planFake->calls, 'toEmail') === ['student2@example.test'], 'Fake SMTP delivers exactly one meaningful location update');
mail_command($teacher, 'email-plans-complete', fn() => changeRequestLifecycle($teacher, $plan['id'], 'complete'));
mail_verify((int)row($db, "SELECT COUNT(*) AS n FROM email_outbox WHERE state = 'pending'")['n'] === 0, 'Completion adds no student email or author self-confirmation');

echo "PASS: $checks email queue checks (fake transport, no network)\n";
