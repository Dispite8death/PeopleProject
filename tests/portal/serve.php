<?php
declare(strict_types=1);

/**
 * Только loopback-стенд во временном окружении теста; не пример подлинного API/сессии ЛК.
 * Личность задаётся серверной переменной окружения, browser body/header её не выбирает.
 */
$root = dirname(__DIR__, 2);
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
    || getenv('POKEMON_MVC_TEST_MODE') !== 'synthetic-only' || !getenv('POKEMON_CONFIG')) {
    http_response_code(404);
    exit;
}
require $root . '/app/database.php';
require $root . '/app/modules/events/autoload.php';
if (!str_ends_with(app_config()['database']['name'], '_test')) throw new RuntimeException('Test database required.');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (portal_test_asset($root, $path)) exit;
session_name('events_fixture_host');
session_start();
$_SESSION += ['host_marker' => 'kept', 'user_id' => 'unrelated-host-sentinel', 'session_version' => 987,
    'portal_fixture_csrf' => bin2hex(random_bytes(24))];
try {
    $db = database();
    $host = portal_test_host($db);
    $store = new PeopleProject\Events\Infrastructure\SourceSettings\FileSettingsStore(getenv('POKEMON_EVENTS_SETTINGS_FILE'), $root . '/public');
    $policy = new PeopleProject\Events\Infrastructure\SourceSettings\SourceConnectionPolicy();
    $source = new PeopleProject\Events\Infrastructure\SourceSettings\ExternalSourceSettings($store,
        new PeopleProject\Events\Infrastructure\SourceSettings\SourceConnectionFactory($policy));
    $module = PeopleProject\Events\ModuleFactory::compose(new PeopleProject\Events\Infrastructure\WorkspaceGateway($db, $host), $host, $source);
    $response = $module->handle($path, portal_test_request());
    portal_test_session_intact();
    portal_test_output($response);
} catch (Throwable) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Локальный синтетический MVC-стенд недоступен.';
}

/**
 * Отдаёт только заранее известные ресурсы модуля, не произвольный файл из URI.
 * @param string $root Корень проекта.
 * @param string $path Path запроса без query string.
 * @return bool Был ли это разрешённый CSS/JS; секреты и дерево проекта не обслуживаются.
 */
function portal_test_asset(string $root, string $path): bool
{
    $files = ['/assets/css/portal-events.css' => 'text/css', '/assets/js/portal-events/index.js' => 'text/javascript',
        '/assets/js/portal-events/forms.js' => 'text/javascript', '/assets/js/portal-events/navigation.js' => 'text/javascript',
        '/assets/js/portal-events/status.js' => 'text/javascript'];
    if (!isset($files[$path])) return false;
    header('Content-Type: ' . $files[$path] . '; charset=utf-8');
    readfile($root . '/public' . $path);
    return true;
}

/**
 * Создаёт явный fake HostContext; реальные ключи сессии/идентификаторы университета неизвестны.
 * @param PDO $db Только собственная тестовая БД.
 * @return PeopleProject\Events\Infrastructure\CallbackHostContext Серверные fixture callbacks.
 */
function portal_test_host(PDO $db): PeopleProject\Events\Infrastructure\CallbackHostContext
{
    $actor = getenv('POKEMON_MVC_TEST_ACTOR');
    if (!in_array($actor, ['student', 'outsider', 'admin'], true)) throw new RuntimeException('Unknown test actor.');
    $read = static function () use ($db, $actor): array {
        $user = row($db, 'SELECT id,active,directory_enabled FROM users WHERE id=?', [$actor]);
        return ['id' => $user['id'], 'active' => (bool)$user['active'], 'directoryEnabled' => (bool)$user['directory_enabled'],
            'roles' => array_column(rows($db, 'SELECT role FROM user_roles WHERE user_id=?', [$actor]), 'role')];
    };
    return new PeopleProject\Events\Infrastructure\CallbackHostContext($read,
        static fn(): string => $_SESSION['portal_fixture_csrf'],
        static fn(string $token): bool => hash_equals($_SESSION['portal_fixture_csrf'], $token),
        static fn(string $permission): bool => $permission === 'events.view' || ($permission === 'events.manageSettings' && $actor === 'admin'));
}

/**
 * Разбирает только ограниченное тело собственной формы или JSON; хостовый адаптер будет иным.
 * @return PeopleProject\Events\Http\Request Без данных идентичности из браузера.
 * @throws JsonException При повреждённом JSON.
 */
function portal_test_request(): PeopleProject\Events\Http\Request
{
    $headers = getallheaders();
    $input = $_POST;
    if (str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
        $body = file_get_contents('php://input', false, null, 0, 65537);
        if (strlen($body) > 65536) throw new RuntimeException('Test request too large.');
        $input = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($input) || array_is_list($input)) throw new RuntimeException('JSON object required.');
    }
    return new PeopleProject\Events\Http\Request($_SERVER['REQUEST_METHOD'], $input, [], $headers);
}

/** @return void Проверяет, что модуль не заменил host session своим login/logout. @throws RuntimeException При нарушении. */
function portal_test_session_intact(): void
{
    if ($_SESSION['host_marker'] !== 'kept' || $_SESSION['user_id'] !== 'unrelated-host-sentinel' || $_SESSION['session_version'] !== 987) {
        throw new RuntimeException('Module modified the synthetic host session.');
    }
}

/**
 * Демонстрирует обязанность хоста: отправить Response и обернуть только HTML в общий layout.
 * @param PeopleProject\Events\Http\Response $response Значение контроллера.
 * @return void Не отправляет письма и не вызывает реальный движок ЛК.
 */
function portal_test_output(PeopleProject\Events\Http\Response $response): void
{
    http_response_code($response->status);
    foreach ($response->headers as $name => $value) header($name . ': ' . $value);
    if (str_starts_with($response->headers['Content-Type'] ?? '', 'text/html')) {
        echo '<!doctype html><html lang="ru"><head><meta charset="utf-8"><title>Локальный MVC-стенд</title>';
        echo '<link rel="stylesheet" href="/assets/css/portal-events.css"></head><body><aside>Синтетическая оболочка ЛК · <a href="/events">Мероприятия</a></aside><main>';
        echo $response->body;
        echo '</main><script type="module">import {mount} from "/assets/js/portal-events/index.js"; document.querySelectorAll("[data-events-module]").forEach(root=>mount(root));</script></body></html>';
    } else echo $response->body;
}
