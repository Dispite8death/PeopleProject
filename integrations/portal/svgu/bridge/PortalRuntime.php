<?php
declare(strict_types=1);

namespace PeopleProject\Svgu\Bridge;

use Closure;
use RuntimeException;

/** Серверная сборка native-контроллера; путь конфига никогда не берётся из HTTP. */
final class PortalRuntime
{
    private static ?Closure $factory = null;

    /**
     * Устанавливает composition root доверенным кодом загрузки; нужен изолированному тестовому bootstrap.
     * @param ?callable():BridgeKernel $factory null возвращает обычный private-config режим.
     * @return void HTTP не предоставляет операции установки; сессию/БД не открывает.
     */
    public static function installFactory(?callable $factory): void
    {
        self::$factory = $factory === null ? null : Closure::fromCallable($factory);
    }

    /**
     * Создаёт мост из собственного фиксированного config-location.php или явной серверной фабрики.
     * @return BridgeKernel Модуль с выключенным по умолчанию доступом и без произвольного выбора файлов.
     * @throws RuntimeException При отсутствии приватной настройки, PHP 8.5 или защищённого размещения кода.
     */
    public static function kernel(): BridgeKernel
    {
        if (self::$factory !== null) return (self::$factory)();
        return new BridgeKernel(self::configuration());
    }

    /**
     * Общие закрытые пути для собственного browser/service-входа; query/env HTTP не выбирают конфиг.
     * @return array Приватные настройки с выключенными по умолчанию адаптерами; никогда не отдавать в DTO.
     * @throws RuntimeException При незаданном фиксированном config-location, PHP или расположении кода.
     */
    public static function configuration(): array
    {
        if (PHP_VERSION_ID < 80500) throw new RuntimeException('Модулю требуется PHP 8.5.');
        $path = require dirname(__DIR__) . '/config-location.php';
        if (!is_string($path)) throw new RuntimeException('Модуль пока не подключён.');
        $config = ModuleConfig::load($path);
        $root = is_string($config['projectRoot']) ? realpath($config['projectRoot']) : false;
        $public = ModuleConfig::documentRoot($config);
        if ($root === false || $public === null || !is_file($root . '/app/modules/events/autoload.php')) {
            throw new RuntimeException('Укажите отдельный код проекта и HTTP-корень ЛК.');
        }
        ModuleConfig::outsideRoot($root . '/app/modules/events/autoload.php', $public);
        require_once $root . '/app/modules/events/autoload.php';
        return $config;
    }
}
