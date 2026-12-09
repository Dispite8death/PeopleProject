<?php
declare(strict_types=1);
namespace PeopleProject\Portal\GroupCatalogue;
use PeopleProject\Portal\SourceCheck\PrivateSettings;
use PeopleProject\Events\Infrastructure\SourceSettings\SourceConfig;
use PeopleProject\Svgu\Bridge\ModuleConfig;

/** Подключает именно appConfigFile, не default-конфиг и не БД чужого движка. */
final class Destination
{
    /**
     * @param array $config Серверный модуль с явным appConfigFile/documentRoot.
     * @param array $options Проверенный provider. @param ?callable $connector Только тестовый PDO.
     * @return array{pdo:\PDO,fingerprint:string} Собственная БД; реквизиты наружу не выходят.
     * @throws Failure При конфиге/несовпадающем groupProvider. Не запускает миграции/legacy bootstrap.
     */
    public static function open(array $config, array $options, ?callable $connector = null): array
    {
        $path = $config['appConfigFile'] ?? null;
        if (!is_string($path)) throw new Failure('APP_CONFIG_REQUIRED', 'Для preview/apply нужен явный закрытый appConfigFile.');
        PrivateSettings::privateFile($path);
        ModuleConfig::outsideRoot($path, $options['documentRoot']);
        $value = json_decode((string)file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        if (($value['integrations']['onec']['groupProvider'] ?? null) !== $options['groupProvider']) {
            throw new Failure('GROUP_PROVIDER_MISMATCH', 'sourceGroups.groupProvider должен совпадать с integrations.onec.groupProvider целевого приложения.');
        }
        $db = self::database($value['database'] ?? null);
        $pdo = $connector === null ? self::native($db) : $connector($db);
        $fingerprint = hash('sha256', json_encode([$db['host'], $db['port'], $db['name']], JSON_THROW_ON_ERROR));
        return ['pdo' => $pdo, 'fingerprint' => $fingerprint];
    }

    /** @param mixed $raw Закрытый database раздел. @return array Фиксированные native PDO параметры. @throws Failure При DSN-разделителях/типах/null. */
    private static function database(mixed $raw): array
    {
        if (!is_array($raw)) throw new Failure('APP_CONFIG_INVALID', 'Неверная целевая конфигурация БД.');
        foreach (['host', 'name', 'user', 'password'] as $key) {
            if (!is_string($raw[$key] ?? null) || str_contains($raw[$key], "\0")) throw new Failure('APP_CONFIG_INVALID', 'Неверная целевая конфигурация БД.');
        }
        if (!SourceConfig::validHost($raw['host']) || !preg_match('/^[A-Za-z0-9_$-]{1,64}$/D', $raw['name'])
            || $raw['user'] === '' || !is_int($raw['port'] ?? null) || $raw['port'] < 1 || $raw['port'] > 65535) {
            throw new Failure('APP_CONFIG_INVALID', 'Неверная целевая конфигурация БД.');
        }
        return array_intersect_key($raw, array_flip(['host', 'port', 'name', 'user', 'password']));
    }

    /** @param array $db Проверенные приватные реквизиты. @return \PDO Нативное соединение UTC/READ COMMITTED; источники не меняет. */
    private static function native(array $db): \PDO
    {
        $pdo = new \PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], $db['port'], $db['name']), $db['user'], $db['password'],
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
             \PDO::ATTR_EMULATE_PREPARES => false, \PDO::ATTR_TIMEOUT => 3, \Pdo\Mysql::ATTR_MULTI_STATEMENTS => false]);
        $pdo->exec("SET time_zone='+00:00'");
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        return $pdo;
    }
}
