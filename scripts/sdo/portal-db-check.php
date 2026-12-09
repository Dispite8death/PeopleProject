<?php
declare(strict_types=1);

// До autoload, окружения и чтения конфигов: этот файл не является публичным диагностическим роутом.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ini_set('display_errors', '0');
require_once dirname(__DIR__, 2) . '/app/integrations/portal/source-check/bootstrap.php';
use PeopleProject\Portal\SourceCheck\CliCommand;

$result = CliCommand::execute(array_slice($argv, 1), getenv('EVENTS_PORTAL_CONFIG'));
fwrite(STDOUT, $result['output']);
exit($result['exit']);
