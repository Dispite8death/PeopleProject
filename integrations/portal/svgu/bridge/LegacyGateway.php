<?php
declare(strict_types=1);

namespace PeopleProject\Svgu\Bridge;

use PeopleProject\Events\Contracts\EventsGateway;
use PeopleProject\Events\Contracts\HostContext;
use PeopleProject\Events\Infrastructure\WorkspaceGateway;
use ReflectionFunction;
use ReflectionClass;
use RuntimeException;

/** Явный переход к прежнему доменному ядру: БД мероприятий и users mapping остаются отдельными от ЛК. */
final class LegacyGateway
{
    /**
     * Лениво создаёт PDO только после подтверждения личности/прав родным мостом.
     * @param array<string,mixed> $config Проверенный приватный конфиг с projectRoot/appConfigFile/documentRoot.
     * @param HostContext $host Явный адаптер внутреннего users.id; внешний guid автоматически не привязывается.
     * @return EventsGateway Прежняя проверенная бизнес-логика с локальной users/user_roles проекцией.
     * @throws RuntimeException При отсутствии явного серверного POKEMON_CONFIG, коллизии или небезопасном пути.
     * Открывает только БД мероприятий; не выполняет миграций, SMTP/MAX или подключения к вузовским источникам.
     */
    public static function create(array $config, HostContext $host): EventsGateway
    {
        $root = self::configurationPaths($config);
        self::assertCompatible($root);
        return self::preserveTimezone(static function () use ($root, $config, $host): EventsGateway {
            require_once $root . '/app/database.php';
            require_once $root . '/app/backend/service.php';
            $expected = \configuration_validate(\configuration_read($config['appConfigFile']));
            if (\app_config() !== $expected) throw new RuntimeException('Доменный конфиг не согласован с мостом.');
            $db = \database();
            return new WorkspaceGateway($db, $host);
        });
    }

    /**
     * Проверяет явные приватные пути и совпадение серверного окружения, не меняя его из HTTP.
     * @param array<string,mixed> $config Параметры оператора; null не означает fallback.
     * @return string Проверенный корень отдельного проекта.
     * @throws RuntimeException При отсутствии/несовпадении конфигов или HTTP-публичном размещении.
     */
    private static function configurationPaths(array $config): string
    {
        $root = is_string($config['projectRoot']) ? realpath($config['projectRoot']) : false;
        $file = is_string($config['appConfigFile']) ? realpath($config['appConfigFile']) : false;
        $public = ModuleConfig::documentRoot($config);
        $env = getenv('POKEMON_CONFIG');
        if ($root === false || $file === false || $public === null || !is_string($env)
            || realpath($env) !== $file || !is_file($root . '/app/database.php')) {
            throw new RuntimeException('Настройте явный приватный доменный конфиг и серверное окружение.');
        }
        ModuleConfig::outsideRoot($file, $public);
        ModuleConfig::outsideRoot($root . '/app/database.php', $public);
        return $root;
    }

    /**
     * Не допускает незаметной подмены одноимённых глобальных функций движка прежними helpers.
     * @param string $root Явный корень ПОКЕМОН. @return void Только Reflection уже загруженных функций.
     * @throws RuntimeException При коллизии функции из чужого файла; исходники хоста не изменяются.
     */
    private static function assertCompatible(string $root): void
    {
        $symbols = LegacySymbols::scan($root . '/app');
        foreach ($symbols['functions'] as $name) {
            if (!function_exists($name)) continue;
            $file = (new ReflectionFunction($name))->getFileName();
            if (!is_string($file) || !str_starts_with(realpath($file) ?: '', $root . '/app/')) {
                throw new RuntimeException('Обнаружена несовместимая глобальная функция движка.');
            }
        }
        foreach ($symbols['classes'] as $name) {
            if (!class_exists($name, false) && !interface_exists($name, false) && !trait_exists($name, false)) continue;
            $file = (new ReflectionClass($name))->getFileName();
            if (!is_string($file) || !str_starts_with(realpath($file) ?: '', $root . '/app/')) {
                throw new RuntimeException('Обнаружен несовместимый класс движка.');
            }
        }
    }

    /**
     * Сохраняет часовой пояс хоста вокруг legacy-bootstrap и доменной сборки, включая исключения.
     * @param callable():mixed $operation Серверная операция; браузер callback не задаёт.
     * @return mixed Результат операции. @throws \Throwable Повторно передаёт исходное исключение после восстановления.
     */
    public static function preserveTimezone(callable $operation): mixed
    {
        $zone = date_default_timezone_get();
        try {
            return $operation();
        } finally {
            date_default_timezone_set($zone);
        }
    }
}
