<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/app/database.php';
require dirname(__DIR__) . '/app/backend/max-delivery.php';

$options = array_slice($argv, 1);
$allowed = ['--check', '--once', '--deliver-only'];
foreach ($options as $option) {
    if (!in_array($option, $allowed, true)) {
        fwrite(STDERR, "Usage: php scripts/max-worker.php [--check|--once|--deliver-only]\n"); exit(1);
    }
}
try {
    if (!max_configured()) throw new RuntimeException('MAX выключен или не настроен в локальной конфигурации.');
    $client = new MaxApiClient(max_settings());
    if (in_array('--check', $options, true)) {
        $bot = $client->request('GET', '/me');
        echo json_encode(['connected' => true, 'username' => $bot['username'] ?? null, 'name' => $bot['first_name'] ?? $bot['name'] ?? null], JSON_UNESCAPED_UNICODE), PHP_EOL;
        exit;
    }
    $db = database();
    max_purge_expired($db);
    $lastPurge = time();
    if (in_array('--deliver-only', $options, true)) {
        echo json_encode(max_deliver($db, $client)), PHP_EOL;
        exit;
    }
    // Сохраняем один poller на конкретный бот, даже если запустить вторую копию проекта.
    $lock = 'pokemon_max_poll_' . substr(hash('sha256', max_settings()['botToken']), 0, 20);
    if ((int)row($db, 'SELECT GET_LOCK(?, 0) AS acquired', [$lock])['acquired'] !== 1) throw new RuntimeException('Другой обработчик MAX уже работает.');
    try {
        $subscriptions = $client->request('GET', '/subscriptions');
        if (!empty($subscriptions['subscriptions'])) throw new RuntimeException('Настроен Webhook: Long Polling одновременно использовать нельзя.');
        echo "MAX worker started. Ctrl+C stops the worker; token is never printed.\n";
        $once = in_array('--once', $options, true);
        do {
            try {
                if (time() - $lastPurge >= 60) {
                    max_purge_expired($db);
                    $lastPurge = time();
                }
                $stored = row($db, "SELECT value FROM max_worker_state WHERE name = 'poll_marker'");
                $query = ['timeout' => $once ? 0 : 15, 'limit' => 100, 'types' => 'message_created,message_callback,bot_started,bot_stopped'];
                if ($stored && $stored['value'] !== null) $query['marker'] = $stored['value'];
                $batch = $client->request('GET', '/updates', $query, null, 25);
                if (!is_array($batch['updates'] ?? null)) throw new MaxApiException(200, 'INVALID_UPDATES');
                foreach ($batch['updates'] as $update) {
                    if (is_array($update)) max_process_update($db, $update, $client);
                }
                if (isset($batch['marker']) && (is_int($batch['marker']) || (is_string($batch['marker']) && preg_match('/^[0-9]+$/D', $batch['marker'])))) {
                    execute_sql($db, "INSERT INTO max_worker_state (name, value) VALUES ('poll_marker', ?) ON DUPLICATE KEY UPDATE value = VALUES(value)", [(string)$batch['marker']]);
                }
                $stats = max_deliver($db, $client);
                if ($once || array_sum($stats) > 0) echo json_encode(['updates' => count($batch['updates'])] + $stats), PHP_EOL;
            } catch (MaxApiException $error) {
                fwrite(STDERR, $error->getMessage() . PHP_EOL);
                if ($once || $error->httpStatus === 401) throw $error;
                sleep(5);
            }
        } while (!$once);
    } finally {
        row($db, 'SELECT RELEASE_LOCK(?) AS released', [$lock]);
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'MAX worker stopped: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
