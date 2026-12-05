<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require '/srv/peopleproject/app/app/backend/mail-transport.php';
$folder = '/etc/peopleproject/smtp';
$marker = $folder . '/smoke.json';
if (is_file($marker)) {
    $prior = json_decode(file_get_contents($marker), true, 512, JSON_THROW_ON_ERROR);
    if (($prior['stage'] ?? null) !== 'completed') throw new RuntimeException('Prior SMTP smoke requires inspection; do not repeat an uncertain send.');
    echo json_encode($prior, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}
$paused = file_get_contents('/run/peopleproject-smtp/config/outbound.ini');
if (preg_match_all('/^\s*disabled\s*=\s*([^;\r\n]*)/mi', $paused, $matches) !== 1 || strtolower(trim($matches[1][0])) !== 'true') throw new RuntimeException('SMTP smoke requires paused external delivery.');
$main = json_decode(file_get_contents('/etc/peopleproject/config.json'), true, 512, JSON_THROW_ON_ERROR);
if (($main['mail']['enabled'] ?? false) !== false) throw new RuntimeException('Main application mail must remain disabled.');
$settings = json_decode(file_get_contents($folder . '/client-mail.json'), true, 512, JSON_THROW_ON_ERROR);
if ($settings['host'] !== '127.0.0.1' || $settings['port'] !== 2525) throw new RuntimeException('Loopback-only smoke.');
$settings['enabled'] = true;
$domain = substr($settings['fromAddress'], (int)strrpos($settings['fromAddress'], '@') + 1);
$recipient = 'smtp-check@' . $domain;
$policy = json_decode(file_get_contents($folder . '/policy.json'), true, 512, JSON_THROW_ON_ERROR);
if (!in_array($recipient, $policy['allowedRecipients'], true)) throw new RuntimeException('Synthetic recipient is not allowed.');
$before = glob('/var/lib/peopleproject-smtp/queue/*') ?: [];
if (count($before) !== 0) throw new RuntimeException('Inspect the existing paused queue before a new smoke.');
$transport = new SmtpMailTransport($settings);
$transport->checkConnection();
$messageId = '<smtp-cloud-check-' . bin2hex(random_bytes(16)) . '@' . $domain . '>';
file_put_contents($marker, json_encode(['stage' => 'prepared', 'messageId' => $messageId], JSON_THROW_ON_ERROR));
chmod($marker, 0600);
$message = mail_render_notification(['title' => 'Техническая проверка SMTP', 'text' => 'Только локальная проверка очереди. Внешняя доставка приостановлена.'], ['name' => 'Синтетический тест'], $settings);
$transport->send($message + ['toEmail' => $recipient, 'toName' => 'Синтетический тест', 'messageId' => $messageId]);
$after = glob('/var/lib/peopleproject-smtp/queue/*') ?: [];
if (count($after) !== 1) throw new RuntimeException('SMTP queue count mismatch; inspect the prepared smoke before retrying.');
$result = ['stage' => 'completed', 'smtpAccepted' => 1, 'queueFiles' => count($after), 'externalDeliveryPaused' => true, 'mainMailRemainsDisabled' => true, 'sqlMutations' => 0, 'recipientIsSynthetic' => true, 'inboxDeliveryVerified' => false, 'messageId' => $messageId, 'completedAtUtc' => gmdate('c')];
file_put_contents($marker, json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
chmod($marker, 0600);
echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
