<?php
declare(strict_types=1);

/** Только изолированный loopback-стенд: исходный index/config/model ЛК никогда не загружаются. */
if (getenv('POKEMON_ONEC_NATIVE_TEST') !== 'synthetic-only'
    || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(404);
    exit;
}
$original = getenv('POKEMON_ONEC_NATIVE_REFERENCE');
$overlay = getenv('POKEMON_ONEC_NATIVE_OVERLAY');
if (!$original || !$overlay) throw new RuntimeException('Private synthetic reference required.');
foreach (['Router', 'Controller', 'View'] as $class) require $original . '/application/core/' . $class . '.php';
spl_autoload_register(static function (string $class) use ($overlay): void {
    if ($class === 'application\\controllers\\OneceventsController') require $overlay . '/application/controllers/OneceventsController.php';
});
chdir($overlay);
session_start(); // Только фальшивая уже-открытая сессия хоста, не доверенный principal и не auth сервиса.
$_SESSION = ['authorized' => true, 'user' => [['guid' => 'forged-not-trusted']], 'sentinel' => 'preserved'];
$before = $_SESSION;
ob_start();
(new application\core\Router())->run();
$body = ob_get_clean();
if ($_SESSION !== $before) throw new RuntimeException('Native service mutated host session.');
echo $body;
