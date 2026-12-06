<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/app/database.php';
require dirname(__DIR__, 2) . '/app/backend/service.php';
require dirname(__DIR__, 2) . '/app/integrations/directory/source.php';
require dirname(__DIR__, 2) . '/app/integrations/directory/bind.php';

/**
 * Читает локальный документ CLI, не исполняя PHP и не разрешая большие выгрузки.
 * @param string $path Путь к JSON выгрузки или явной привязки.
 * @return array<string,mixed> Объект JSON; пароли и токены в формате запрещены валидаторами.
 * @throws RuntimeException При отсутствии файла или размере более 2 MiB.
 * @throws JsonException При повреждённом JSON.
 */
function sdo_cli_document(string $path): array
{
    if (!is_file($path) || filesize($path) > 2097152) throw new RuntimeException('Нужен JSON-файл размером до 2 MiB.');
    $raw = file_get_contents($path);
    if ($raw === false || !str_starts_with(ltrim($raw), '{')) throw new RuntimeException('Нужен JSON-объект.');
    $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($data)) throw new RuntimeException('Нужен JSON-объект.');
    return $data;
}

/**
 * Выбирает действующего администратора только в явно указанном SDO-конфиге.
 * @param PDO $db БД профиля SDO, не университетская БД.
 * @return WorkspaceService Сервис локального администратора для проверки общих правил.
 * @throws RuntimeException При другом профиле либо отсутствии действующего admin.
 * CLI предназначен для оператора сервера; не является HTTP endpoint.
 */
function sdo_cli_service(PDO $db): WorkspaceService
{
    if ((app_config()['portal']['mode'] ?? '') !== 'sdo') throw new RuntimeException('Задайте POKEMON_CONFIG профиля sdo.');
    $user = row($db, "SELECT u.* FROM users u JOIN user_roles r ON r.user_id=u.id AND r.role='admin' WHERE u.active=1 AND u.directory_enabled=1 ORDER BY u.id LIMIT 1");
    if (!$user) throw new RuntimeException('Нужен действующий локальный администратор.');
    $_SESSION = ['user_id' => $user['id'], 'session_version' => $user['session_version']];
    return new WorkspaceService($db, user_view($db, $user));
}

/**
 * Выполняет preview/apply/bind с теми же сервисами, что HTTP API.
 * @param array<int,string> $args Аргументы после имени скрипта: команда, файл, expectedHash.
 * @return array<string,mixed> Сводный результат без исходного полного документа.
 * @throws Throwable При ошибке: запись откатывает service->command(), не продолжает частичный импорт.
 */
function sdo_directory_cli(array $args): array
{
    $db = database();
    $service = sdo_cli_service($db);
    $action = $args[0] ?? '';
    if ($action === 'status') return directory_status($db, $service->viewer);
    $document = in_array($action, ['fetch-preview', 'fetch-apply'], true) ? directory_fetch() : sdo_cli_document($args[1] ?? '');
    if (in_array($action, ['preview', 'fetch-preview'], true)) {
        $plan = analytics_read($db, fn() => directory_preview($db, $document));
        unset($plan['document']);
        return $plan;
    }
    $hash = integration_hash($document);
    if (in_array($action, ['apply', 'fetch-apply'], true)) {
        $expected = $args[$action === 'fetch-apply' ? 1 : 2] ?? '';
        return $service->command('directory-apply-' . $hash, $hash, 200, fn() => directory_apply($service, $document, $expected))['data'];
    }
    if ($action === 'bind') return $service->command('directory-bind-' . $hash, $hash, 200, fn() => directory_bind($service, $document))['data'];
    throw new RuntimeException('Команды: status | preview <json> | apply <json> <previewHash> | bind <json> | fetch-preview | fetch-apply <previewHash>');
}

if (PHP_SAPI !== 'cli') exit(1);
try {
    echo json_encode(sdo_directory_cli(array_slice($argv, 1)), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (ApiProblem $error) {
    fwrite(STDERR, json_encode(['code' => $error->errorCode, 'message' => $error->getMessage(), 'fields' => $error->fields], JSON_UNESCAPED_UNICODE) . PHP_EOL);
    exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, 'Синхронизация не выполнена: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
