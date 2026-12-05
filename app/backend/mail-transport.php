<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/bootstrap.php';
require_once __DIR__ . '/mail-template.php';

interface MailTransport
{
    /** toEmail, toName, subject, text, html и стабильный messageId. */
    public function send(array $message): void;
}

/** Не содержит SMTP-транскрипта, адресов, пароля или исходного исключения. */
final class MailDeliveryException extends RuntimeException
{
    public function __construct(
        public readonly string $codeKey,
        public readonly bool $retryable = false,
        public readonly bool $uncertain = false
    ) {
        parent::__construct($codeKey);
    }
}

function mail_settings(): array
{
    $input = app_config()['mail'] ?? [];
    return array_replace([
        'enabled' => false, 'host' => '', 'port' => 465, 'encryption' => 'smtps',
        'username' => '', 'password' => '', 'fromAddress' => '', 'fromName' => 'ПОКЕМОН', 'appUrl' => '', 'caFile' => '', 'dailyLimit' => 300,
    ], is_array($input) ? $input : []);
}

/** Проверяет конфигурацию, а не доставку/существование почтового ящика. */
function mail_settings_valid(array $settings): bool
{
    if (($settings['enabled'] ?? false) !== true) return false;
    $dailyLimit = array_key_exists('dailyLimit', $settings) ? $settings['dailyLimit'] : 300;
    if (!is_int($dailyLimit) || $dailyLimit < 1 || $dailyLimit > 300) return false;
    foreach (['host', 'encryption', 'username', 'password', 'fromAddress', 'fromName', 'appUrl'] as $key) {
        if (!is_string($settings[$key] ?? null) || $settings[$key] === '' || str_contains($settings[$key], "\0")) return false;
    }
    if (!is_int($settings['port'] ?? null) || $settings['port'] < 1 || $settings['port'] > 65535
        || !in_array($settings['encryption'], ['starttls', 'smtps'], true)
        || preg_match('/[\r\n]/', $settings['username'] . $settings['fromName'])
        || !mail_valid_address($settings['fromAddress']) || mail_public_app_url($settings['appUrl']) === null) return false;
    if (array_key_exists('caFile', $settings) && (!is_string($settings['caFile'])
        || ($settings['caFile'] !== '' && mail_ca_file($settings['caFile']) === null))) return false;
    // Ровно один host: запрещены DSN, списки серверов, встроенные порты и опции PHPMailer.
    $host = $settings['host'];
    return filter_var($host, FILTER_VALIDATE_IP) !== false
        || (strlen($host) <= 253 && preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/Di', $host) === 1);
}

/** Доверие только для SMTP-клиента, без установки проектной CA в систему/браузер. */
function mail_ca_file(string $path): ?string
{
    if ($path === '' || str_contains($path, "\0")) return null;
    $absolute = str_starts_with($path, '/') || preg_match('/^[a-z]:[\\\\\/]/i', $path) === 1;
    $resolved = realpath($absolute ? $path : dirname(__DIR__, 2) . '/' . $path);
    return $resolved !== false && is_file($resolved) && is_readable($resolved) ? $resolved : null;
}

function mail_configured(): bool
{
    return mail_settings_valid(mail_settings());
}

function mail_valid_address(mixed $value): bool
{
    return is_string($value) && strlen($value) <= 254 && !preg_match('/[\x00-\x20\x7f]/', $value)
        && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
}

/** Учебные адреса никогда не отправляются настоящему внешнему SMTP. */
function mail_reserved_recipient(string $address): bool
{
    $domain = strtolower(substr($address, (int)strrpos($address, '@') + 1));
    if (str_starts_with($domain, '[')) return true;
    foreach (['test', 'invalid', 'example', 'localhost', 'local', 'example.com', 'example.org', 'example.net'] as $reserved) {
        if ($domain === $reserved || str_ends_with($domain, '.' . $reserved)) return true;
    }
    return false;
}

/** Классификация по коду протокола: текст провайдера никогда не сохраняется. */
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

$mailAutoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
if (is_file($mailAutoload)) require_once $mailAutoload;
unset($mailAutoload);

if (class_exists(\PHPMailer\PHPMailer\SMTP::class)) {
    /** Фиксирует только этап/код; не копирует данные письма или ответы сервера. */
    final class MailTrackedSMTP extends \PHPMailer\PHPMailer\SMTP
    {
        public bool $submitted = false;
        public bool $accepted = false;
        public string $failedCommand = '';
        public int $failureCode = 0;

        protected function sendCommand($command, $commandstring, $expect)
        {
            if ($command === 'DATA END') $this->submitted = true;
            $success = parent::sendCommand($command, $commandstring, $expect);
            if ($command === 'DATA END' && $success) $this->accepted = true;
            if (!$success && !in_array($command, ['QUIT', 'RSET'], true)) {
                $this->failedCommand = $command;
                $this->failureCode = (int)($this->getError()['smtp_code'] ?? 0);
            } elseif ($success && !in_array($command, ['QUIT', 'RSET'], true)) {
                $this->failedCommand = '';
                $this->failureCode = 0;
            }
            return $success;
        }
    }
}

final class SmtpMailTransport implements MailTransport
{
    public function __construct(private readonly array $settings)
    {
        if (!mail_settings_valid($settings)) throw new MailDeliveryException('MAIL_NOT_CONFIGURED');
        if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class) || !class_exists(MailTrackedSMTP::class)) throw new MailDeliveryException('MAIL_DEPENDENCY_MISSING');
        if (!extension_loaded('openssl') || !extension_loaded('ctype') || !extension_loaded('mbstring')) throw new MailDeliveryException('MAIL_EXTENSION_MISSING');
    }

    /** Явная диагностическая команда: TLS/auth, без MAIL FROM, RCPT TO и DATA. */
    public function checkConnection(): void
    {
        [$mailer, $smtp] = $this->createMailer();
        try {
            if (!$mailer->smtpConnect()) throw mail_delivery_failure($smtp->failedCommand, $smtp->failureCode, false);
        } catch (Throwable) {
            throw mail_delivery_failure($smtp->failedCommand, $smtp->failureCode, false);
        } finally {
            $mailer->smtpClose();
        }
    }

    public function send(array $message): void
    {
        if (!mail_valid_address($message['toEmail'] ?? null)) throw new MailDeliveryException('MAIL_INVALID_RECIPIENT');
        if (mail_reserved_recipient($message['toEmail'])) throw new MailDeliveryException('MAIL_TEST_RECIPIENT_BLOCKED');
        foreach (['toName', 'subject', 'text', 'html', 'messageId'] as $key) {
            if (!is_string($message[$key] ?? null) || !mb_check_encoding($message[$key], 'UTF-8') || str_contains($message[$key], "\0")) throw new MailDeliveryException('MAIL_INVALID_MESSAGE');
        }
        if ($message['subject'] === '' || $message['text'] === '' || $message['html'] === ''
            || preg_match('/[\r\n]/', $message['subject'] . $message['toName'])
            || preg_match('/^<[a-z0-9][a-z0-9._-]{0,190}@[a-z0-9](?:[a-z0-9.-]{0,250}[a-z0-9])?>$/Di', $message['messageId']) !== 1) throw new MailDeliveryException('MAIL_INVALID_MESSAGE');
        [$mailer, $smtp] = $this->createMailer();
        $mailer->MessageID = $message['messageId'];
        try {
            $mailer->setFrom($this->settings['fromAddress'], $this->settings['fromName']);
            $mailer->addAddress($message['toEmail'], $message['toName']);
            $mailer->isHTML(true);
            $mailer->Subject = $message['subject'];
            $mailer->Body = $message['html'];
            $mailer->AltBody = $message['text'];
            $mailer->send();
        } catch (Throwable) {
            // После 250 письмо принято даже при ошибке последующего QUIT.
            if ($smtp->accepted) return;
            throw mail_delivery_failure($smtp->failedCommand, $smtp->failureCode, $smtp->submitted);
        } finally {
            $mailer->smtpClose();
        }
    }

    private function createMailer(): array
    {
        $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
        $smtp = new MailTrackedSMTP();
        $smtp->Timeout = 15;
        $smtp->Timelimit = 15;
        $smtp->do_debug = 0;
        $mailer->setSMTPInstance($smtp);
        $mailer->isSMTP();
        $mailer->SMTPDebug = 0;
        $mailer->Debugoutput = static function (): void {};
        $mailer->SMTPAuth = true;
        $mailer->Host = $this->settings['host'];
        $mailer->Port = $this->settings['port'];
        $mailer->SMTPSecure = $this->settings['encryption'] === 'smtps'
            ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        // Не допускаем незашифрованный fallback при отсутствии STARTTLS.
        $mailer->SMTPAutoTLS = false;
        $mailer->SMTPOptions = ['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false]];
        if (($this->settings['caFile'] ?? '') !== '') $mailer->SMTPOptions['ssl']['cafile'] = mail_ca_file($this->settings['caFile']);
        $mailer->Username = $this->settings['username'];
        $mailer->Password = $this->settings['password'];
        $mailer->Timeout = 15;
        $mailer->CharSet = 'UTF-8';
        $mailer->Encoding = 'base64';
        $mailer->XMailer = null;
        return [$mailer, $smtp];
    }
}
