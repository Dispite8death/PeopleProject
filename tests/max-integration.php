<?php
declare(strict_types=1);

// Тесты работают только с fake transport и выделенной БД *_test.
if (PHP_SAPI !== 'cli' || !getenv('POKEMON_CONFIG')) exit(1);
require dirname(__DIR__) . '/app/database.php';
require dirname(__DIR__) . '/app/backend/max-link.php';
require dirname(__DIR__) . '/app/backend/notifications.php';
if (!str_ends_with(app_config()['database']['name'], '_test') || max_settings()['botToken'] !== 'fake-test-token-never-send') {
    throw new RuntimeException('Нужны отдельная тестовая БД и fake MAX token.');
}
$db = database();
$checks = 0;
function verify(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}
function expect_problem(callable $operation, int $status, string $code): void
{
    try {
        $operation();
    } catch (ApiProblem $error) {
        verify($error->status === $status && $error->errorCode === $code, 'Неожиданный тип ошибки: ' . $code);
        return;
    }
    throw new RuntimeException('Ожидалась ошибка: ' . $code);
}
function act_as(PDO $db, string $id): void
{
    $user = row($db, 'SELECT session_version FROM users WHERE id = ?', [$id]);
    $_SESSION = ['user_id' => $id, 'session_version' => (int)$user['session_version']];
}
function inbound(string $sender, string $text, string $mid): array
{
    return [
        'update_type' => 'message_created',
        'message' => [
            'recipient' => ['chat_type' => 'dialog'],
            'sender' => ['user_id' => $sender, 'is_bot' => false],
            'body' => ['mid' => $mid, 'text' => $text],
        ],
    ];
}
function outbox_count(PDO $db): int
{
    return (int)row($db, 'SELECT COUNT(*) AS n FROM max_outbox')['n'];
}
function last_reply(PDO $db, string $mid): string
{
    $key = 'reply:' . hash('sha256', 'message_created:' . $mid);
    return row($db, 'SELECT text FROM max_outbox WHERE event_key = ?', [$key])['text'] ?? '';
}
function reply_buttons(PDO $db, string $mid): array
{
    $key = 'reply:' . hash('sha256', 'message_created:' . $mid);
    $reply = row($db, 'SELECT attachments_json FROM max_outbox WHERE event_key = ?', [$key]);
    $attachments = json_decode($reply['attachments_json'] ?? 'null', true, 512, JSON_THROW_ON_ERROR);
    verify(is_array($attachments) && count($attachments) === 1 && $attachments[0]['type'] === 'inline_keyboard', 'Ответ содержит одну inline-клавиатуру');
    $buttons = array_merge(...$attachments[0]['payload']['buttons']);
    foreach ($buttons as $button) {
        verify(array_keys($button) === ['type', 'text'] && $button['type'] === 'message', 'Кнопка отправляет только видимую подпись, без callback/payload/id/секретов');
    }
    return array_column($buttons, 'text');
}
function reset_replies(PDO $db, string $sender): void
{
    execute_sql($db, 'DELETE FROM max_rate_limits WHERE bucket = ?', [hash('sha256', 'reply:' . $sender)]);
}

/** Фикстура явно выбирает MAX: одна привязка больше не означает подписку. */
function test_link_max(PDO $db, string $userId, string $maxId): void
{
    execute_sql($db, 'INSERT INTO max_links (user_id, max_user_id, enabled) VALUES (?, ?, 1)', [$userId, $maxId]);
    execute_sql($db, "INSERT INTO notification_preferences (user_id, channel) VALUES (?, 'max') ON DUPLICATE KEY UPDATE channel = 'max'", [$userId]);
}

act_as($db, 'student');
$status = max_status($db, 'student');
verify($status['available'] === true && $status['linked'] === false && $status['notificationsEnabled'] === false, 'Исходный статус MAX');
verify($status['botUrl'] === 'https://max.ru/test_only_bot', 'URL тестового бота');
foreach ([[], ['consent' => false], ['consent' => 'true']] as $input) {
    expect_problem(fn() => max_issue_code($db, $input), 422, 'VALIDATION_ERROR');
}
$issued = max_issue_code($db, ['consent' => true]);
verify(is_string($issued['code']) && preg_match('/^[0-9]{12}$/D', $issued['code']) === 1, 'Код состоит из 12 цифр');
verify(abs(strtotime($issued['expiresAt']) - time() - 600) <= 2, 'Код действует 10 минут');
$stored = row($db, 'SELECT * FROM max_link_codes WHERE user_id = ?', ['student']);
verify($stored['code_hash'] === hash('sha256', $issued['code']), 'В БД только хеш кода');
verify(!str_contains(json_encode($stored), $issued['code']), 'Код не хранится открыто');
expect_problem(fn() => max_issue_code($db, ['consent' => true]), 429, 'TOO_MANY_ATTEMPTS');

$before = outbox_count($db);
$invalid = inbound('888', '000000000000', 'invalid-code');
verify(max_process_update($db, $invalid), 'Неверный код обработан');
verify(!str_contains(last_reply($db, 'invalid-code'), '000000000000'), 'Неверный код не отражается в ответе');
verify(max_status($db, 'student')['linked'] === false, 'Неверный код ничего не связывает');
verify(outbox_count($db) === $before + 1, 'Ответ поставлен в локальную очередь');
verify(max_process_update($db, $invalid) === false && outbox_count($db) === $before + 1, 'Повтор события не создаёт новый ответ');

$success = inbound('123456', $issued['code'], 'link-student');
verify(max_process_update($db, $success), 'Правильный код обработан');
$status = max_status($db, 'student');
verify($status['linked'] === true && $status['notificationsEnabled'] === true, 'Профиль привязан с согласованными уведомлениями');
verify(row($db, 'SELECT max_user_id FROM max_links WHERE user_id = ?', ['student'])['max_user_id'] === '123456', 'Связан правильный MAX ID');
verify(row($db, 'SELECT user_id FROM max_link_codes WHERE user_id = ?', ['student']) === null, 'Код погашен после применения');
$before = outbox_count($db);
verify(max_process_update($db, $success) === false && outbox_count($db) === $before, 'Повтор успешного обновления идемпотентен');
verify(!str_contains(last_reply($db, 'link-student'), $issued['code']), 'Бот не возвращает одноразовый код');
verify(reply_buttons($db, 'link-student') === ['Состояние', 'Отключить уведомления', 'Удалить привязку'], 'После привязки доступны понятные действия');
$linkMenu = row($db, 'SELECT attachments_json FROM max_outbox WHERE event_key = ?', ['reply:' . hash('sha256', 'message_created:link-student')])['attachments_json'];
verify(!str_contains($linkMenu, $issued['code']) && !str_contains($linkMenu, 'student') && !str_contains($linkMenu, '123456'), 'Клавиатура привязки не содержит код или идентификаторы');
verify(reply_buttons($db, 'invalid-code') === ['Состояние'], 'Без привязки показано только доступное состояние');

act_as($db, 'student2');
$otherCode = max_issue_code($db, ['consent' => true]);
max_process_update($db, inbound('123456', $otherCode['code'], 'link-conflict'));
verify(max_status($db, 'student2')['linked'] === false, 'Один MAX ID нельзя связать с двумя профилями');
verify(max_status($db, 'student')['linked'] === true, 'Предыдущая привязка сохранена');
execute_sql($db, 'UPDATE max_link_codes SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE user_id = ?', ['student2']);
max_process_update($db, inbound('222', $otherCode['code'], 'expired-code'));
verify(max_status($db, 'student2')['linked'] === false, 'Просроченный код отклонён');
execute_sql($db, 'UPDATE max_link_codes SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 31 SECOND) WHERE user_id = ?', ['student2']);
$renewed = max_issue_code($db, ['consent' => true]);
max_process_update($db, inbound('222', $renewed['code'], 'link-student2'));
verify(max_status($db, 'student2')['linked'], 'Новый код после cooldown принимается');

act_as($db, 'student');
$secondMaxCode = max_issue_code($db, ['consent' => true]);
max_process_update($db, inbound('444', $secondMaxCode['code'], 'link-other-max'));
verify(row($db, 'SELECT max_user_id FROM max_links WHERE user_id = ?', ['student'])['max_user_id'] === '123456', 'Профиль нельзя незаметно перепривязать к другому MAX ID');
for ($i = 0; $i < 21; $i++) max_process_update($db, inbound('333', '000000000000', 'guess-' . $i));
verify((int)row($db, 'SELECT attempts FROM max_rate_limits WHERE bucket = ?', [hash('sha256', 'link:333')])['attempts'] === 20, 'Перебор ограничен 20 попытками');
verify(last_reply($db, 'guess-20') === '', 'После исчерпания лимита ответов новые сообщения не ставятся в очередь');

$before = outbox_count($db);
$groupMessage = inbound('123456', '/status', 'group-chat');
$groupMessage['message']['recipient']['chat_type'] = 'chat';
verify(max_process_update($db, $groupMessage) === false, 'Групповые чаты игнорируются');
$missingMid = inbound('123456', '/status', '');
verify(max_process_update($db, $missingMid) === false, 'Событие без mid отклонено');
$botMessage = inbound('123456', '/status', 'bot-message');
$botMessage['message']['sender']['is_bot'] = true;
verify(max_process_update($db, $botMessage) === false, 'Сообщения других ботов игнорируются');
verify(max_process_update($db, inbound('not-numeric', '/status', 'bad-sender')) === false, 'Некорректный MAX ID отклонён');
verify(max_process_update($db, ['update_type' => 'unexpected']) === false, 'Неизвестный тип события игнорируется');
verify(outbox_count($db) === $before, 'Игнорируемые события не создают ответы');

max_atomic($db, fn() => notify_user($db, 'student', null, 'Новое приглашение', 'Посмотрите подробности в кабинете.', 'max-test-notification'));
$views = notification_views($db, 'student');
verify(count($views) === 1 && $views[0]['title'] === 'Новое приглашение', 'Уведомление видно только в личном списке');
verify(notification_views($db, 'student2') === [], 'Чужой список уведомлений пуст');
verify(set_equals(array_keys($views[0]), ['id', 'title', 'text', 'requestId', 'createdAt']), 'DTO уведомления не содержит секретов/внутренних причин');
$queued = row($db, 'SELECT * FROM max_outbox WHERE user_id = ? AND notification_id IS NOT NULL', ['student']);
verify($queued && $queued['state'] === 'pending' && $queued['max_user_id'] === '123456', 'Согласованное уведомление поставлено в очередь MAX');
max_process_update($db, inbound('123456', '/off', 'off-command'));
verify(max_status($db, 'student')['notificationsEnabled'] === false, '/off отключает уведомления');
verify(row($db, 'SELECT state FROM max_outbox WHERE id = ?', [$queued['id']])['state'] === 'cancelled', '/off отменяет неотправленные уведомления');
$before = outbox_count($db);
max_atomic($db, fn() => notify_user($db, 'student', null, 'После отключения', 'Только внутри сайта.', 'max-test-optout'));
verify(outbox_count($db) === $before, 'После отказа новые уведомления не ставятся в MAX очередь');
verify(count(notification_views($db, 'student')) === 2, 'Внутренние уведомления сохраняются после отказа от MAX');
max_process_update($db, inbound('123456', '/on', 'on-command'));
verify(max_status($db, 'student')['notificationsEnabled'] === true, '/on включает уведомления');
$before = outbox_count($db);
verify(max_process_update($db, ['update_type' => 'bot_stopped', 'user' => ['user_id' => '222'], 'timestamp' => 123]), 'Системная остановка бота обработана');
verify(max_status($db, 'student2')['notificationsEnabled'] === false && outbox_count($db) === $before, 'bot_stopped отключает доставку без ответного сообщения');
expect_problem(fn() => max_update_preferences($db, 'student', ['enabled' => 'false']), 422, 'VALIDATION_ERROR');
max_atomic($db, fn() => max_update_preferences($db, 'student', ['enabled' => false]));
verify(max_status($db, 'student')['notificationsEnabled'] === false, 'Настройки сайта принимают boolean');
max_atomic($db, fn() => max_update_preferences($db, 'student', ['enabled' => true]));
max_process_update($db, inbound('123456', '/unlink', 'unlink-command'));
verify(max_status($db, 'student')['linked'] === false, '/unlink удаляет привязку');
verify(row($db, 'SELECT user_id FROM max_link_codes WHERE user_id = ?', ['student']) === null, 'Отвязка гасит оставшиеся коды');
expect_problem(fn() => max_update_preferences($db, 'student', ['enabled' => true]), 409, 'MAX_NOT_LINKED');
max_atomic($db, fn() => max_unlink($db, 'student2'));
verify(max_status($db, 'student2')['linked'] === false, 'Отвязка через сайт работает');

// Лимит очереди ответов не должен мешать выполнению команд отказа от сообщений.
$before = outbox_count($db);
test_link_max($db, 'student', '666');
for ($i = 0; $i < 12; $i++) max_process_update($db, inbound('666', '/status', 'reply-flood-' . $i));
verify(outbox_count($db) === $before + 10, 'Не более десяти ответов одному отправителю за минуту');
max_process_update($db, inbound('666', '/off', 'limited-off'));
verify(max_status($db, 'student')['notificationsEnabled'] === false, '/off действует при исчерпанном лимите ответов');
max_process_update($db, inbound('666', '/on', 'limited-on'));
verify(max_status($db, 'student')['notificationsEnabled'] === true, '/on действует независимо от лимита ответов');
max_process_update($db, inbound('666', '/unlink', 'limited-unlink'));
verify(max_status($db, 'student')['linked'] === false, '/unlink действует при исчерпанном лимите ответов');
verify(outbox_count($db) === $before + 10, 'Управляющие команды не обходят ограничение очереди ответов');
max_process_update($db, inbound('666', '000000000000', 'limited-code'));
verify((int)row($db, 'SELECT attempts FROM max_rate_limits WHERE bucket = ?', [hash('sha256', 'link:666')])['attempts'] === 1, 'Попытки кодов считаются даже при подавленном ответе');
execute_sql($db, 'UPDATE max_rate_limits SET window_started = ? WHERE bucket = ?', [time() - 61, hash('sha256', 'reply:666')]);
max_process_update($db, inbound('666', '/status', 'reply-after-window'));
verify(outbox_count($db) === $before + 11, 'После окончания окна ответы снова доступны');

// Message-кнопки приходят тем же доверенным событием и действуют только от sender.
test_link_max($db, 'student', '777');
max_process_update($db, inbound('777', 'Состояние', 'button-status'));
verify(str_contains(last_reply($db, 'button-status'), 'уведомления включены'), 'Кнопка состояния показывает текущую привязку');
max_atomic($db, fn() => notify_user($db, 'student', null, 'До отключения кнопкой', 'Личное сообщение.', 'button-pending-off'));
$buttonPending = row($db, 'SELECT o.id FROM max_outbox o JOIN notifications n ON n.id = o.notification_id WHERE n.user_id = ? AND n.event_key = ?', ['student', 'button-pending-off']);
max_process_update($db, inbound('777', 'Отключить уведомления', 'button-off'));
verify(!max_status($db, 'student')['notificationsEnabled'] && row($db, 'SELECT state FROM max_outbox WHERE id = ?', [$buttonPending['id']])['state'] === 'cancelled', 'Кнопка отключения отменяет ожидающие личные уведомления');
verify(reply_buttons($db, 'button-off') === ['Состояние', 'Включить уведомления', 'Удалить привязку'], 'После отключения предлагается включение');
max_process_update($db, inbound('777', 'Отключить уведомления', 'button-off-old'));
verify(!max_status($db, 'student')['notificationsEnabled'], 'Старая кнопка отключения не переключает уведомления обратно');
max_process_update($db, inbound('777', 'Включить уведомления', 'button-on'));
verify(max_status($db, 'student')['notificationsEnabled'], 'Кнопка включения включает доставку');
verify(reply_buttons($db, 'button-on') === ['Состояние', 'Отключить уведомления', 'Удалить привязку'], 'После включения доступна кнопка отключения');

$prompt = inbound('777', 'Удалить привязку', 'button-unlink-prompt');
max_process_update($db, $prompt);
verify(max_status($db, 'student')['linked'], 'Первая кнопка удаления только запрашивает подтверждение');
verify(reply_buttons($db, 'button-unlink-prompt') === ['Да, удалить привязку', 'Отмена'], 'Для удаления требуется явное подтверждение или отмена');
$pendingConfirmation = row($db, 'SELECT * FROM max_bot_confirmations WHERE max_user_id = ?', ['777']);
verify($pendingConfirmation['user_id'] === 'student' && abs(strtotime($pendingConfirmation['expires_at'] . ' UTC') - time() - 120) <= 2, 'Подтверждение относится к текущему профилю и действует две минуты');
$before = outbox_count($db);
verify(!max_process_update($db, $prompt) && outbox_count($db) === $before, 'Повтор запроса подтверждения не создаёт второй ответ');
max_process_update($db, inbound('778', 'Да, удалить привязку', 'button-other-sender'));
verify(max_status($db, 'student')['linked'] && row($db, 'SELECT user_id FROM max_bot_confirmations WHERE max_user_id = ?', ['777']) !== null, 'Другой отправитель не может подтвердить чужое удаление');
max_process_update($db, inbound('777', 'Отмена', 'button-cancel'));
verify(max_status($db, 'student')['linked'] && row($db, 'SELECT user_id FROM max_bot_confirmations WHERE max_user_id = ?', ['777']) === null, 'Отмена удаляет ожидание, сохраняя привязку');
verify(reply_buttons($db, 'button-cancel') === ['Состояние', 'Отключить уведомления', 'Удалить привязку'], 'Отмена возвращает главное меню');
max_process_update($db, inbound('777', 'Да, удалить привязку', 'button-confirm-after-cancel'));
verify(max_status($db, 'student')['linked'], 'Подтверждение без актуального запроса не удаляет привязку');
max_process_update($db, inbound('777', 'Удалить привязку', 'button-expired-prompt'));
execute_sql($db, 'UPDATE max_bot_confirmations SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE max_user_id = ?', ['777']);
max_process_update($db, inbound('777', 'Да, удалить привязку', 'button-expired-confirm'));
verify(max_status($db, 'student')['linked'], 'Просроченное подтверждение не действует');

reset_replies($db, '777');
max_process_update($db, inbound('777', 'Удалить привязку', 'button-other-action-prompt'));
max_process_update($db, inbound('777', 'Состояние', 'button-other-action-status'));
max_process_update($db, inbound('777', 'Да, удалить привязку', 'button-other-action-confirm'));
verify(max_status($db, 'student')['linked'], 'Другое действие отменяет предыдущее подтверждение');
max_process_update($db, inbound('777', 'Удалить привязку', 'button-site-preference-prompt'));
max_atomic($db, fn() => max_update_preferences($db, 'student', ['enabled' => false]));
verify(row($db, 'SELECT user_id FROM max_bot_confirmations WHERE max_user_id = ?', ['777']) === null, 'Настройка через сайт сбрасывает старое подтверждение');
max_process_update($db, inbound('777', 'Да, удалить привязку', 'button-site-preference-confirm'));
verify(max_status($db, 'student')['linked'] && !max_status($db, 'student')['notificationsEnabled'], 'Старая кнопка не удаляет привязку после отказа через сайт');
max_process_update($db, inbound('777', 'Удалить привязку', 'button-stop-prompt'));
$before = outbox_count($db);
max_process_update($db, ['update_type' => 'bot_stopped', 'user' => ['user_id' => '777'], 'timestamp' => 456]);
verify(outbox_count($db) === $before && row($db, 'SELECT user_id FROM max_bot_confirmations WHERE max_user_id = ?', ['777']) === null, 'Остановка диалога отменяет подтверждение без ответного сообщения');
max_process_update($db, inbound('777', 'Удалить привязку', 'button-reassign-prompt'));
max_atomic($db, fn() => max_unlink($db, 'student'));
test_link_max($db, 'student2', '777');
max_process_update($db, inbound('777', 'Да, удалить привязку', 'button-reassigned-confirm'));
verify(max_status($db, 'student2')['linked'], 'Старая кнопка не удаляет другую новую привязку того же отправителя');
max_atomic($db, fn() => max_unlink($db, 'student2'));

reset_replies($db, '777');
test_link_max($db, 'student', '777');
max_process_update($db, inbound('777', 'Удалить привязку', 'button-code-refresh-prompt'));
act_as($db, 'student');
$freshCode = max_issue_code($db, ['consent' => true]);
max_process_update($db, inbound('777', $freshCode['code'], 'button-code-refresh'));
verify(row($db, 'SELECT user_id FROM max_bot_confirmations WHERE max_user_id = ?', ['777']) === null, 'Повторная привязка кодом сбрасывает подтверждение');
max_process_update($db, inbound('777', 'Да, удалить привязку', 'button-after-code-confirm'));
verify(max_status($db, 'student')['linked'], 'Старая кнопка не действует после повторного применения кода');
max_atomic($db, fn() => notify_user($db, 'student', null, 'До удаления кнопкой', 'Личное сообщение.', 'button-pending-unlink'));
$buttonPending = row($db, 'SELECT o.id FROM max_outbox o JOIN notifications n ON n.id = o.notification_id WHERE n.user_id = ? AND n.event_key = ?', ['student', 'button-pending-unlink']);
max_process_update($db, inbound('777', 'Удалить привязку', 'button-valid-prompt'));
verify(row($db, 'SELECT state FROM max_outbox WHERE id = ?', [$buttonPending['id']])['state'] === 'pending', 'Запрос подтверждения ещё не отзывает доставку');
$confirm = inbound('777', 'Да, удалить привязку', 'button-valid-confirm');
max_process_update($db, $confirm);
verify(!max_status($db, 'student')['linked'] && row($db, 'SELECT state FROM max_outbox WHERE id = ?', [$buttonPending['id']])['state'] === 'cancelled', 'Подтверждение удаляет привязку и отменяет ожидающие уведомления');
verify(reply_buttons($db, 'button-valid-confirm') === ['Состояние'], 'После удаления остаётся меню непривязанного профиля');
$before = outbox_count($db);
verify(!max_process_update($db, $confirm) && outbox_count($db) === $before, 'Повтор подтверждения не повторяет операцию и ответ');

// Лимит подавляет ответы, но кнопки отзыва согласия продолжают действовать.
reset_replies($db, '777');
test_link_max($db, 'student', '777');
for ($i = 0; $i < 10; $i++) max_process_update($db, inbound('777', 'Состояние', 'button-rate-' . $i));
$before = outbox_count($db);
max_process_update($db, inbound('777', 'Отключить уведомления', 'button-limited-off'));
verify(!max_status($db, 'student')['notificationsEnabled'], 'Кнопка отключения работает при лимите ответов');
max_process_update($db, inbound('777', 'Включить уведомления', 'button-limited-on'));
verify(max_status($db, 'student')['notificationsEnabled'], 'Кнопка включения работает при лимите ответов');
max_process_update($db, inbound('777', 'Удалить привязку', 'button-limited-unlink'));
max_process_update($db, inbound('777', 'Да, удалить привязку', 'button-limited-confirm'));
verify(!max_status($db, 'student')['linked'] && outbox_count($db) === $before, 'Подтверждённое кнопочное удаление работает, не обходя лимит ответов');

function set_equals(array $left, array $right): bool
{
    sort($left); sort($right); return $left === $right;
}

$workerFile = dirname(__DIR__) . '/app/backend/max-delivery.php';
if (($argv[1] ?? '') === '--linkage-only') {
    echo "PASS: $checks MAX linkage/notification checks (fake configuration, no network)\n";
    exit;
}
if (!is_file($workerFile)) throw new RuntimeException('Сначала реализуйте max-worker.php или используйте --linkage-only.');
require $workerFile;
final class FakeMaxTransport implements MaxTransport
{
    public array $calls = [];
    public function __construct(private array $results = []) {}
    public function request(string $method, string $path, array $query = [], ?array $body = null, int $timeout = 40): array
    {
        $this->calls[] = compact('method', 'path', 'query', 'body', 'timeout');
        $result = array_shift($this->results) ?? ['message' => ['body' => ['mid' => 'fake-mid']]];
        if ($result instanceof Throwable) throw $result;
        return $result;
    }
}
function clear_queue(PDO $db): void
{
    execute_sql($db, 'DELETE FROM max_outbox');
}
function queue_test(PDO $db, string $key, ?string $userId = null, string $recipient = '123456'): string
{
    $id = new_id();
    execute_sql($db, 'INSERT INTO max_outbox (id, event_key, user_id, max_user_id, text) VALUES (?, ?, ?, ?, ?)', [$id, 'delivery-test:' . $key, $userId, $recipient, 'Тестовое уведомление']);
    return $id;
}
clear_queue($db);
$id = queue_test($db, 'success');
$fake = new FakeMaxTransport();
$stats = max_deliver($db, $fake);
$sent = row($db, 'SELECT * FROM max_outbox WHERE id = ?', [$id]);
verify($stats['sent'] === 1 && $sent['state'] === 'sent' && (int)$sent['attempts'] === 1 && $sent['sent_at'] !== null, 'Успешная доставка зафиксирована');
verify(count($fake->calls) === 1 && $fake->calls[0]['method'] === 'POST' && $fake->calls[0]['path'] === '/messages' && $fake->calls[0]['query']['user_id'] === '123456', 'Доставщик вызывает только fake transport');
verify($fake->calls[0]['body']['attachments'] === max_reply_keyboard($db, '123456'), 'Обычное уведомление без snapshot получает доступное главное меню');
max_deliver($db, $fake);
verify(count($fake->calls) === 1, 'Отправленное сообщение повторно не доставляется');

clear_queue($db);
reset_replies($db, '779');
max_process_update($db, inbound('779', 'Состояние', 'button-delivery'));
$snapshot = row($db, 'SELECT attachments_json FROM max_outbox WHERE event_key = ?', ['reply:' . hash('sha256', 'message_created:button-delivery')])['attachments_json'];
$fake = new FakeMaxTransport();
max_deliver($db, $fake);
verify(count($fake->calls) === 1 && $fake->calls[0]['body']['attachments'] === json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR), 'Доставщик отправляет сохранённую клавиатуру вместе с текстом');

clear_queue($db);
foreach ([['ffffffff-ffff-4fff-afff-ffffffffffff', 'Первый'], ['00000000-0000-4000-a000-000000000000', 'Второй']] as [$id, $text]) {
    execute_sql($db, "INSERT INTO max_outbox (id, event_key, max_user_id, text, created_at) VALUES (?, ?, ?, ?, '2026-01-01 00:00:00')", [$id, 'fifo:' . $id, '123456', $text]);
}
$fake = new FakeMaxTransport();
max_deliver($db, $fake);
verify(array_column(array_column($fake->calls, 'body'), 'text') === ['Первый', 'Второй'], 'FIFO сохраняет порядок постановки при одинаковой секунде и обратном порядке UUID');

clear_queue($db);
$id = queue_test($db, 'bad-request');
$fake = new FakeMaxTransport([new MaxApiException(400, 'BAD_REQUEST')]);
$stats = max_deliver($db, $fake);
verify($stats['failed'] === 1 && row($db, 'SELECT state FROM max_outbox WHERE id = ?', [$id])['state'] === 'failed', 'Окончательная ошибка помечена failed');
max_deliver($db, $fake);
verify(count($fake->calls) === 1, 'Окончательная ошибка не вызывает автоматические повторы');

foreach ([0, 503] as $httpStatus) {
    clear_queue($db);
    $id = queue_test($db, 'uncertain-' . $httpStatus);
    $fake = new FakeMaxTransport([new MaxApiException($httpStatus, 'NO_CONFIRMATION')]);
    $stats = max_deliver($db, $fake);
    verify($stats['uncertain'] === 1 && row($db, 'SELECT state FROM max_outbox WHERE id = ?', [$id])['state'] === 'uncertain', 'Неизвестный результат отмечен uncertain');
    max_deliver($db, $fake);
    verify(count($fake->calls) === 1, 'Потерянное подтверждение не дублирует отправку');
}
clear_queue($db);
$id = queue_test($db, 'unreadable-success');
$fake = new FakeMaxTransport([new MaxApiException(200, 'INVALID_RESPONSE')]);
$stats = max_deliver($db, $fake);
verify($stats['uncertain'] === 1 && row($db, 'SELECT state FROM max_outbox WHERE id = ?', [$id])['state'] === 'uncertain', 'Нечитаемое подтверждение HTTP200 оставляет результат неизвестным');
max_deliver($db, $fake);
verify(count($fake->calls) === 1, 'Нечитаемое подтверждение не вызывает повторную отправку');
clear_queue($db);
$id = queue_test($db, 'logical-error-success');
$fake = new FakeMaxTransport([new MaxApiException(200, 'MESSAGE_REJECTED')]);
$stats = max_deliver($db, $fake);
verify($stats['failed'] === 1 && row($db, 'SELECT state FROM max_outbox WHERE id = ?', [$id])['state'] === 'failed', 'Явный отказ API в HTTP200 не считается неопределённой отправкой');

clear_queue($db);
$id = queue_test($db, 'retry-429');
$fake = new FakeMaxTransport([new MaxApiException(429, 'RATE_LIMIT')]);
$stats = max_deliver($db, $fake);
$retry = row($db, 'SELECT * FROM max_outbox WHERE id = ?', [$id]);
verify($stats['retried'] === 1 && $retry['state'] === 'pending' && strtotime($retry['available_at'] . ' UTC') > time(), '429 откладывает повтор');
max_deliver($db, $fake);
verify(count($fake->calls) === 1, 'До срока повтор не выполняется');
execute_sql($db, 'UPDATE max_outbox SET available_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE id = ?', [$id]);
$stats = max_deliver($db, $fake);
verify($stats['sent'] === 1 && (int)row($db, 'SELECT attempts FROM max_outbox WHERE id = ?', [$id])['attempts'] === 2, 'Повтор после429 может успешно завершиться');
clear_queue($db);
$id = queue_test($db, 'retry-exhausted');
for ($attempt = 0; $attempt < 5; $attempt++) {
    execute_sql($db, 'UPDATE max_outbox SET available_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE id = ?', [$id]);
    max_deliver($db, new FakeMaxTransport([new MaxApiException(429, 'RATE_LIMIT')]));
}
$exhausted = row($db, 'SELECT state, attempts FROM max_outbox WHERE id = ?', [$id]);
verify($exhausted['state'] === 'failed' && (int)$exhausted['attempts'] === 5, 'Не более пяти попыток при постоянном429');

clear_queue($db);
$id = queue_test($db, 'interrupted');
execute_sql($db, "UPDATE max_outbox SET state = 'sending', lease_until = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE id = ?", [$id]);
$fake = new FakeMaxTransport();
max_deliver($db, $fake);
verify(row($db, 'SELECT state FROM max_outbox WHERE id = ?', [$id])['state'] === 'uncertain' && !$fake->calls, 'Прерванную отправку не повторяют вслепую');

// Уведомление могло попасть в очередь до отзыва согласия, блокировки или перепривязки.
foreach (['inactive', 'disabled', 'unlinked', 'other-recipient'] as $case) {
    clear_queue($db);
    execute_sql($db, 'UPDATE users SET active = 1 WHERE id = ?', ['student']);
    execute_sql($db, 'DELETE FROM max_links WHERE user_id = ?', ['student']);
    test_link_max($db, 'student', '123456');
    $id = queue_test($db, 'cancel-' . $case, 'student');
    if ($case === 'inactive') execute_sql($db, 'UPDATE users SET active = 0 WHERE id = ?', ['student']);
    if ($case === 'disabled') execute_sql($db, 'UPDATE max_links SET enabled = 0 WHERE user_id = ?', ['student']);
    if ($case === 'unlinked') execute_sql($db, 'DELETE FROM max_links WHERE user_id = ?', ['student']);
    if ($case === 'other-recipient') execute_sql($db, 'UPDATE max_links SET max_user_id = ? WHERE user_id = ?', ['987654', 'student']);
    $fake = new FakeMaxTransport();
    $stats = max_deliver($db, $fake);
    verify($stats['cancelled'] === 1 && !$fake->calls && row($db, 'SELECT state FROM max_outbox WHERE id = ?', [$id])['state'] === 'cancelled', 'Отменённый адресат не получает сообщение: ' . $case);
}
execute_sql($db, 'UPDATE users SET active = 1 WHERE id = ?', ['student']);

// Проверяем реальные бизнес-hooks без сети: приглашения и закрытие заявки.
require_once dirname(__DIR__) . '/app/backend/service.php';
require_once dirname(__DIR__) . '/API/V1/student-tasks.php';
clear_queue($db);
execute_sql($db, 'DELETE FROM max_links');
test_link_max($db, 'student', '123456');
act_as($db, 'teacher');
$teacherService = new WorkspaceService($db, current_user($db));
$source = ['title' => 'Встреча команды', 'description' => 'Проверка уведомлений', 'type' => 'event', 'location' => 'Зал', 'startsAt' => '2027-01-10T10:00:00+11:00', 'endsAt' => '2027-01-10T12:00:00+11:00', 'audience' => 'selected', 'groupIds' => ['g1'], 'limit' => 1];
$created = $teacherService->command('notify-create-test', hash('sha256', 'notify-create-test'), 201, fn() => $teacherService->create($source))['data'];
$approval = $teacherService->detail($created['id'])['approvals'][0]['id'];
$teacherService->command('notify-approval-test', hash('sha256', 'notify-approval-test'), 200, fn() => $teacherService->decide($approval, ['decision' => 'approved']));
verify(count(notification_views($db, 'student')) >= 3, 'Согласование создаёт личное уведомление приглашённому');
$pending = row($db, "SELECT o.id FROM max_outbox o JOIN notifications n ON n.id = o.notification_id WHERE n.request_id = ? AND o.user_id = ? AND o.state = 'pending'", [$created['id'], 'student']);
verify($pending !== null, 'Приглашение атомарно попало вMAX очередь');
$countBefore = (int)row($db, 'SELECT COUNT(*) AS n FROM notifications')['n'];
$teacherService->command('notify-no-op-test', hash('sha256', 'notify-no-op-test'), 200, fn() => updateRequest($teacherService, $created['id'], ['title' => '  Встреча команды  ']));
verify((int)row($db, 'SELECT COUNT(*) AS n FROM notifications')['n'] === $countBefore, 'No-op PATCH после нормализации не создаёт уведомления');
$teacherService->command('notify-cancel-test', hash('sha256', 'notify-cancel-test'), 200, fn() => changeRequestLifecycle($teacherService, $created['id'], 'cancel'));
verify(row($db, 'SELECT state FROM max_outbox WHERE id = ?', [$pending['id']])['state'] === 'cancelled', 'Закрытие заявки отменяет устаревшее приглашение в очереди');
$latest = row($db, "SELECT n.title FROM max_outbox o JOIN notifications n ON n.id = o.notification_id WHERE n.request_id = ? AND o.user_id = ? AND o.state = 'pending'", [$created['id'], 'student']);
verify($latest && $latest['title'] === 'Заявка отменена', 'После закрытия отправится актуальное уведомление');
foreach (notification_views($db, 'teacher') as $notification) {
    $serialized = mb_strtolower(json_encode($notification, JSON_UNESCAPED_UNICODE));
    verify(!str_contains($serialized, 'password_hash') && !str_contains($serialized, 'code_hash') && !str_contains($serialized, 'пересечен') && !str_contains($serialized, 'automatic'), 'Уведомления автора не раскрывают секреты/основания отказа');
}
// Автоотказ меняет отчёт другой заявки и уведомляет её автора без раскрытия причины.
clear_queue($db);
test_link_max($db, 'admin', '900999');
$overlapSource = $source;
$overlapSource['startsAt'] = '2027-02-01T10:00:00+11:00';
$overlapSource['endsAt'] = '2027-02-01T12:00:00+11:00';
$overlapSource['title'] = 'Первое мероприятие';
act_as($db, 'teacher');
$eventA = $teacherService->command('private-event-a', hash('sha256', 'private-event-a'), 201, fn() => $teacherService->create($overlapSource))['data'];
act_as($db, 'admin');
$adminService = new WorkspaceService($db, current_user($db));
$overlapSource['title'] = 'Второе мероприятие';
$eventB = $adminService->command('private-event-b', hash('sha256', 'private-event-b'), 201, fn() => $adminService->create($overlapSource))['data'];
act_as($db, 'teacher');
foreach ([$eventA, $eventB] as $event) {
    $approvalId = row($db, 'SELECT id FROM group_approvals WHERE request_id = ?', [$event['id']])['id'];
    $key = 'private-approve-' . $event['id'];
    $teacherService->command($key, hash('sha256', $key), 200, fn() => $teacherService->decide($approvalId, ['decision' => 'approved']));
}
act_as($db, 'student');
$studentService = new WorkspaceService($db, current_user($db));
$inviteA = row($db, 'SELECT id FROM invitations WHERE request_id = ? AND user_id = ?', [$eventA['id'], 'student'])['id'];
$studentService->command('private-accept-a', hash('sha256', 'private-accept-a'), 200, fn() => $studentService->respond($inviteA, ['action' => 'accept']));
$automatic = row($db, "SELECT * FROM notifications WHERE user_id = ? AND request_id = ? AND title = 'Обновились ответы участников'", ['admin', $eventB['id']]);
verify($automatic !== null, 'Автор затронутой автоотказом заявки получает уведомление');
verify($automatic['text'] === 'Второе мероприятие: проверьте отчёт в личном кабинете.', 'Автоотказ содержит только обычное сообщение об обновлении отчёта');
$automaticQueue = row($db, 'SELECT text FROM max_outbox WHERE notification_id = ?', [$automatic['id']]);
verify($automaticQueue === null, 'Автору не создаётся MAX-отправка о каждом автоматическом ответе; результат доступен в кабинете');
$studentService->command('private-accept-a', hash('sha256', 'private-accept-a'), 200, fn() => $studentService->respond($inviteA, ['action' => 'accept']));
verify((int)row($db, "SELECT COUNT(*) AS n FROM notifications WHERE user_id = ? AND request_id = ? AND title = 'Обновились ответы участников'", ['admin', $eventB['id']])['n'] === 1, 'Повтор принятия не дублирует уведомление затронутому автору');
act_as($db, 'admin');
$reportB = $adminService->detail($eventB['id']);
$refused = array_values(array_filter($reportB['responses'], fn($response) => $response['userId'] === 'student'))[0];
verify($refused['response'] === 'declined' && !array_intersect(['reason', 'busy', 'automatic'], array_keys($refused)), 'Отчёт автора содержит обычный declined без внутренних оснований');
act_as($db, 'student2');
$secondStudent = new WorkspaceService($db, current_user($db));
$inviteB = row($db, 'SELECT id FROM invitations WHERE request_id = ? AND user_id = ?', [$eventB['id'], 'student2'])['id'];
$secondStudent->command('private-manual-decline', hash('sha256', 'private-manual-decline'), 200, fn() => $secondStudent->respond($inviteB, ['action' => 'decline']));
$manual = row($db, "SELECT * FROM notifications WHERE user_id = ? AND request_id = ? AND title = 'Обновились ответы участников' AND id <> ?", ['admin', $eventB['id'], $automatic['id']]);
verify($manual && $manual['text'] === $automatic['text'], 'Ручной и автоматический отказы дают одинаковый текст автору');
$manualQueue = row($db, 'SELECT text FROM max_outbox WHERE notification_id = ?', [$manual['id']]);
verify($manualQueue === null && $automaticQueue === null, 'Ни ручной, ни автоматический ответ не создаёт автору отдельную MAX-рассылку');

// Отмена уведомляет всех приглашённых, сохраняя ответы и согласие на MAX.
clear_queue($db);
execute_sql($db, 'INSERT INTO users (id, name, email, password_hash) VALUES (?, ?, ?, ?)', ['cancel-withdrawn', 'Участник после отмены участия', 'cancel-withdrawn@example.test', 'unused-test-hash']);
execute_sql($db, 'INSERT INTO user_roles (user_id, role) VALUES (?, ?)', ['cancel-withdrawn', 'student']);
foreach (['outsider', 'cancel-withdrawn'] as $userId) execute_sql($db, 'INSERT INTO group_memberships (user_id, group_id) VALUES (?, ?)', [$userId, 'g1']);
foreach ([['student2', '123457'], ['outsider', '123458'], ['cancel-withdrawn', '123459']] as [$userId, $maxId]) {
    test_link_max($db, $userId, $maxId);
}
act_as($db, 'teacher');
$cancelSource = array_replace($source, ['title' => 'Событие для проверки отмены', 'startsAt' => '2027-04-01T10:00:00+11:00', 'endsAt' => '2027-04-01T12:00:00+11:00', 'limit' => null]);
$cancelEvent = $teacherService->command('cancel-matrix-create', hash('sha256', 'cancel-matrix-create'), 201, fn() => $teacherService->create($cancelSource))['data'];
$cancelApproval = row($db, 'SELECT id FROM group_approvals WHERE request_id = ?', [$cancelEvent['id']])['id'];
$teacherService->command('cancel-matrix-approve', hash('sha256', 'cancel-matrix-approve'), 200, fn() => $teacherService->decide($cancelApproval, ['decision' => 'approved']));
$cancelInvites = array_column(rows($db, 'SELECT id, user_id FROM invitations WHERE request_id = ?', [$cancelEvent['id']]), 'id', 'user_id');
verify(set_equals(array_keys($cancelInvites), ['student', 'student2', 'outsider', 'cancel-withdrawn']), 'Матрица отмены содержит всех четырёх участников');
foreach ([['student', 'accept'], ['outsider', 'decline'], ['cancel-withdrawn', 'accept'], ['cancel-withdrawn', 'withdraw']] as [$userId, $action]) {
    act_as($db, $userId);
    $participant = new WorkspaceService($db, current_user($db));
    $key = 'cancel-matrix-response-' . $userId . '-' . $action;
    $participant->command($key, hash('sha256', $key), 200, fn() => $participant->respond($cancelInvites[$userId], ['action' => $action]));
}
$declinedQueue = row($db, 'SELECT o.id FROM max_outbox o JOIN notifications n ON n.id = o.notification_id WHERE n.request_id = ? AND o.user_id = ? AND o.state = ?', [$cancelEvent['id'], 'outsider', 'pending']);
$withdrawnQueue = row($db, 'SELECT o.id FROM max_outbox o JOIN notifications n ON n.id = o.notification_id WHERE n.request_id = ? AND o.user_id = ? AND o.state = ?', [$cancelEvent['id'], 'cancel-withdrawn', 'pending']);
verify($declinedQueue !== null && $withdrawnQueue !== null, 'До отписки приглашения уже готовы к доставке');
max_process_update($db, inbound('123458', '/off', 'cancel-matrix-off'));
max_process_update($db, inbound('123459', '/unlink', 'cancel-matrix-unlink'));
verify(row($db, 'SELECT state FROM max_outbox WHERE id = ?', [$declinedQueue['id']])['state'] === 'cancelled', '/off отменяет готовое приглашение перед отменой события');
verify(row($db, 'SELECT state FROM max_outbox WHERE id = ?', [$withdrawnQueue['id']])['state'] === 'cancelled', '/unlink отменяет готовое приглашение перед отменой события');
verify(!max_status($db, 'outsider')['notificationsEnabled'] && !max_status($db, 'cancel-withdrawn')['linked'], 'Отключённый и отвязанный участники сохраняют выбранное состояние');

// Согласовывал преподаватель, но во время отмены за группу отвечает уже другой куратор.
max_atomic($db, function () use ($db) {
    execute_sql($db, 'INSERT INTO user_roles (user_id, role) VALUES (?, ?)', ['admin', 'curator']);
    execute_sql($db, 'UPDATE study_groups SET curator_id = ? WHERE id = ?', ['admin', 'g1']);
});
$invitationsBeforeCancel = rows($db, 'SELECT * FROM invitations WHERE request_id = ? ORDER BY id', [$cancelEvent['id']]);
$oldPending = array_column(rows($db, 'SELECT o.id FROM max_outbox o JOIN notifications n ON n.id = o.notification_id WHERE n.request_id = ? AND o.state = ?', [$cancelEvent['id'], 'pending']), 'id');
verify(count($oldPending) >= 2, 'Перед отменой в очереди остаются устаревающие сообщения подписанным участникам');
act_as($db, 'teacher');
$cancelKey = 'cancel-matrix-close';
$cancelResult = $teacherService->command($cancelKey, hash('sha256', $cancelKey), 200, fn() => changeRequestLifecycle($teacherService, $cancelEvent['id'], 'cancel'));
verify($cancelResult['data']['lifecycle'] === 'cancelled' && $cancelResult['data']['allowedActions'] === [], 'Отмена закрывает действия заявки');
foreach ($oldPending as $oldId) verify(row($db, 'SELECT state FROM max_outbox WHERE id = ?', [$oldId])['state'] === 'cancelled', 'Устаревшее сообщение отменённого события не осталось готовым к отправке');
$cancelNotifications = rows($db, 'SELECT * FROM notifications WHERE request_id = ? AND event_key = ? ORDER BY user_id', [$cancelEvent['id'], 'lifecycle:' . $cancelEvent['id'] . ':cancel']);
verify(set_equals(array_column($cancelNotifications, 'user_id'), ['student', 'student2', 'outsider', 'cancel-withdrawn', 'admin']), 'Об отмене уведомлены accepted, pending, declined, withdrawn и текущий ответственный');
verify(count($cancelNotifications) === 5, 'Каждый адресат получает ровно одно уведомление отмены');
foreach ($cancelNotifications as $notification) {
    verify($notification['title'] === 'Заявка отменена' && $notification['text'] === $cancelSource['title'], 'Уведомление отмены содержит только общий статус и название события');
    $public = array_values(array_filter(notification_views($db, $notification['user_id']), fn($item) => $item['id'] === $notification['id']));
    verify(count($public) === 1, 'История отмены доступна в кабинете каждого адресата, включая отписавшихся');
}
$cancelQueue = rows($db, 'SELECT o.* FROM max_outbox o JOIN notifications n ON n.id = o.notification_id WHERE n.request_id = ? AND n.event_key = ? ORDER BY o.user_id', [$cancelEvent['id'], 'lifecycle:' . $cancelEvent['id'] . ':cancel']);
verify(set_equals(array_column($cancelQueue, 'user_id'), ['student', 'student2', 'admin']), 'MAX отмена поставлена только подписанным адресатам, без disabled/unlinked');
foreach ($cancelQueue as $queuedCancel) verify($queuedCancel['text'] === "Заявка отменена\n" . $cancelSource['title'] && $queuedCancel['state'] === 'pending', 'Внешнее сообщение об отмене безопасно и готово к доставке');
verify(rows($db, 'SELECT * FROM invitations WHERE request_id = ? ORDER BY id', [$cancelEvent['id']]) === $invitationsBeforeCancel, 'Отмена сохраняет все ответы и записи приглашений');
$notificationCount = (int)row($db, 'SELECT COUNT(*) AS n FROM notifications')['n'];
$queueCount = outbox_count($db);
$cancelRepeat = $teacherService->command($cancelKey, hash('sha256', $cancelKey), 200, fn() => changeRequestLifecycle($teacherService, $cancelEvent['id'], 'cancel'));
verify($cancelRepeat === $cancelResult && (int)row($db, 'SELECT COUNT(*) AS n FROM notifications')['n'] === $notificationCount && outbox_count($db) === $queueCount, 'Повтор отмены с тем же ключом не размножает уведомления или очередь');
expect_problem(fn() => $teacherService->command('cancel-matrix-close-again', hash('sha256', 'cancel-matrix-close-again'), 200, fn() => changeRequestLifecycle($teacherService, $cancelEvent['id'], 'cancel')), 409, 'STATE_CHANGED');
foreach ($cancelInvites as $userId => $inviteId) {
    act_as($db, $userId);
    $participant = new WorkspaceService($db, current_user($db));
    $view = $participant->invitationView(row($db, 'SELECT * FROM invitations WHERE id = ?', [$inviteId]));
    verify($view['state'] === 'cancelled' && $view['allowedActions'] === [], 'Участник видит отмену и отсутствие доступных действий');
    foreach (['accept', 'withdraw'] as $action) {
        $key = 'cancel-matrix-closed-' . $userId . '-' . $action;
        expect_problem(fn() => $participant->command($key, hash('sha256', $key), 200, fn() => $participant->respond($inviteId, ['action' => $action])), 409, 'STATE_CHANGED');
    }
}
verify(rows($db, 'SELECT * FROM invitations WHERE request_id = ? ORDER BY id', [$cancelEvent['id']]) === $invitationsBeforeCancel && outbox_count($db) === $queueCount, 'Запрещённые ответы после отмены сохраняют историю и очередь');
$fake = new FakeMaxTransport();
max_deliver($db, $fake);
$cancelCalls = array_values(array_filter($fake->calls, fn($call) => $call['body']['text'] === "Заявка отменена\n" . $cancelSource['title']));
verify(set_equals(array_map(fn($call) => $call['query']['user_id'], $cancelCalls), ['123456', '123457', '900999']), 'Fakeдоставка отправила именно отмену только подписанным, без устаревших приглашений');
foreach ($fake->calls as $call) verify(!str_starts_with($call['body']['text'], 'Новое приглашение'), 'После отмены доставщик не отправляет устаревшее приглашение');
max_atomic($db, function () use ($db) {
    max_unlink($db, 'outsider');
    max_unlink($db, 'student2');
    execute_sql($db, 'DELETE FROM group_memberships WHERE user_id = ?', ['outsider']);
    execute_sql($db, 'UPDATE study_groups SET curator_id = ? WHERE id = ?', ['teacher', 'g1']);
    execute_sql($db, 'DELETE FROM user_roles WHERE user_id = ? AND role = ?', ['admin', 'curator']);
});

// Физическая очистка касается только истёкших временных кодов/подтверждений.
execute_sql($db, 'INSERT INTO max_link_codes (user_id, code_hash, expires_at) VALUES (?, ?, UTC_TIMESTAMP())', ['teacher', hash('sha256', '111111111111')]);
$validPurgeCode = '987654321012';
execute_sql($db, 'INSERT INTO max_link_codes (user_id, code_hash, expires_at) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE))', ['outsider', hash('sha256', $validPurgeCode)]);
execute_sql($db, 'INSERT INTO max_bot_confirmations (max_user_id, user_id, expires_at) VALUES (?, ?, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND))', ['9501', 'teacher']);
execute_sql($db, 'INSERT INTO max_bot_confirmations (max_user_id, user_id, expires_at) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 MINUTE))', ['9502', 'outsider']);
$preserved = [];
foreach (['max_links', 'notifications', 'max_outbox', 'max_processed_updates', 'max_rate_limits'] as $table) {
    $preserved[$table] = rows($db, 'SELECT * FROM ' . $table . ' ORDER BY 1');
}
max_purge_expired($db);
verify(row($db, 'SELECT user_id FROM max_link_codes WHERE user_id = ?', ['teacher']) === null, 'Просроченный код физически удалён, включая границу expires_at');
verify(row($db, 'SELECT max_user_id FROM max_bot_confirmations WHERE max_user_id = ?', ['9501']) === null, 'Просроченное подтверждение физически удалено');
verify(row($db, 'SELECT user_id FROM max_link_codes WHERE user_id = ?', ['outsider']) !== null && row($db, 'SELECT max_user_id FROM max_bot_confirmations WHERE max_user_id = ?', ['9502']) !== null, 'Действующие код и подтверждение не удаляются');
foreach ($preserved as $table => $records) {
    verify(rows($db, 'SELECT * FROM ' . $table . ' ORDER BY 1') === $records, 'Очистка не меняет привязки, историю, очередь или защиту от повторов: ' . $table);
}
$remainingCodes = rows($db, 'SELECT * FROM max_link_codes ORDER BY user_id');
$remainingConfirmations = rows($db, 'SELECT * FROM max_bot_confirmations ORDER BY max_user_id');
max_purge_expired($db);
verify(rows($db, 'SELECT * FROM max_link_codes ORDER BY user_id') === $remainingCodes && rows($db, 'SELECT * FROM max_bot_confirmations ORDER BY max_user_id') === $remainingConfirmations, 'Повторная очистка идемпотентна');
max_process_update($db, inbound('9502', $validPurgeCode, 'valid-code-after-purge'));
verify(max_status($db, 'outsider')['linked'] && row($db, 'SELECT max_user_id FROM max_links WHERE user_id = ?', ['outsider'])['max_user_id'] === '9502', 'Действующий код остаётся пригодным для привязки после очистки');

echo "PASS: $checks MAX checks (fake transport, no network)\n";
