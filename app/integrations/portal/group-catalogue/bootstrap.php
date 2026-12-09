<?php
declare(strict_types=1);

/** Подключает собственные CLI-классы; не читает конфиг/сессию и не открывает БД. */
require_once dirname(__DIR__) . '/source-check/bootstrap.php';
spl_autoload_register(static function (string $class): void {
    $prefix = 'PeopleProject\\Portal\\GroupCatalogue\\';
    if (!str_starts_with($class, $prefix)) return;
    $name = substr($class, strlen($prefix));
    if (!preg_match('/^[A-Za-z][A-Za-z0-9]*$/D', $name)) return;
    $path = __DIR__ . '/' . $name . '.php';
    if (is_file($path)) require_once $path;
});
