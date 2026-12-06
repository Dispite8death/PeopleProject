<?php
declare(strict_types=1);

/** Узкий SMTP-транспорт уведомлений: стандартные PHP Streams/OpenSSL, без SDK. */
final class SmtpMailTransport implements MailTransport
{
    /**
     * Валидирует конфигурацию; не проверяет доступность SMTP и не отправляет писем.
     * @param array<string,mixed> $settings Приватные SMTP-параметры.
     * @return void Транспорт готов к явному checkConnection() или send().
     * @throws MailDeliveryException При неполной конфигурации/отсутствии стандартного расширения.
     */
    public function __construct(#[SensitiveParameter] private readonly array $settings)
    {
        if (!extension_loaded('openssl') || !extension_loaded('mbstring')) throw new MailDeliveryException('MAIL_EXTENSION_MISSING');
        if (!mail_settings_valid($settings)) throw new MailDeliveryException('MAIL_NOT_CONFIGURED');
    }

    /**
     * Диагностирует TLS и AUTH без MAIL FROM, RCPT TO или DATA.
     * @return void Подключение и аутентификация доказаны, письмо не отправлено.
     * @throws MailDeliveryException При отказе подключения, TLS или AUTH.
     */
    public function checkConnection(): void
    {
        $session = new SmtpSession($this->settings);
        try {
            $session->connect();
        } catch (MailDeliveryException $error) {
            throw $error;
        } catch (Throwable) {
            throw mail_delivery_failure('CONNECT', 0, false);
        } finally {
            $session->connection->close();
        }
    }

    /**
     * Отправляет одно MIME-письмо, сохраняя стабильный Message-ID очереди.
     * @param array{toEmail:string,toName:string,subject:string,text:string,html:string,messageId:string} $message Проверяемые данные письма.
     * @return void Сервер ответил 250 после окончания DATA; это не подтверждение прочтения.
     * @throws MailDeliveryException При отказе; uncertain означает запрет автоматического дубля.
     */
    public function send(array $message): void
    {
        mail_validate_message($message);
        $mime = mail_build_mime($this->settings, $message);
        $session = new SmtpSession($this->settings);
        try {
            $session->connect();
            $session->connection->command('MAIL FROM', 'MAIL FROM:<' . $this->settings['fromAddress'] . '>', [250]);
            $session->connection->command('RCPT TO', 'RCPT TO:<' . $message['toEmail'] . '>', [250, 251]);
            $session->connection->command('DATA', 'DATA', [354]);
            $session->connection->submit($mime);
        } catch (MailDeliveryException $error) {
            if (!$session->connection->accepted) throw $error;
        } catch (Throwable) {
            if (!$session->connection->accepted) throw mail_delivery_failure('SEND', 0, $session->connection->submitted);
        } finally {
            $session->connection->close();
        }
    }
}
