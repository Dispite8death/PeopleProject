<?php
declare(strict_types=1);

namespace PeopleProject\Svgu\Bridge;

use PeopleProject\Events\Contracts\EventsGateway;
use PeopleProject\Events\Contracts\HostContext;
use PeopleProject\Events\Infrastructure\WorkspaceGateway;
use PDO;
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
        $db = self::openDatabase($config);
        return new WorkspaceGateway($db, $host);
    }

    /**
     * Загружает только наше доменное ядро по явному приватному конфигу; PDO/сессию не открывает.
     * @param array $config Проверенные projectRoot/documentRoot/appConfigFile и серверный POKEMON_CONFIG.
     * @return array Приватные настройки домена; не передавать браузеру или в журнал.
     * @throws RuntimeException При коллизии функций/классов/конфига; timezone движка всегда восстанавливается.
     */
    public static function loadDomain(array $config): array
    {
        $root = self::configurationPaths($config);
        self::assertCompatible($root);
        return self::preserveTimezone(static function () use ($root, $config): array {
            require_once $root . '/app/database.php';
            require_once $root . '/app/backend/service.php';
            require_once $root . '/app/integrations/onec/teacher.php';
            $expected = \configuration_validate(\configuration_read($config['appConfigFile']));
            if (\app_config() !== $expected) throw new RuntimeException('Доменный конфиг не согласован с мостом.');
            return $expected;
        });
    }

    /**
     * Общее отдельное соединение БД событий для браузерного модуля и сервисного 1С-входа.
     * @param array $config Только серверные приватные пути. @return PDO Прежняя настроенная native-PDO БД событий.
     * @throws \Throwable При неверном конфиге/БД; не читает HTTP identity и не берёт БД оригинального движка.
     */
    public static function openDatabase(array $config): PDO
    {
        self::loadDomain($config);
        return self::preserveTimezone(static fn(): PDO => \database());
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
