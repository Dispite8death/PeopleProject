<?php
declare(strict_types=1);
require_once __DIR__ . '/support.php';
require_once __DIR__ . '/mail-transport.php';
require_once __DIR__ . '/max-client.php';

/** Канал внешней доставки; история в кабинете сохраняется при любом выборе. */
function notification_channel(PDO $db, string $userId): string
{
    $saved = row($db, 'SELECT channel FROM notification_preferences WHERE user_id = ?', [$userId]);
    if (!$saved) return 'email';
    // При повреждённой записи безопаснее остановить внешнюю доставку.
    return in_array($saved['channel'], ['email', 'max', 'none'], true) ? $saved['channel'] : 'none';
}

function notification_status(PDO $db, string $userId): array
{
    $user = row($db, 'SELECT email FROM users WHERE id = ?', [$userId]);
    $link = row($db, 'SELECT user_id FROM max_links WHERE user_id = ?', [$userId]);
    return [
        'channel' => notification_channel($db, $userId),
        'email' => $user['email'] ?? '',
        'emailAvailable' => mail_configured(),
        'maxLinked' => $link !== null,
        'maxAvailable' => (bool)max_configured(),
    ];
}

/** Вызывать внутри command()/max_atomic(): один выбор и отмена старой очереди. */
function notification_set_channel(PDO $db, string $userId, string $channel): array
{
    if (!in_array($channel, ['email', 'max', 'none'], true)) {
        problem(422, 'VALIDATION_ERROR', 'Выберите способ получения уведомлений.', ['channel' => 'Допустимы email, max или none.']);
    }
    if ($channel === 'max') {
        if (!max_configured()) problem(503, 'MAX_UNAVAILABLE', 'Подключение MAX пока не настроено.');
        if (!row($db, 'SELECT l.user_id FROM max_links l JOIN users u ON u.id = l.user_id WHERE l.user_id = ? AND u.active = 1', [$userId])) {
            problem(409, 'MAX_NOT_LINKED', 'Сначала привяжите профиль к MAX.');
        }
    }
    execute_sql($db, 'INSERT INTO notification_preferences (user_id, channel, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE channel = VALUES(channel), updated_at = UTC_TIMESTAMP()', [$userId, $channel]);
    execute_sql($db, 'UPDATE max_links SET enabled = ? WHERE user_id = ?', [(int)($channel === 'max'), $userId]);
    if ($channel !== 'email') {
        execute_sql($db, "UPDATE email_outbox SET state = 'cancelled' WHERE user_id = ? AND state = 'pending'", [$userId]);
    }
    if ($channel !== 'max') {
        // Ответы бота (без notification_id) не относятся к внешней подписке.
        execute_sql($db, "UPDATE max_outbox SET state = 'cancelled' WHERE user_id = ? AND notification_id IS NOT NULL AND state = 'pending'", [$userId]);
    }
    return notification_status($db, $userId);
}
