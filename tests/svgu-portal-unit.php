<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/modules/events/autoload.php';
require dirname(__DIR__) . '/integrations/portal/svgu/autoload.php';
require __DIR__ . '/svgu-portal/fixtures.php';

use PeopleProject\Events\Http\Request;
use PeopleProject\Svgu\Bridge\BridgeKernel;
use PeopleProject\Svgu\Bridge\HttpInput;
use PeopleProject\Svgu\Bridge\LegacyGateway;
use PeopleProject\Svgu\Bridge\LegacySymbols;
use PeopleProject\Svgu\Bridge\ModuleConfig;
use PeopleProject\Svgu\Bridge\PortalRuntime;
use PeopleProject\Svgu\Bridge\SessionCsrf;
use PeopleProject\Svgu\Bridge\TrustedHost;

$checks = 0;
$temp = sys_get_temp_dir() . '/svgu-unit-' . bin2hex(random_bytes(6));
mkdir($temp, 0700);
mkdir($temp . '/public', 0700);
session_save_path($temp);
session_start();
$_SESSION = ['authorized' => true, 'zachetka' => 'synthetic-only', 'user' => [['guid' => 'forged-guid', 'admin' => true]],
    'events' => ['host-owned-key' => true], 'host-marker' => ['preserved' => true]];
$original = $_SESSION;
$gateway = new SvguFakeGateway();
$json = ['Accept' => 'application/json'];
$state = (object)['id' => 'mapped-student-a'];
$config = svgu_test_config($state);
$kernel = new BridgeKernel($config, $gateway);
svgu_check(!$kernel->layoutReady(), 'Missing readiness callback cannot enable host layout.');
$badReadiness = $config + ['layoutReadyResolver' => static fn(): string => 'true'];
svgu_check(!(new BridgeKernel($badReadiness, $gateway))->layoutReady(), 'Truthy non-boolean readiness does not enable layout.');
$deny = new BridgeKernel(['enabled' => true], $gateway);
svgu_check($deny->handle('/events', new Request('GET', [], [], $json))->status === 401, 'Auth-like session without trusted callback must not grant access.');
svgu_check($_SESSION === $original, 'Denied identity must not mutate any session keys.');
foreach ([['id' => '', 'roles' => ['student'], 'active' => true],
    ['id' => 'mapped', 'roles' => ['student'], 'active' => false],
    ['id' => 'mapped', 'roles' => ['key' => 'student'], 'active' => true],
    ['id' => 'mapped', 'roles' => ['student'], 'active' => true, 'directoryEnabled' => null]] as $invalid) {
    $invalidConfig = $config;
    $invalidConfig['trustedIdentityResolver'] = static fn(): array => $invalid;
    svgu_check((new BridgeKernel($invalidConfig, $gateway))->handle('/events', new Request('GET'))->status === 401,
        'Malformed/inactive projection is rejected before model access.');
}
$disabled = new BridgeKernel(['trustedIdentityResolver' => static function (): never { throw new RuntimeException('must not run'); }], $gateway);
svgu_check($disabled->handle('/events', new Request('GET'))->status === 503, 'Disabled module never executes identity callback.');
$noPermission = new BridgeKernel(['enabled' => true, 'trustedIdentityResolver' => $config['trustedIdentityResolver']], $gateway);
svgu_check($noPermission->handle('/events', new Request('GET'))->status === 403, 'Missing explicit permission is default-deny.');
$list = $kernel->handle('/events?guid=other&configFile=/tmp/untrusted', new Request('GET'));
svgu_check($list->status === 200 && str_contains($list->body, '/events/requests/own-event'), 'Query does not alter identity, configuration or module path.');
svgu_check(str_contains($list->body, '&lt;script&gt;') && !str_contains($list->body, '<script>synthetic'), 'Titles are escaped by real module renderer.');
svgu_check(!str_contains($list->body, 'do-not-show-'), 'Private identity/group fields are removed from DTO output.');
svgu_check(array_diff_key($_SESSION, ['peopleproject_events' => true]) === $original, 'Only own session.peopleproject_events namespace may be modified.');
$token = $_SESSION['peopleproject_events']['csrf'];
svgu_check(strlen($token) === 64 && $token === (new SessionCsrf())->token($state->id), 'CSRF is random, session-bound and stable for one principal.');
svgu_check($kernel->handle('/events/requests/foreign-event', new Request('GET'))->status === 404, 'Foreign event remains hidden behind personal invitation policy.');
$detail = $kernel->handle('/events/requests/own-event?requestId=foreign-event', new Request('GET', [], ['requestId' => 'foreign-event']));
svgu_check($detail->status === 200 && str_contains($detail->body, '/events/invitations/own-invite/respond'), 'Matched path replaces forged params/query IDs.');
$input = ['action' => 'accept', '_csrf' => 'wrong', 'operationKey' => 'synthetic-key'];
$target = '/events/invitations/own-invite/respond';
svgu_check($kernel->handle($target, new Request('POST', $input, [], $json))->status === 403 && $gateway->writes === 0, 'Bad CSRF never reaches domain mutation.');
$input['_csrf'] = $token;
$answer = $kernel->handle($target, new Request('POST', $input, [], $json));
svgu_check($answer->status === 200 && $gateway->writes === 1 && $gateway->lastInput === ['action' => 'accept'], 'Valid CSRF passes only domain action to gateway.');
$input['userId'] = 'forged';
svgu_check($kernel->handle($target, new Request('POST', $input, [], $json))->status === 422 && $gateway->writes === 1, 'Form identity injection is rejected, not mapped.');
unset($input['userId']);
$state->id = 'mapped-student-b';
$kernel->handle('/events', new Request('GET'));
svgu_check($_SESSION['peopleproject_events']['csrf'] !== $token, 'Changing trusted principal rotates own CSRF token.');
svgu_check($kernel->handle($target, new Request('POST', $input, [], $json))->status === 403, 'Token from previous principal is invalid.');
foreach (['/events/admin/source', '/events/admin/source/test', '/events/config-location.php', '/events/requests/..%2fadmin'] as $path) {
    svgu_check($kernel->handle($path, new Request('GET'))->status === 404, 'No administrative/config/traversal endpoint: ' . $path);
}
$wrong = $deny->handle('/events', new Request('POST', [], [], $json));
svgu_check($wrong->status === 405 && $wrong->headers['Allow'] === 'GET', 'Method guard works before identity/DB creation.');
svgu_check($kernel->handle($target, new Request('GET'))->status === 405, 'Reply endpoint requires POST.');
$host = new TrustedHost($config, new SessionCsrf());
svgu_check(!$host->hasPermission('events.manageSettings') && !$host->hasPermission('unknown'), 'Unknown/admin permissions never become web capabilities.');
$parsed = HttpInput::request(['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json'], [], '{"action":"decline"}');
svgu_check($parsed->input === ['action' => 'decline'], 'JSON object is parsed without adding query or identity.');
foreach (['[]', 'null', '{broken'] as $raw) svgu_reject(fn() => HttpInput::request(['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json'], [], $raw), 'Invalid JSON object rejected.');
svgu_reject(fn() => HttpInput::request(['REQUEST_METHOD' => 'POST'], [], str_repeat('a', 65537)), 'Body size is bounded.');
svgu_reject(fn() => HttpInput::path('//foreign.example/events'), 'Protocol-relative URI is rejected.');
svgu_reject(fn() => ModuleConfig::load('relative/config.php'), 'Config cannot be a relative HTTP-selected path.');
svgu_reject(fn() => ModuleConfig::load('https://invalid.example/config.php'), 'Config cannot be fetched from a URL.');
file_put_contents($temp . '/config.php', '<?php return ["enabled"=>false,"documentRoot"=>' . var_export($temp . '/public', true) . '];');
svgu_check(ModuleConfig::load($temp . '/config.php')['enabled'] === false, 'Explicit private config loads disabled.');
copy($temp . '/config.php', $temp . '/public/config.php');
svgu_reject(fn() => ModuleConfig::load($temp . '/public/config.php'), 'Config inside real documentRoot is rejected.');
symlink($temp . '/public/config.php', $temp . '/public-link.php');
svgu_reject(fn() => ModuleConfig::load($temp . '/public-link.php'), 'Symlink cannot hide a public config.');
PortalRuntime::installFactory(null);
svgu_reject(fn() => PortalRuntime::kernel(), 'Shipped config-location=null cannot silently bootstrap production.');
$oldEnv = getenv('POKEMON_CONFIG');
putenv('POKEMON_CONFIG');
$legacyConfig = ModuleConfig::normalize($config + ['projectRoot' => dirname(__DIR__), 'appConfigFile' => $temp . '/config.php', 'documentRoot' => $temp . '/public']);
svgu_reject(fn() => LegacyGateway::create($legacyConfig, $host), 'Legacy runtime rejects missing explicit POKEMON_CONFIG before loading domain bootstrap.');
svgu_check(!function_exists('app_config') && !class_exists('WorkspaceService', false), 'Synthetic tests do not load legacy globals or database.');
putenv('POKEMON_CONFIG=' . $temp . '/config.php');
eval('class ApiProblem {}');
svgu_reject(fn() => LegacyGateway::create($legacyConfig, $host), 'Foreign ApiProblem class collision is rejected before DB/bootstrap.');
svgu_check(!class_exists('WorkspaceService', false), 'Class collision refusal does not load domain services.');
eval('function app_config(): array { return []; }');
svgu_reject(fn() => LegacyGateway::create($legacyConfig, $host), 'Foreign app_config collision is rejected before DB/bootstrap.');
svgu_check(!class_exists('WorkspaceService', false), 'Collision refusal does not load domain services.');
$zone = date_default_timezone_get();
$value = LegacyGateway::preserveTimezone(static function (): string {
    date_default_timezone_set('Pacific/Honolulu');
    return 'synthetic-result';
});
svgu_check($value === 'synthetic-result' && date_default_timezone_get() === $zone, 'Legacy bootstrap timezone is restored after success.');
svgu_reject(static fn() => LegacyGateway::preserveTimezone(static function (): never {
    date_default_timezone_set('Pacific/Honolulu');
    throw new RuntimeException('synthetic-bootstrap-failure');
}), 'Legacy bootstrap exception is propagated.');
svgu_check(date_default_timezone_get() === $zone, 'Legacy bootstrap timezone is restored after exception.');
file_put_contents($temp . '/symbols.php', <<<'PHP'
<?php
namespace Synthetic\Probe;
    function &indented_function() { static $v; return $v; }
class Probe { public function method_not_global() { $x = "{$v}"; } }
$x = new class { public function anonymous_method() {} };
$constant = Probe::class;
trait ProbeTrait {}
interface ProbeInterface {}
enum ProbeEnum {}
PHP);
$symbols = LegacySymbols::scan($temp);
svgu_check(in_array('Synthetic\\Probe\\indented_function', $symbols['functions'], true)
    && count($symbols['functions']) === 1, 'Token scanner finds indented namespaced function, excluding methods/closures.');
svgu_check(count($symbols['classes']) === 4 && in_array('Synthetic\\Probe\\ProbeEnum', $symbols['classes'], true), 'Token scanner handles classes/traits/interfaces/enums, excluding ::class and anonymous class.');
$oldEnv === false ? putenv('POKEMON_CONFIG') : putenv('POKEMON_CONFIG=' . $oldEnv);
session_write_close();
svgu_reject(fn() => (new SessionCsrf())->token('synthetic-no-session'), 'Missing host session is rejected instead of opening another session.');
svgu_check(session_status() === PHP_SESSION_NONE, 'Bridge never starts a replacement session.');
foreach (glob($temp . '/public/*') as $file) unlink($file);
foreach (glob($temp . '/*') as $file) if (!is_dir($file)) unlink($file);
rmdir($temp . '/public');
rmdir($temp);
echo "PASS: $checks SVGU bridge unit checks (synthetic identity/gateway, no DB/network)\n";
