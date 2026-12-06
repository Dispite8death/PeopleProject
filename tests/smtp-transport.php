<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/app/backend/mail-transport.php';
$case = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
if ((($case['operation'] ?? '') !== 'validate' && !in_array($case['settings']['host'] ?? null, ['localhost', '127.0.0.1'], true))
    || ($case['settings']['port'] ?? 0) < 1024
    || ($case['settings']['password'] ?? '') !== 'smtp-fixture-password') {
    throw new RuntimeException('Local SMTP fixture only.');
}
try {
    if (($case['operation'] ?? '') === 'validate') {
        if (!mail_settings_valid($case['settings'])) throw new MailDeliveryException('MAIL_NOT_CONFIGURED');
        mail_validate_message($case['message']);
        echo json_encode(['ok' => true]), PHP_EOL;
        exit;
    }
    $transport = new SmtpMailTransport($case['settings']);
    if (($case['operation'] ?? '') === 'check') $transport->checkConnection();
    else $transport->send($case['message']);
    echo json_encode(['ok' => true]), PHP_EOL;
} catch (MailDeliveryException $error) {
    echo json_encode(['ok' => false, 'code' => $error->codeKey, 'retryable' => $error->retryable, 'uncertain' => $error->uncertain]), PHP_EOL;
}
