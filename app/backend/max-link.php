<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/max-client.php';
require_once __DIR__ . '/notification-preferences.php';

function max_atomic(PDO $db, callable $operation): mixed
{
    if ($db->inTransaction()) return $operation();
    $db->beginTransaction();
    try {
        row($db, 'SELECT id FROM command_mutex WHERE id = 1 FOR UPDATE');
        $result = $operation();
        $db->commit();
        return $result;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

/** Удаляем только истёкшие временные секреты и подтверждения, не историю бота. */
function max_purge_expired(PDO $db): void
{
    max_atomic($db, function () use ($db) {
        execute_sql($db, 'DELETE FROM max_link_codes WHERE expires_at <= UTC_TIMESTAMP()');
        execute_sql($db, 'DELETE FROM max_bot_confirmations WHERE expires_at <= UTC_TIMESTAMP()');
    });
}

function max_status(PDO $db, string $userId): array
{
    $link = row($db, 'SELECT enabled, linked_at FROM max_links WHERE user_id = ?', [$userId]);
    $settings = max_settings();
    return [
        'available' => (bool)max_configured(), 'linked' => $link !== null,
        'notificationsEnabled' => $link && (bool)$link['enabled'] && notification_channel($db, $userId) === 'max',
        'linkedAt' => $link ? str_replace(' ', 'T', $link['linked_at']) . 'Z' : null,
        'botUrl' => preg_match('/^[A-Za-z0-9_]+$/D', $settings['botUsername']) ? 'https://max.ru/' . $settings['botUsername'] : null,
    ];
}

/** Код показываем только вошедшему пользователю, не отправляем его из бота. */
function max_issue_code(PDO $db, array $input): array
{
    if (!max_configured()) problem(503, 'MAX_UNAVAILABLE', 'Подключение MAX пока не настроено.');
    if (($input['consent'] ?? null) !== true) problem(422, 'VALIDATION_ERROR', 'Подтвердите согласие на привязку и личные уведомления.', ['consent' => 'Необходимо согласие.']);
    return max_atomic($db, function () use ($db) {
        $viewer = current_user($db); // Повторная проверка под блокировкой.
        max_purge_expired($db); // Уже внутри общей транзакции, без вложенного commit.
        $current = row($db, 'SELECT created_at FROM max_link_codes WHERE user_id = ?', [$viewer['id']]);
        if ($current && strtotime($current['created_at'] . ' UTC') > time() - 30) problem(429, 'TOO_MANY_ATTEMPTS', 'Новый код можно получить через 30 секунд.');
        do {
            $code = (string)random_int(100000000000, 999999999999);
            $hash = hash('sha256', $code);
        } while (row($db, 'SELECT user_id FROM max_link_codes WHERE code_hash = ?', [$hash]));
        execute_sql($db, 'DELETE FROM max_link_codes WHERE user_id = ?', [$viewer['id']]);
        execute_sql($db, 'INSERT INTO max_link_codes (user_id, code_hash, expires_at) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE))', [$viewer['id'], $hash]);
        return ['code' => $code, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 600), 'botUrl' => max_status($db, $viewer['id'])['botUrl']];
    });
}

/** Вызывается из command(): CSRF, авторизация и транзакция уже обеспечены. */
function max_update_preferences(PDO $db, string $userId, array $input): array
{
    if (!is_bool($input['enabled'] ?? null)) problem(422, 'VALIDATION_ERROR', 'Укажите enabled как true или false.');
    if (!row($db, 'SELECT user_id FROM max_links WHERE user_id = ?', [$userId])) problem(409, 'MAX_NOT_LINKED', 'Сначала привяжите профиль к MAX.');
    execute_sql($db, 'DELETE FROM max_bot_confirmations WHERE user_id = ?', [$userId]);
    $current = notification_channel($db, $userId);
    // Отключение MAX не снимает отдельно выбранную подписку по почте.
    notification_set_channel($db, $userId, $input['enabled'] ? 'max' : ($current === 'max' ? 'none' : $current));
    return max_status($db, $userId);
}

function max_unlink(PDO $db, string $userId): array
{
    execute_sql($db, 'DELETE FROM max_bot_confirmations WHERE user_id = ?', [$userId]);
    execute_sql($db, 'DELETE FROM max_link_codes WHERE user_id = ?', [$userId]);
    $channel = notification_channel($db, $userId);
    execute_sql($db, 'DELETE FROM max_links WHERE user_id = ?', [$userId]);
    // Удаление привязки не должно незаметно включать email.
    notification_set_channel($db, $userId, $channel === 'max' ? 'none' : $channel);
    return max_status($db, $userId);
}

function max_numeric_id(mixed $value): ?string
{
    if (!is_string($value) && !is_int($value)) return null;
    $value = (string)$value;
    return preg_match('/^[1-9][0-9]{0,19}$/D', $value) ? $value : null;
}

/** Message-кнопка отправляет только видимый текст, без идентификаторов и секретов. */
function max_reply_keyboard(PDO $db, string $recipient, bool $confirmUnlink = false): array
{
    if ($confirmUnlink) {
        $labels = ['Да, удалить привязку', 'Отмена'];
    } else {
        $link = row($db, 'SELECT l.enabled FROM max_links l JOIN users u ON u.id = l.user_id WHERE l.max_user_id = ? AND u.active = 1', [$recipient]);
        $labels = ['Состояние'];
        if ($link) {
            $labels[] = (bool)$link['enabled'] ? 'Отключить уведомления' : 'Включить уведомления';
            $labels[] = 'Удалить привязку';
        }
    }
    return [[
        'type' => 'inline_keyboard',
        'payload' => ['buttons' => array_map(fn(string $label) => [['type' => 'message', 'text' => $label]], $labels)],
    ]];
}

function max_queue_reply(PDO $db, string $recipient, string $text, string $eventKey, bool $confirmUnlink = false, int $delaySeconds = 0, bool $guaranteed = false): void
{
    // Обработка /off и /unlink выполняется раньше: лимит подавляет только ответ,
    // но никогда не мешает отзыву согласия. Отдельный bucket не сбрасывает лимит кодов.
    $bucket = hash('sha256', 'reply:' . $recipient);
    execute_sql($db, 'INSERT IGNORE INTO max_rate_limits (bucket, attempts, window_started) VALUES (?, 0, ?)', [$bucket, time()]);
    $rate = row($db, 'SELECT attempts, window_started FROM max_rate_limits WHERE bucket = ?', [$bucket]);
    if (time() - (int)$rate['window_started'] >= 60) {
        execute_sql($db, 'UPDATE max_rate_limits SET attempts = 0, window_started = ? WHERE bucket = ?', [time(), $bucket]);
        $rate['attempts'] = 0;
    }
    if ((int)$rate['attempts'] >= 10 && !$guaranteed) return;
    execute_sql($db, 'UPDATE max_rate_limits SET attempts = attempts + 1 WHERE bucket = ?', [$bucket]);
    $attachments = json_encode(max_reply_keyboard($db, $recipient, $confirmUnlink), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    execute_sql($db, 'INSERT INTO max_outbox (id, event_key, max_user_id, text, attachments_json, available_at) VALUES (?, ?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND))', [new_id(), 'reply:' . $eventKey, $recipient, $text, $attachments, max(0, min(60, $delaySeconds))]);
}

function max_link_from_code(PDO $db, string $sender, string $code): string
{
    $bucket = hash('sha256', 'link:' . $sender);
    execute_sql($db, 'INSERT IGNORE INTO max_rate_limits (bucket, attempts, window_started) VALUES (?, 0, ?)', [$bucket, time()]);
    $rate = row($db, 'SELECT * FROM max_rate_limits WHERE bucket = ?', [$bucket]);
    if (time() - (int)$rate['window_started'] >= 900) {
        execute_sql($db, 'UPDATE max_rate_limits SET attempts = 0, window_started = ? WHERE bucket = ?', [time(), $bucket]);
        $rate['attempts'] = 0;
    }
    if ((int)$rate['attempts'] >= 20) return 'Слишком много попыток. Повторите через 15 минут.';
    execute_sql($db, 'UPDATE max_rate_limits SET attempts = attempts + 1 WHERE bucket = ?', [$bucket]);
    $candidate = row($db, 'SELECT c.user_id FROM max_link_codes c JOIN users u ON u.id = c.user_id WHERE c.code_hash = ? AND c.expires_at > UTC_TIMESTAMP() AND u.active = 1', [hash('sha256', $code)]);
    if (!$candidate) return 'Код неверен или истёк. Получите новый код в личном кабинете сайта.';
    $byMax = row($db, 'SELECT user_id FROM max_links WHERE max_user_id = ?', [$sender]);
    $byUser = row($db, 'SELECT max_user_id FROM max_links WHERE user_id = ?', [$candidate['user_id']]);
    if (($byMax && $byMax['user_id'] !== $candidate['user_id']) || ($byUser && $byUser['max_user_id'] !== $sender)) {
        return 'Уже есть другая привязка. Сначала отключите её в личном кабинете сайта.';
    }
    execute_sql($db, 'INSERT INTO max_links (user_id, max_user_id, enabled) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE enabled = 1', [$candidate['user_id'], $sender]);
    notification_set_channel($db, $candidate['user_id'], 'max');
    execute_sql($db, 'DELETE FROM max_link_codes WHERE user_id = ?', [$candidate['user_id']]);
    execute_sql($db, 'DELETE FROM max_bot_confirmations WHERE user_id = ? OR max_user_id = ?', [$candidate['user_id'], $sender]);
    return 'Профиль привязан. Личные уведомления включены в MAX вместо электронной почты. Управлять ими можно кнопками под сообщением. На приглашения и согласования можно отвечать кнопками в уведомлениях.';
}

/** Входящие события берём только из проверенного webhook или официального API. */
function max_process_update(PDO $db, array $update, ?MaxTransport $client = null): bool
{
    $type = $update['update_type'] ?? '';
    if ($type === 'message_callback') {
        require_once __DIR__ . '/max-actions.php';
        return max_process_callback($db, $update, $client);
    }
    if (!in_array($type, ['bot_started', 'bot_stopped', 'message_created'], true)) return false;
    $message = $update['message'] ?? [];
    if (!is_array($message)) return false;
    if ($type === 'message_created') {
        if (($message['recipient']['chat_type'] ?? null) !== 'dialog' || ($message['sender']['is_bot'] ?? false)) return false;
        $sender = max_numeric_id($message['sender']['user_id'] ?? null);
        $text = $message['body']['text'] ?? '';
        if (!is_string($text)) return false;
    } else {
        $sender = max_numeric_id($update['user']['user_id'] ?? $update['user_id'] ?? null);
        $text = $type === 'bot_started' ? '/start' : '/off';
        $payload = $update['payload'] ?? '';
        if ($type === 'bot_started' && is_string($payload) && preg_match('/^[0-9]{12}$/D', $payload)) $text = $payload;
    }
    if (!$sender) return false;
    $mid = $message['body']['mid'] ?? null;
    if ($type === 'message_created' && (!is_string($mid) || $mid === '')) return false;
    $eventKey = hash('sha256', $type . ':' . ($mid ?? json_encode($update, JSON_THROW_ON_ERROR)));
    return max_atomic($db, function () use ($db, $eventKey, $sender, $text, $type) {
        if (row($db, 'SELECT event_key FROM max_processed_updates WHERE event_key = ?', [$eventKey])) return false;
        execute_sql($db, 'INSERT INTO max_processed_updates (event_key) VALUES (?)', [$eventKey]);
        $text = trim($text);
        $command = mb_strtolower($text);
        $link = row($db, 'SELECT l.* FROM max_links l JOIN users u ON u.id = l.user_id WHERE l.max_user_id = ? AND u.active = 1', [$sender]);
        $confirmation = row($db, 'SELECT user_id, expires_at FROM max_bot_confirmations WHERE max_user_id = ?', [$sender]);
        // Подтверждение одноразовое. Любое другое действие его отменяет.
        execute_sql($db, 'DELETE FROM max_bot_confirmations WHERE max_user_id = ?', [$sender]);
        $confirmUnlink = false;
        if (preg_match('/^[0-9]{12}$/D', $text)) {
            $reply = max_link_from_code($db, $sender, $text);
        } elseif (in_array($command, ['/off', '/stop', 'отключить', 'отключить уведомления'], true)) {
            if ($link) {
                max_update_preferences($db, $link['user_id'], ['enabled' => false]);
            }
            $reply = $link
                ? (notification_channel($db, $link['user_id']) === 'email'
                    ? 'Уведомления в MAX отключены. В профиле сайта выбран email; его можно отключить там же.'
                    : 'Уведомления отключены. История остаётся на сайте. Включить MAX снова можно кнопкой под сообщением.')
                : 'Профиль не привязан, уведомления в MAX не отправляются.';
        } elseif ($command === '/unlink') {
            if ($link) max_unlink($db, $link['user_id']);
            $reply = $link && notification_channel($db, $link['user_id']) === 'email'
                ? 'Привязка удалена. Выбранные уведомления по почте сохраняются; управлять ими можно в профиле сайта.'
                : 'Привязка удалена. Уведомления остаются на сайте. Почту или новую привязку MAX можно включить в профиле.';
        } elseif ($command === 'удалить привязку') {
            if ($link) {
                execute_sql($db, 'INSERT INTO max_bot_confirmations (max_user_id, user_id, expires_at) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 MINUTE))', [$sender, $link['user_id']]);
                $confirmUnlink = true;
                $reply = 'Удалить привязку профиля к MAX? Доставка в мессенджер остановится. ' . (notification_channel($db, $link['user_id']) === 'email' ? 'Выбранная доставка по почте сохранится. ' : 'Почта автоматически не включится. ') . 'Подтвердите удаление в течение двух минут или нажмите «Отмена».';
            } else {
                $reply = 'Профиль не привязан. Для подключения получите код в личном кабинете сайта.';
            }
        } elseif ($command === 'да, удалить привязку') {
            if ($link && $confirmation && $confirmation['user_id'] === $link['user_id'] && strtotime($confirmation['expires_at'] . ' UTC') > time()) {
                max_unlink($db, $link['user_id']);
                $reply = notification_channel($db, $link['user_id']) === 'email'
                    ? 'Привязка удалена. Выбранные уведомления по почте сохраняются; управлять ими можно в профиле сайта.'
                    : 'Привязка удалена. Уведомления остаются на сайте. Почту или новую привязку MAX можно включить в профиле.';
            } else {
                $reply = 'Подтверждение уже недействительно. Если хотите удалить привязку, нажмите «Удалить привязку» ещё раз.';
            }
        } elseif ($command === 'отмена') {
            $reply = 'Удаление привязки отменено.';
        } elseif (in_array($command, ['/on', 'включить уведомления'], true)) {
            if ($link) max_update_preferences($db, $link['user_id'], ['enabled' => true]);
            $reply = $link ? 'Личные уведомления включены в MAX вместо электронной почты. Отключить их можно кнопкой под сообщением.' : 'Сначала получите код привязки в личном кабинете сайта и отправьте его сюда.';
        } elseif (in_array($command, ['/status', 'состояние'], true)) {
            $reply = !$link ? 'Профиль не привязан.' : (notification_channel($db, $link['user_id']) === 'max' && (bool)$link['enabled'] ? 'Профиль привязан, уведомления включены в MAX.' : (notification_channel($db, $link['user_id']) === 'email' ? 'Профиль привязан; уведомления направляются по email, выбранному на сайте.' : 'Профиль привязан, внешние уведомления отключены. История доступна на сайте.'));
        } else {
            $reply = 'Делодруг помогает следить за приглашениями и мероприятиями. Для привязки войдите на сайт, откройте профиль и получите код. Отправьте сюда только этот код. На приглашения и согласования можно отвечать кнопками в уведомлениях. Пароль от сайта не присылайте.';
        }
        // После системного bot_stopped сообщение не отправляем: пользователь остановил диалог.
        if ($type !== 'bot_stopped') max_queue_reply($db, $sender, $reply, $eventKey, $confirmUnlink);
        return true;
    });
}
