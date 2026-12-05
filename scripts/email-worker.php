<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/app/database.php';
require dirname(__DIR__) . '/app/backend/email-delivery.php';

$option = $argv[1] ?? '';
if (count($argv) > 2 || !in_array($option, ['', '--once', '--check', '--status'], true)) {
    fwrite(STDERR, "Usage: php scripts/email-worker.php [--once|--check|--status]\n");
    exit(1);
}
try {
    if ($option === '--status') {
        $counts = array_fill_keys(['pending', 'sending', 'sent', 'failed', 'cancelled', 'uncertain'], 0);
        foreach (rows(database(), 'SELECT state, COUNT(*) AS n FROM email_outbox GROUP BY state') as $item) $counts[$item['state']] = (int)$item['n'];
        echo json_encode(['configured' => mail_configured(), 'queue' => $counts, 'quota' => email_quota_status(database())], JSON_THROW_ON_ERROR), PHP_EOL;
        exit;
    }
    if (!mail_configured()) throw new RuntimeException('Почтовая отправка выключена или SMTP-настройки не заполнены.');
    $transport = new SmtpMailTransport(mail_settings());
    if ($option === '--check') {
        $transport->checkConnection();
        echo "SMTP connection and authentication succeeded. No message sent.\n";
        exit;
    }
    $db = database();
    echo "Email worker started. SMTP acceptance is not a guarantee of inbox delivery. Ctrl+C stops the worker.\n";
    $lastQuotaReport = null;
    do {
        $stats = email_deliver($db, $transport);
        // A full allowance is a normal wait, not an SMTP failure every 5 seconds.
        $report = $stats;
        if ($stats['quotaDeferred'] > 0 || $option === '--once') $report['quota'] = email_quota_status($db);
        $quotaKey = $stats['quotaDeferred'] > 0 ? json_encode($report['quota'], JSON_THROW_ON_ERROR) : null;
        $activity = array_sum($stats) - $stats['quotaDeferred'];
        if ($option === '--once' || $activity > 0 || ($quotaKey !== null && $quotaKey !== $lastQuotaReport)) echo json_encode($report, JSON_THROW_ON_ERROR), PHP_EOL;
        $lastQuotaReport = $quotaKey;
        if ($option !== '--once') sleep(5);
    } while ($option !== '--once');
} catch (MailDeliveryException $error) {
    fwrite(STDERR, 'Email worker stopped: ' . $error->codeKey . PHP_EOL);
    exit(1);
} catch (Throwable) {
    // Не печатаем сырые ошибки SMTP/БД: в них могут оказаться адреса и секреты.
    fwrite(STDERR, "Email worker stopped. Check local SMTP configuration, dependencies and database; secrets were not printed.\n");
    exit(1);
}
