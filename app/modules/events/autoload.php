<?php
declare(strict_types=1);

/**
 * Подключает только классы PeopleProject\Events из собственного каталога.
 * Не загружает конфиги/сессию/БД и не регистрирует реальные маршруты или меню ЛК.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'PeopleProject\\Events\\';
    if (!str_starts_with($class, $prefix)) return;
    $relative = substr($class, strlen($prefix));
    if (!preg_match('/^[A-Za-z0-9_\\\\]+$/D', $relative)) return;
    $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) require_once $file;
});
