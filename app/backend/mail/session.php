<?php
declare(strict_types=1);

/** Согласование SMTP-возможностей и аутентификация поверх защищённого сокета. */
final class SmtpSession
{
    public readonly SmtpConnection $connection;

    /**
     * Создаёт один сеанс без подключения и без вывода секретов в трассировке.
     * @param array<string,mixed> $settings Проверенные SMTP-настройки.
     * @return void Соединение будет открыто только методом connect().
     */
    public function __construct(#[SensitiveParameter] private readonly array $settings)
    {
        $this->connection = new SmtpConnection($settings);
    }

    /**
     * Выполняет EHLO, обязательный TLS и AUTH PLAIN либо LOGIN.
     * @return void SMTP готов к MAIL FROM; сетевые ошибки остаются безопасными.
     * @throws MailDeliveryException При сети, TLS, AUTH либо несовместимом сервере.
     */
    public function connect(): void
    {
        $this->connection->connect();
        $hello = $this->connection->command('EHLO', 'EHLO ' . $this->helloName(), [250]);
        if ($this->settings['encryption'] === 'starttls') {
            $this->connection->command('STARTTLS', 'STARTTLS', [220]);
            $this->connection->enableTls();
            $hello = $this->connection->command('EHLO', 'EHLO ' . $this->helloName(), [250]);
        }
        $this->authenticate($hello['lines']);
    }

    /**
     * Выбирает безопасное EHLO-имя из адреса сайта без схемы/порта/параметров.
     * @return string Проверенное доменное имя либо localhost для локальной копии.
     */
    private function helloName(): string
    {
        $host = parse_url($this->settings['appUrl'], PHP_URL_HOST);
        return is_string($host) && mail_valid_host($host) && !str_contains($host, ':') ? $host : 'localhost';
    }

    /**
     * Передаёт секреты только после установленного проверенного TLS.
     * @param list<string> $capabilities Строки последнего EHLO, повторённого после STARTTLS.
     * @return void Получен положительный SMTP 235.
     * @throws MailDeliveryException При отсутствии разрешённого механизма или отказе AUTH.
     */
    private function authenticate(array $capabilities): void
    {
        $mechanisms = [];
        foreach ($capabilities as $line) {
            if (preg_match('/^AUTH[= ]+(.+)$/i', $line, $match)) $mechanisms = array_merge($mechanisms, preg_split('/\s+/', strtoupper($match[1])));
        }
        if (in_array('PLAIN', $mechanisms, true)) {
            $response = $this->connection->command('AUTH', 'AUTH PLAIN', [334, 235]);
            if ($response['code'] === 334) {
                $secret = base64_encode("\0" . $this->settings['username'] . "\0" . $this->settings['password']);
                $this->connection->command('AUTH', $secret, [235]);
            }
            return;
        }
        if (in_array('LOGIN', $mechanisms, true)) {
            $this->connection->command('AUTH', 'AUTH LOGIN', [334]);
            $this->connection->command('Username', base64_encode($this->settings['username']), [334]);
            $this->connection->command('Password', base64_encode($this->settings['password']), [235]);
            return;
        }
        throw new MailDeliveryException('SMTP_AUTH_FAILED');
    }
}
