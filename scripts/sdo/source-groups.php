<?php
declare(strict_types=1);

// До autoload/окружения/конфигов: это не публичный маршрут и не административная веб-форма.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ini_set('display_errors', '0');
require_once dirname(__DIR__, 2) . '/app/integrations/portal/group-catalogue/bootstrap.php';
use PeopleProject\Portal\GroupCatalogue\CliCommand;

$result = CliCommand::execute(array_slice($argv, 1), getenv('EVENTS_PORTAL_CONFIG'));
fwrite(STDOUT, $result['output']);
exit($result['exit']);
