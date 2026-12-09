<?php
declare(strict_types=1);

/** Loopback-only native Router/View + настоящий teacher API; production auth/index/config/Model/Db не исполняются. */
require __DIR__ . '/e2e_portal.php';
if (getenv('POKEMON_ONEC_E2E') !== 'synthetic-only'
    || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
    || !preg_match('/^127\.0\.0\.1:\d+$/D', $_SERVER['HTTP_HOST'] ?? '')) {
    http_response_code(404);
    exit;
}
$folder = getenv('POKEMON_ONEC_E2E_FOLDER');
$options = is_string($folder) ? json_decode(file_get_contents($folder . '/portal-options.json'), true, 32, JSON_THROW_ON_ERROR) : null;
if (!is_array($options) || realpath(getenv('POKEMON_CONFIG') ?: '') !== realpath($options['appConfigFile'])) {
    throw new RuntimeException('Explicit matching fixture configuration required.');
}
$raw = json_decode(file_get_contents($options['appConfigFile']), true, 64, JSON_THROW_ON_ERROR);
if ($raw['database']['host'] !== '127.0.0.1' || $raw['database']['port'] !== 13327
    || !str_ends_with($raw['database']['name'], '_test') || $raw['mail']['enabled'] || $raw['max']['enabled']) {
    throw new RuntimeException('Only synthetic loopback test database and disabled delivery allowed.');
}
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; connect-src 'self'; img-src 'self' data:; frame-ancestors 'none'");
header('Cache-Control: no-store');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if ($path === '/__e2e/health') {
    header('Content-Type: application/json');
    echo '{"ok":true,"syntheticOnly":true,"deliveryEnabled":false}';
    return;
}
if (peopleproject_e2e_asset((string)$path, $options)) return;
if ($path === '/' || $path === '/__e2e/' || str_starts_with((string)$path, '/__e2e/student/')) {
    peopleproject_e2e_select((string)$path, $folder);
    return;
}
if (!preg_match('~^/events(?:$|/requests/[A-Za-z0-9_-]{1,36}$|/invitations/[A-Za-z0-9_-]{1,36}/respond$|/service/onec/v1/[a-z/]+$)~D', (string)$path)) {
    http_response_code(404);
    exit;
}
$service = str_starts_with((string)$path, '/events/service/onec/v1/');
if (!$service) peopleproject_e2e_session($folder);
foreach (['Router', 'Controller', 'View'] as $class) require $options['original'] . '/application/core/' . $class . '.php';
spl_autoload_register(static function (string $class) use ($options): void {
    $allowed = ['application\\controllers\\EventsController' => 'EventsController', 'application\\controllers\\OneceventsController' => 'OneceventsController'];
    if (isset($allowed[$class])) require $options['documentRoot'] . '/application/controllers/' . $allowed[$class] . '.php';
});
chdir($options['documentRoot']);
ob_start();
(new application\core\Router())->run();
$body = ob_get_clean();
if (!$service && str_contains($body, '<body')) {
    $body = preg_replace_callback('~(<div\b[^>]*\bclass="app-content"[^>]*>)~i',
        static fn(array $match): string => $match[1] . peopleproject_e2e_banner(), $body, 1);
}
if (class_exists('application\\lib\\Db', false) || class_exists('application\\core\\Model', false)) throw new RuntimeException('Original Model/Db must not load.');
echo $body;

/**
 * Читает только static assets из собственного проекта/неизменённого original; PHP/index/config не раздаются.
 * @param string $path Проверенный URL. @param array $options Только закрытые серверные пути. @return bool true если ответ завершён.
 */
function peopleproject_e2e_asset(string $path, array $options): bool
{
    $roots = ['/assets/' => $options['projectRoot'] . '/public/assets/', '/public/' => $options['original'] . '/public/',
        '/docs/' => $options['original'] . '/docs/', '/modules/peopleproject-events/public/' => $options['documentRoot'] . '/modules/peopleproject-events/public/'];
    foreach ($roots as $prefix => $root) {
        if (!str_starts_with($path, $prefix)) continue;
        $file = realpath($root . substr($path, strlen($prefix)));
        $types = ['css' => 'text/css', 'js' => 'text/javascript', 'svg' => 'image/svg+xml', 'png' => 'image/png',
            'jpg' => 'image/jpeg', 'ico' => 'image/x-icon', 'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf'];
        $suffix = $file ? strtolower(pathinfo($file, PATHINFO_EXTENSION)) : '';
        if (!$file || !is_file($file) || !str_starts_with($file, realpath($root) . DIRECTORY_SEPARATOR) || !isset($types[$suffix])) {
            http_response_code(404);
            return true;
        }
        header('Content-Type: ' . $types[$suffix]);
        readfile($file);
        return true;
    }
    return false;
}

/** @param string $path Один из четырёх явных fixture aliases. @param string $folder Своя сессия. @return void Никакого настоящего входа ЛК. */
function peopleproject_e2e_select(string $path, string $folder): void
{
    peopleproject_e2e_session($folder);
    $alias = substr($path, strlen('/__e2e/student/'));
    if (isset(peopleproject_e2e_students()[$alias])) {
        $_SESSION['peopleproject_e2e_identity'] = $alias;
        header('Location: /events', true, 303);
        return;
    }
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>Локальный E2E</title>' . peopleproject_e2e_banner();
    echo '<main style="font:18px sans-serif;max-width:850px;margin:35px auto"><h1>Тестовый личный кабинет</h1>'
        . '<p>Проверка реального PHP/БД/MVC на вымышленных данных. Это не вход в университетскую систему.</p><ul>';
    foreach (peopleproject_e2e_students() as $key => $student) {
        echo '<li><a href="/__e2e/student/' . $key . '">' . htmlspecialchars($student['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a></li>';
    }
    echo '</ul><p>После отправки заявки из тестовой 1С выберите приглашённого студента и обновите список.</p></main>';
}
