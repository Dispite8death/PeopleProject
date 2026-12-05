<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/backend/mail-transport.php';

$checks = 0;
function mail_test(bool $condition, string $label): void
{
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    $checks++;
}

$settings = [
    'enabled' => true, 'host' => 'smtp.example.com', 'port' => 465, 'encryption' => 'smtps',
    'username' => 'service@example.com', 'password' => 'not-a-real-secret',
    'fromAddress' => 'service@example.com', 'fromName' => 'ПОКЕМОН', 'appUrl' => 'https://platform.example.com/cabinet/',
];
mail_test(mail_settings_valid($settings), 'SMTPS configuration');
mail_test(mail_settings_valid(array_replace($settings, ['port' => 587, 'encryption' => 'starttls'])), 'STARTTLS configuration');
foreach ([['enabled' => 1], ['port' => '465'], ['port' => 0], ['port' => 65536], ['encryption' => 'none'], ['host' => 'smtp://smtp.example.com'], ['host' => 'smtp.one;smtp.two'], ['host' => 'smtp.example.com:465'], ['host' => "smtp.example.com\r\n"], ['fromAddress' => "sender@example.com\r\nBcc:a@example.com"], ['username' => "name\nother"], ['password' => ''], ['fromName' => "Platform\nBcc:other"], ['appUrl' => 'javascript:alert(1)']] as $bad) {
    mail_test(!mail_settings_valid(array_replace($settings, $bad)), 'reject malformed configuration');
}
foreach (['javascript:alert(1)', 'data:text/html,hello', 'https://user:password@example.com/', 'https://example.com/?token=secret', 'https://example.com/#access=secret', '//example.com/', "https://example.com/\r\n"] as $url) {
    mail_test(mail_public_app_url($url) === null, 'unsafe app URL rejected');
}
mail_test(mail_public_app_url('http://localhost:18080/') === 'http://localhost:18080/', 'local pilot URL');
mail_test(!mail_settings_valid(array_replace($settings, ['caFile' => 'non-existent-ca.pem'])), 'missing custom CA rejected');
mail_test(!mail_settings_valid(array_replace($settings, ['caFile' => false])), 'invalid CA setting type rejected');
mail_test(mail_settings_valid(array_replace($settings, ['caFile' => 'config/certs/russian-trusted-root.pem'])), 'readable project CA accepted');
$rendered = mail_render_notification(
    ['title' => "Заявка отменена\r\nBcc: никто", 'text' => 'Описание <script>alert(1)</script> & "текст"' . "\nСледующая строка"],
    ['name' => '<Анна>', 'email' => 'person@example.test'], $settings
);
mail_test(!str_contains($rendered['subject'], "\r") && !str_contains($rendered['subject'], "\n"), 'subject is a single line');
mail_test(str_contains($rendered['text'], 'Здравствуйте, <Анна>!'), 'plain recipient greeting');
mail_test(str_contains($rendered['html'], '&lt;Анна&gt;') && str_contains($rendered['html'], '&lt;script&gt;'), 'escape recipient and notification HTML');
mail_test(!str_contains($rendered['html'], '<script>'), 'no executable notification HTML');
mail_test(str_contains($rendered['html'], '<br>'), 'preserve notification line breaks');
mail_test(str_contains($rendered['text'], $settings['appUrl']) && str_contains($rendered['html'], $settings['appUrl']), 'cabinet link in both alternatives');
mail_test(!str_contains($rendered['text'] . $rendered['html'], $settings['password']), 'template does not contain SMTP credentials');
mail_test(str_contains($rendered['text'], 'Ответ на это письмо не изменит'), 'explains how to act');
foreach (['a@example.test', 'a@nested.test', 'a@invalid', 'a@nested.invalid', 'a@example', 'a@nested.example', 'a@localhost', 'a@dev.local', 'a@example.com', 'a@child.example.org', 'a@example.net', 'a@[127.0.0.1]'] as $address) {
    mail_test(mail_reserved_recipient($address), 'reserved test recipient blocked');
}
mail_test(!mail_reserved_recipient('person@gmail.com'), 'real domain permitted');
mail_test(!mail_reserved_recipient('person@myexample.com'), 'reserved check uses domain boundary');
mail_test(mail_valid_address('person+label@real-domain.ru'), 'valid mailbox');
mail_test(!mail_valid_address("person@example.com\r\nBcc:other@example.com"), 'recipient header injection blocked');
foreach ([['RCPT TO', 450, false, true, false, 'SMTP_TEMPORARY_FAILURE'], ['RCPT TO', 550, false, false, false, 'SMTP_RECIPIENT_REJECTED'], ['MAIL FROM', 550, false, false, false, 'SMTP_SENDER_REJECTED'], ['Password', 535, false, false, false, 'SMTP_AUTH_FAILED'], ['DATA END', 451, true, true, false, 'SMTP_TEMPORARY_FAILURE'], ['DATA END', 554, true, false, false, 'SMTP_REJECTED'], ['DATA END', 0, true, false, true, 'SMTP_DELIVERY_UNCERTAIN'], ['DATA END', 250, true, false, true, 'SMTP_DELIVERY_UNCERTAIN'], ['', 0, false, true, false, 'SMTP_CONNECTION_FAILED']] as [$command, $code, $submitted, $retry, $uncertain, $key]) {
    $error = mail_delivery_failure($command, $code, $submitted);
    mail_test($error->retryable === $retry && $error->uncertain === $uncertain && $error->codeKey === $key, 'SMTP retry classification');
    mail_test($error->getMessage() === $key && $error->getPrevious() === null, 'safe error without raw provider exception');
}
if (extension_loaded('ctype') && class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
    $transport = new SmtpMailTransport($settings);
    try {
        $transport->send(['toEmail' => 'test@example.test']);
        throw new RuntimeException('FAIL: expected reserved recipient error');
    } catch (MailDeliveryException $error) {
        mail_test($error->codeKey === 'MAIL_TEST_RECIPIENT_BLOCKED' && !$error->retryable, 'real transport blocks reserved recipients before a socket');
    }
    try {
        $transport->send(['toEmail' => "test@gmail.com\r\nBcc:other@example.com"]);
        throw new RuntimeException('FAIL: expected invalid recipient error');
    } catch (MailDeliveryException $error) {
        mail_test($error->codeKey === 'MAIL_INVALID_RECIPIENT', 'real transport rejects header injection before a socket');
    }
}
echo "PASS: $checks mail template/transport validation checks (no network)\n";
