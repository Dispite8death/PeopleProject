<?php
declare(strict_types=1);

/** Привязки MAX, команды пользователя и ответы бота. Внутренний модуль «links»; загружается фасадом ../max-link.php. */

/**
 * Принимает только десятичный MAX-идентификатор и возвращает каноническую строку без числового округления.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param mixed $value Значение до проверки; не приводится молча к требуемому типу.
 * @return ?string Строка результата либо null, если применимого значения нет.
 */
function max_numeric_id(mixed $value): ?string
{
    if (!is_string($value) && !is_int($value)) return null;
    $value = (string)$value;
    return preg_match('/^[1-9][0-9]{0,19}$/D', $value) ? $value : null;
}

/**
 * Однократно связывает MAX с профилем по хешу кода, исключая привязку двух профилей к одному MAX.
 *
 * Читает: max_bot_confirmations, max_link_codes, max_links, max_rate_limits, users. Изменяет: max_bot_confirmations, max_link_codes, max_links, max_rate_limits.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $sender Десятичный внешний MAX user_id, проверенный max_numeric_id().
 * @param string $code Одноразовый 12-значный код привязки; сравнивается по хешу и сроку.
 * @return string Проверенная строка результата, описанного в назначении функции.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_link_from_code(PDO $db, string $sender, string $code): string
{
    if (!max_profile_linking_enabled()) return 'Привязка профилей к MAX выключена администратором.';
    $bucket = hash('sha256', 'link:' . $sender);
    execute_sql($db, 'INSERT IGNORE INTO max_rate_limits (bucket, attempts, window_started) VALUES (?, 0, ?)', [$bucket, time()]);
    $rate = row($db, 'SELECT * FROM max_rate_limits WHERE bucket = ?', [$bucket]);
    if (time() - (int)$rate['window_started'] >= 900) {
        execute_sql($db, 'UPDATE max_rate_limits SET attempts = 0, window_started = ? WHERE bucket = ?', [time(), $bucket]);
        $rate['attempts'] = 0;
    }
    if ((int)$rate['attempts'] >= 20) return 'Слишком много попыток. Повторите через 15 минут.';
    execute_sql($db, 'UPDATE max_rate_limits SET attempts = attempts + 1 WHERE bucket = ?', [$bucket]);
    $candidate = row($db, 'SELECT c.user_id FROM max_link_codes c JOIN users u ON u.id = c.user_id WHERE c.code_hash = ? AND c.expires_at > UTC_TIMESTAMP() AND u.active = 1 AND u.directory_enabled = 1', [hash('sha256', $code)]);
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
