<?php
declare(strict_types=1);

/**
 * Возвращает SMTP-настройки с безопасными значениями по умолчанию.
 * @return array<string,mixed> dailyLimit: отсутствует=300, null=без квоты, int1…300=квота;
 * выключенная почта не создаёт соединений. null сохраняется без подстановки default.
 */
function mail_settings(): array
{
    $input = app_config()['mail'] ?? [];
    return array_replace([
        'enabled' => false, 'host' => '', 'port' => 465, 'encryption' => 'smtps',
        'username' => '', 'password' => '', 'fromAddress' => '',
        'fromName' => 'ПОКЕМОН', 'appUrl' => '', 'caFile' => '', 'dailyLimit' => 300,
    ], is_array($input) ? $input : []);
}

/**
 * Проверяет локальную конфигурацию, не подключаясь к почтовому сервису.
 * @param array<string,mixed> $settings Настройки mail из приватного конфига;
 * dailyLimit отсутствует=300, явно null=без квоты, иначе только целое1…300.
 * @return bool true только для корректного включённого SMTPS/STARTTLS.
 */
function mail_settings_valid(array $settings): bool
{
    if (($settings['enabled'] ?? false) !== true) return false;
    $limit = array_key_exists('dailyLimit', $settings) ? $settings['dailyLimit'] : 300;
    if ($limit !== null && (!is_int($limit) || $limit < 1 || $limit > 300)) return false;
    foreach (['host', 'encryption', 'username', 'password', 'fromAddress', 'fromName', 'appUrl'] as $key) {
        $value = $settings[$key] ?? null;
        if (!is_string($value) || $value === '' || str_contains($value, "\0")) return false;
    }
    if (!is_int($settings['port'] ?? null) || $settings['port'] < 1 || $settings['port'] > 65535) return false;
    if (!in_array($settings['encryption'], ['starttls', 'smtps'], true)) return false;
    if (preg_match('/[\r\n]/', $settings['username'] . $settings['fromName'])) return false;
    if (strlen($settings['username']) > 1024 || strlen($settings['password']) > 1024) return false;
    if (!function_exists('mb_check_encoding') || !mb_check_encoding($settings['fromName'], 'UTF-8') || strlen($settings['fromName']) > 1024) return false;
    if (!mail_valid_address($settings['fromAddress']) || mail_public_app_url($settings['appUrl']) === null) return false;
    if (array_key_exists('caFile', $settings) && (!is_string($settings['caFile']) || ($settings['caFile'] !== '' && mail_ca_file($settings['caFile']) === null))) return false;
    return mail_valid_host($settings['host']);
}

/**
 * Отсекает DSN, список серверов и параметры подключения вместо одного имени.
 * @param string $host Домен либо IPv4/IPv6 без порта и схемы.
 * @return bool Пригодность для единственного SMTP-соединения.
 */
function mail_valid_host(string $host): bool
{
    return filter_var($host, FILTER_VALIDATE_IP) !== false
        || preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/Di', $host) === 1;
}

/**
 * Разрешает читаемый CA-файл только для данного SMTP-клиента.
 * @param string $path Абсолютный путь либо путь относительно корня проекта.
 * @return string|null Полный путь или null; системное доверие не изменяется.
 */
function mail_ca_file(string $path): ?string
{
    if ($path === '' || str_contains($path, "\0")) return null;
    $absolute = str_starts_with($path, '/') || preg_match('/^[a-z]:[\\\\\/]/i', $path) === 1;
    $resolved = realpath($absolute ? $path : dirname(__DIR__, 3) . '/' . $path);
    return $resolved !== false && is_file($resolved) && is_readable($resolved) ? $resolved : null;
}

/**
 * Сообщает, можно ли ставить письма в очередь с текущими настройками.
 * @return bool Результат проверки конфига без SMTP-запросов.
 */
function mail_configured(): bool
{
    return mail_settings_valid(mail_settings());
}

/**
 * Проверяет адрес и исключает управляющие символы/внедрение заголовков.
 * @param mixed $value Значение из сообщения или конфига.
 * @return bool Корректен ли одиночный почтовый адрес до 254 байт.
 */
function mail_valid_address(mixed $value): bool
{
    return is_string($value) && strlen($value) <= 254
        && !preg_match('/[\x00-\x20\x7f]/', $value)
        && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Не позволяет тестовым адресам уйти в настоящий внешний транспорт.
 * @param string $address Проверенный одиночный адрес.
 * @return bool true для зарезервированных учебных доменов и IP-literal.
 */
function mail_reserved_recipient(string $address): bool
{
    $domain = strtolower(substr($address, (int)strrpos($address, '@') + 1));
    if (str_starts_with($domain, '[')) return true;
    foreach (['test', 'invalid', 'example', 'localhost', 'local', 'example.com', 'example.org', 'example.net'] as $reserved) {
        if ($domain === $reserved || str_ends_with($domain, '.' . $reserved)) return true;
    }
    return false;
}

/**
 * Преобразует этап/код SMTP в безопасную ошибку для повторов очереди.
 * @param string $command Имя этапа, никогда не команда с секретом.
 * @param int $smtpCode Числовой код ответа либо 0 при потере соединения.
 * @param bool $submitted Был ли уже отправлен завершающий маркер DATA.
 * @return MailDeliveryException Отказ либо неопределённый результат.
 */
function mail_delivery_failure(string $command, int $smtpCode, bool $submitted): MailDeliveryException
{
    if ($submitted && ($smtpCode < 400 || $smtpCode >= 600)) return new MailDeliveryException('SMTP_DELIVERY_UNCERTAIN', false, true);
    if ($smtpCode >= 400 && $smtpCode < 500) return new MailDeliveryException('SMTP_TEMPORARY_FAILURE', true);
    if ($smtpCode >= 500 && $smtpCode < 600) {
        if (in_array($command, ['AUTH', 'Username', 'Password', 'User & Password'], true)) return new MailDeliveryException('SMTP_AUTH_FAILED');
        if ($command === 'RCPT TO') return new MailDeliveryException('SMTP_RECIPIENT_REJECTED');
        if ($command === 'MAIL FROM') return new MailDeliveryException('SMTP_SENDER_REJECTED');
        return new MailDeliveryException('SMTP_REJECTED');
    }
    return new MailDeliveryException('SMTP_CONNECTION_FAILED', true);
}
