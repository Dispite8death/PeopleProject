<?php
declare(strict_types=1);

/**
 * Настоящие Router/View/Controller читаются из приватного original; index, config/db, vendor и Model не исполняются.
 * Личность полностью СИНТЕТИЧЕСКАЯ из callback теста; это не пример производственной авторизации через session.
 */
require dirname(__DIR__) . '/app/modules/events/autoload.php';
require dirname(__DIR__) . '/integrations/portal/svgu/autoload.php';
require __DIR__ . '/svgu-portal/fixtures.php';
require __DIR__ . '/svgu-portal/native-helpers.php';

use PeopleProject\Svgu\Bridge\BridgeKernel;
use PeopleProject\Svgu\Bridge\PortalRuntime;

$checks = 0;
$project = dirname(__DIR__);
$original = $argv[1] ?? $project . '/.local/svgu-host/original';
$manifest = $argv[2] ?? dirname($original) . '/original-manifest.json';
if (!is_dir($original) || !is_file($manifest)) {
    fwrite(STDERR, "SKIP: private read-only host reference and SHA manifest are required; no download or fallback.\n");
    exit(77);
}
$count = svgu_verify_original($original, $manifest);
$temp = sys_get_temp_dir() . '/svgu-native-' . bin2hex(random_bytes(6));
mkdir($temp, 0700);
session_save_path($temp);
session_start();
$_SESSION = ['authorized' => true, 'zachetka' => 'synthetic-only', 'host-preserved' => ['test' => true],
    'user' => [['guid' => 'synthetic-guid-not-trusted', 'name' => 'Тест', 'surname' => 'Синтетический',
        'email' => 'synthetic@example.invalid', 'is_aspirant' => '0']]];
$hostKeys = $_SESSION;
$overlay = $temp . '/host';
svgu_copy_own($project . '/integrations/portal/svgu/application', $overlay . '/application');
svgu_copy_own($project . '/integrations/portal/svgu/bridge', $overlay . '/modules/peopleproject-events/bridge');
foreach (['autoload.php', 'bootstrap.php', 'config-location.php'] as $file) {
    copy($project . '/integrations/portal/svgu/' . $file, $overlay . '/modules/peopleproject-events/' . $file);
}
mkdir($overlay . '/application/views/layouts', 0700);
symlink($original . '/application/views/layouts/default.php', $overlay . '/application/views/layouts/default.php');
foreach (['Router', 'Controller', 'View'] as $class) require $original . '/application/core/' . $class . '.php';
spl_autoload_register(static function (string $class) use ($overlay): void {
    if ($class === 'application\\controllers\\EventsController') require $overlay . '/application/controllers/EventsController.php';
});
$oldCwd = getcwd();
chdir($overlay);
$gateway = new SvguFakeGateway();
$state = (object)['id' => 'mapped-native-student'];
$config = svgu_test_config($state);
$config['layoutReadyResolver'] = static fn(): bool => true; // Только подготовленный синтетический профиль теста.
$config['assets'] = ['style' => '/assets/css/portal-events.css', 'script' => '/modules/peopleproject-events/public/mount.js'];
$kernel = new BridgeKernel($config, $gateway);
PortalRuntime::installFactory(static fn(): BridgeKernel => $kernel);

[$status, $html] = svgu_native_request('/events?from=rating&configFile=/tmp/wrong');
svgu_check($status === 200 && str_contains($html, '<!DOCTYPE html>') && str_contains($html, 'data-events-module'), 'Real Router and native View render own partial in unchanged host layout.');
svgu_check(str_contains($html, '/rating') && str_contains($html, 'synthetic@example.invalid'), 'Original host shell is reused with synthetic-only profile.');
svgu_check(str_contains($html, 'portal-events.css') && str_contains($html, '/public/mount.js'), 'Only declared own assets are attached inside module partial.');
svgu_check(!str_contains($html, '<script>synthetic-title') && str_contains($html, '&lt;script&gt;'), 'Native layout receives escaped module content.');
svgu_check(array_diff_key($_SESSION, ['peopleproject_events' => true]) === $hostKeys, 'Native render preserves every pre-existing host session key.');
$token = $_SESSION['peopleproject_events']['csrf'];
[$status, $html] = svgu_native_request('/events/requests/own-event?requestId=foreign-event');
svgu_check($status === 200 && str_contains($html, '/events/invitations/own-invite/respond'), 'Real raw-URI router accepts query on lowercase-capture route.');
[$status, $body] = svgu_native_request('/events/requests/foreign-event', 'GET', [], 'application/json');
svgu_check($status === 404 && json_decode($body, true)['error']['code'] === 'NOT_FOUND', 'Foreign event direct URL stays private through native controller.');
[$status, $body] = svgu_native_request('/events', 'POST', [], 'application/json');
svgu_check($status === 405 && $gateway->writes === 0, 'Native route method guard blocks wrong verb.');
$input = ['action' => 'accept', '_csrf' => 'invalid', 'operationKey' => 'synthetic-native-key'];
[$status, $body] = svgu_native_request('/events/invitations/own-invite/respond?guid=other', 'POST', $input, 'application/json');
svgu_check($status === 403 && $gateway->writes === 0, 'Native controller rejects wrong CSRF before fake-domain command.');
$input['_csrf'] = $token;
[$status, $body] = svgu_native_request('/events/invitations/own-invite/respond', 'POST', $input, 'application/json');
svgu_check($status === 200 && $gateway->writes === 1 && json_decode($body, true)['redirect'] === '/events/requests/own-event', 'Native callback posts to independent domain and returns structured response.');
[$status] = svgu_native_request('/events/invitations/own-invite/respond', 'POST', $input);
svgu_check($status === 303, 'Native no-JavaScript form uses POST/redirect/GET.');
$noLayout = $config;
unset($noLayout['layoutReadyResolver']);
PortalRuntime::installFactory(static fn(): BridgeKernel => new BridgeKernel($noLayout, $gateway));
[$status, $body] = svgu_native_request('/events');
svgu_check($status === 503 && !str_contains($body, 'data-events-module') && !str_contains($body, 'synthetic@example.invalid'), 'Missing layout-ready callback exposes neither native layout nor successful partial.');
$noLayout['layoutReadyResolver'] = static fn(): bool => false;
PortalRuntime::installFactory(static fn(): BridgeKernel => new BridgeKernel($noLayout, $gateway));
[$status, $body] = svgu_native_request('/events');
svgu_check($status === 503 && !str_contains($body, 'data-events-module') && !str_contains($body, 'synthetic@example.invalid'), 'Explicit unready layout fails closed without filling host session.');
[$status, $body] = svgu_native_request('/events/invitations/own-invite/respond', 'POST', $input, 'application/json');
svgu_check($status === 200 && json_decode($body, true)['ok'] === true, 'JSON response does not require host layout readiness.');
[$status] = svgu_native_request('/events/invitations/own-invite/respond', 'POST', $input);
svgu_check($status === 303, 'Redirect response does not require host layout readiness.');
svgu_check(array_diff_key($_SESSION, ['peopleproject_events' => true]) === $hostKeys, 'Layout readiness checks do not mutate host identity/profile keys.');
PortalRuntime::installFactory(static fn(): BridgeKernel => new BridgeKernel(['enabled' => true], $gateway));
[$status, $body] = svgu_native_request('/events', 'GET', [], 'application/json');
svgu_check($status === 401 && !str_contains($body, 'synthetic-guid'), 'Generic host authorized/user/guid session cannot grant module access.');
PortalRuntime::installFactory(null);
[$status, $body] = svgu_native_request('/events?configFile=/tmp/pretend-enabled.php', 'GET', [], 'application/json');
svgu_check($status === 503 && !str_contains($body, '/tmp'), 'HTTP query cannot select private config or enable shipped bridge.');
foreach (['/events/admin/source', '/events/admin/source/test', '/events/config-location.php'] as $path) {
    $_SERVER['REQUEST_URI'] = $path;
    svgu_check(!(new application\core\Router())->match(), 'Native administrative/config route is not registered: ' . $path);
}
svgu_check(!class_exists('application\\lib\\Db', false) && !class_exists('application\\core\\Model', false)
    && !class_exists('WorkspaceService', false), 'Native controller never auto-loads host Model/Db or legacy runtime in synthetic tests.');
svgu_check(svgu_verify_original($original, $manifest) === $count, 'All original engine SHA values remain unchanged after native tests.');
chdir($oldCwd);
session_write_close();
svgu_remove_fixture($temp);
echo "PASS: $checks native SVGU checks, $count unchanged original files (no university DB/config/index execution)\n";
