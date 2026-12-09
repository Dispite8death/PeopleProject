<?php
declare(strict_types=1);

/** Проверяет реальную сборку native bridge → legacy core только на выделенной синтетической БД. */
require dirname(__DIR__) . '/app/modules/events/autoload.php';
require dirname(__DIR__) . '/integrations/portal/svgu/autoload.php';

use PeopleProject\Events\Http\Request;
use PeopleProject\Svgu\Bridge\BridgeKernel;
use PeopleProject\Svgu\Bridge\LegacyGateway;
use PeopleProject\Svgu\Bridge\ModuleConfig;
use PeopleProject\Svgu\Bridge\SessionCsrf;
use PeopleProject\Svgu\Bridge\TrustedHost;

$path = getenv('POKEMON_CONFIG');
$raw = is_string($path) && $path !== '' ? json_decode(file_get_contents($path), true, 64, JSON_THROW_ON_ERROR) : null;
if (PHP_SAPI !== 'cli' || !is_array($raw) || !str_ends_with($raw['database']['name'], '_test')
    || $raw['database']['host'] !== '127.0.0.1' || $raw['database']['port'] !== 13327
    || ($raw['mail']['enabled'] ?? false) || ($raw['max']['enabled'] ?? false)) {
    throw new RuntimeException('Use only the explicit local SDO *_test configuration, with delivery disabled.');
}
$checks = 0;
/** @param bool $ok Проверенный факт. @param string $message Причина сбоя, без реквизитов. @return void Учитывает проверку. */
function svgu_legacy_check(bool $ok, string $message): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    $checks++;
}

$temp = sys_get_temp_dir() . '/svgu-legacy-' . bin2hex(random_bytes(5));
mkdir($temp, 0700);
mkdir($temp . '/public', 0700);
session_save_path($temp);
session_start();
$_SESSION = ['host-marker' => ['preserve' => true], 'user_id' => 'outsider'];
$state = (object)['id' => 'student', 'active' => true];
$config = ModuleConfig::normalize([
    'enabled' => true, 'projectRoot' => dirname(__DIR__), 'documentRoot' => $temp . '/public',
    'appConfigFile' => realpath($path),
    'trustedIdentityResolver' => static fn(): array => ['id' => $state->id, 'roles' => ['student'], 'active' => $state->active],
    'permissionResolver' => static fn(string $permission, array $viewer): bool => $permission === 'events.view',
]);
$originalZone = date_default_timezone_get();
date_default_timezone_set('Pacific/Honolulu');
$gateway = LegacyGateway::create($config, new TrustedHost($config, new SessionCsrf()));
svgu_legacy_check(date_default_timezone_get() === 'Pacific/Honolulu', 'Positive core bootstrap must restore host timezone.');
require __DIR__ . '/events-module/helpers.php';
events_seed(database());
$kernel = new BridgeKernel($config);
$json = ['Accept' => 'application/json'];
$list = $kernel->handle('/events', new Request('GET'));
svgu_legacy_check($list->status === 200 && str_contains($list->body, '/events/requests/event-one'), 'Real legacy PDO lookup must list own invitation.');
$teacherName = row(database(), 'SELECT name FROM users WHERE id=?', ['teacher'])['name'];
svgu_legacy_check(str_contains($list->body, htmlspecialchars($teacherName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')), 'Invited student sees author display name from local profile.');
$studentModel = new \PeopleProject\Events\Models\EventsModel($gateway);
$card = $studentModel->detail('event-one');
svgu_legacy_check($card['request']['authorName'] === $teacherName, 'Personal DTO includes exact author name.');
svgu_legacy_check(!isset($card['request']['authorId']) && !isset($card['request']['instructorExternalId'])
    && !isset($card['request']['email']), 'Personal DTO excludes internal author ID, platform UUID and contact.');
svgu_legacy_check(!str_contains($list->body, 'event-private'), 'Real legacy list excludes uninvited event.');
$private = $kernel->handle('/events/requests/event-private', new Request('GET', [], [], $json));
svgu_legacy_check($private->status === 404, 'Real legacy detail hides uninvited event.');
$token = $_SESSION['peopleproject_events']['csrf'];
$target = '/events/invitations/invite-one/respond';
$input = ['action' => 'accept', '_csrf' => $token, 'operationKey' => 'svgu-legacy-accept-001'];
$accepted = $kernel->handle($target, new Request('POST', $input, [], $json));
svgu_legacy_check($accepted->status === 200 && row(database(), 'SELECT response FROM invitations WHERE id=?', ['invite-one'])['response'] === 'accepted', 'Bridge must reach real transactional accept command.');
$repeat = $kernel->handle($target, new Request('POST', $input, [], $json));
svgu_legacy_check($repeat->status === 200 && (int)row(database(), 'SELECT COUNT(*) n FROM idempotency_results')['n'] === 1, 'Repeated bridge POST must reuse one result.');
$state->active = false;
$revoked = $kernel->handle($target, new Request('POST', $input, [], $json));
svgu_legacy_check($revoked->status === 401, 'Fresh resolver revocation must block a repeated command.');
svgu_legacy_check($_SESSION['host-marker'] === ['preserve' => true] && $_SESSION['user_id'] === 'outsider', 'Real core must preserve host session identity keys.');
svgu_legacy_check((int)row(database(), 'SELECT COUNT(*) n FROM email_outbox')['n'] === 0
    && (int)row(database(), 'SELECT COUNT(*) n FROM max_outbox')['n'] === 0, 'Disabled delivery creates no external jobs.');
date_default_timezone_set($originalZone);
session_write_close();
foreach (glob($temp . '/sess_*') as $file) unlink($file);
rmdir($temp . '/public');
rmdir($temp);
echo "PASS: $checks native bridge/legacy PDO checks (synthetic *_test, no external delivery)\n";
