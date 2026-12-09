<?php
declare(strict_types=1);

/** Только loopback-тест установки из ZIP; не production-auth и не общий административный вход. */
if (getenv('POKEMON_DISTRIBUTION_TEST') !== 'synthetic-only'
    || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(404);
    exit;
}
$host = getenv('POKEMON_DISTRIBUTION_HOST');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if (!$host || !($path === '/events' || str_starts_with($path, '/events/service/onec/v1/'))) {
    http_response_code(404);
    exit;
}
require_once $host . '/modules/peopleproject-events/bootstrap.php';
$config = PeopleProject\Svgu\Bridge\PortalRuntime::configuration();
foreach (['Router', 'Controller', 'View'] as $class) require $host . '/application/core/' . $class . '.php';
spl_autoload_register(static function (string $class) use ($host): void {
    $allowed = ['application\\controllers\\EventsController' => 'EventsController',
        'application\\controllers\\OneceventsController' => 'OneceventsController'];
    if (isset($allowed[$class])) require $host . '/application/controllers/' . $allowed[$class] . '.php';
});

/** Синтетический пустой личный список; не открывает БД и не подменяет production gateway. */
final class DistributionFakeGateway implements PeopleProject\Events\Contracts\EventsGateway
{
    /** @return array Пустые персональные приглашения fixture. */
    public function invitations(): array { return []; }
    /** @param string $requestId Не используется. @return array Не раскрывает чужих записей. */
    public function invitation(string $requestId): array { throw new RuntimeException('No fixture invitation.'); }
    /** @param string $invitationId ID. @param array $input Ввод. @param string $operationKey Ключ. @return array Запись fixture запрещена. */
    public function respond(string $invitationId, array $input, string $operationKey): array { throw new RuntimeException('Fixture is read-only.'); }
}

PeopleProject\Svgu\Bridge\PortalRuntime::installFactory(static fn(): PeopleProject\Svgu\Bridge\BridgeKernel =>
    new PeopleProject\Svgu\Bridge\BridgeKernel($config, new DistributionFakeGateway()));
session_name('distribution_fixture');
session_start();
$_SESSION = ['fixture-marker' => true, 'user' => [['name' => 'Тест', 'surname' => 'Синтетический',
    'email' => 'fixture@example.invalid', 'is_aspirant' => '0']]];
$before = $_SESSION;
chdir($host);
ob_start();
(new application\core\Router())->run();
$body = ob_get_clean();
if (array_diff_key($_SESSION, ['peopleproject_events' => true]) !== $before
    || class_exists('application\\lib\\Db', false) || class_exists('application\\core\\Model', false)) {
    throw new RuntimeException('Distribution fixture crossed original host boundary.');
}
echo $body;
