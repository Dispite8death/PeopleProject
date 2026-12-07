<?php
declare(strict_types=1);

// Запускать только через events-module.py с явно выделенной *_test БД и выключенными доставками.
require dirname(__DIR__) . '/app/database.php';
require dirname(__DIR__) . '/app/backend/service.php';
require dirname(__DIR__) . '/app/modules/events/autoload.php';
require __DIR__ . '/events-module/helpers.php';
require __DIR__ . '/events-module/privacy.php';
require __DIR__ . '/events-module/business.php';
require __DIR__ . '/events-module/admin.php';

if (PHP_SAPI !== 'cli' || !getenv('POKEMON_CONFIG') || !str_ends_with(app_config()['database']['name'], '_test')) {
    throw new RuntimeException('Module checks require an explicit isolated *_test database.');
}
if ((app_config()['mail']['enabled'] ?? false) || (app_config()['max']['enabled'] ?? false)) {
    throw new RuntimeException('Module checks require disabled external deliveries.');
}
$db = database();
$checks = 0;
events_seed($db);
$_SESSION = ['host_sentinel' => 'preserve-existing-host-context', 'user_id' => 'outsider', 'csrf' => 'host-private-sentinel'];
$originalSession = $_SESSION;
events_privacy_cases($db);
events_business_cases($db);
events_core_identity_cases($db);
events_admin_cases();
events_check($_SESSION === $originalSession, 'All module controllers preserve the complete existing host session.');
events_check((int)row($db, 'SELECT COUNT(*) AS n FROM email_outbox')['n'] === 0, 'Module tests create no email jobs while delivery is disabled.');
events_check((int)row($db, 'SELECT COUNT(*) AS n FROM max_outbox')['n'] === 0, 'Module tests create no MAX jobs while delivery is disabled.');
echo "PASS: $checks MVC controller/model/core checks (isolated test DB, no external delivery)\n";
