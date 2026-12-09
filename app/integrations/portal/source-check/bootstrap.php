<?php
declare(strict_types=1);

/** Подключает только собственные классы проверки и MVC-модуля; сессию, конфиги и БД не открывает. */
require_once dirname(__DIR__, 3) . '/modules/events/autoload.php';
require_once dirname(__DIR__, 4) . '/integrations/portal/svgu/bridge/ModuleConfig.php';
spl_autoload_register(static function (string $class): void {
    $prefix = 'PeopleProject\\Portal\\SourceCheck\\';
    if (!str_starts_with($class, $prefix)) return;
    $name = substr($class, strlen($prefix));
    if (!preg_match('/^[A-Za-z][A-Za-z0-9]*$/D', $name)) return;
    $file = __DIR__ . '/' . $name . '.php';
    if (is_file($file)) require_once $file;
});
