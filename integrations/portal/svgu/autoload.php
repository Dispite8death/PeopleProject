<?php
declare(strict_types=1);

/** Собственный namespace моста; не выполняет код движка, не создаёт сессию или БД. */
spl_autoload_register(static function (string $class): void {
    $prefix = 'PeopleProject\\Svgu\\Bridge\\';
    if (!str_starts_with($class, $prefix)) return;
    $name = substr($class, strlen($prefix));
    if (!preg_match('/^[A-Za-z][A-Za-z0-9]*$/D', $name)) return;
    $path = __DIR__ . '/bridge/' . $name . '.php';
    if (is_file($path)) require_once $path;
});
