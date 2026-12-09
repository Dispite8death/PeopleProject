<?php
declare(strict_types=1);
namespace PeopleProject\Documentation\SchemaInstall;

use PDO;
use RuntimeException;

/** Читает только структуру разрешённой локальной тестовой БД и служебную историю миграций. */
final class Source
{
    /**
     * @param string $root Корень репозитория. @param string $path Явный путь POKEMON_CONFIG к JSON.
     * @return array{db:PDO,name:string} Только loopback 13327 и peopleproject_sdo_test.
     * @throws RuntimeException При чужом конфиге/сервере; PDO-ошибки подавляет CLI.
     * Открывает одно соединение с read-only режимом; PHP-конфиги не исполняет.
     */
    public static function connect(string $root, string $path): array
    {
        $resolved = realpath($path);
        $allowed = array_filter(array_map('realpath', [
            $root . '/.local/sdo/test-config.json', $root . '/.local/onec-e2e/app-config.json',
        ]));
        if ($resolved === false || !in_array($resolved, $allowed, true)) throw new RuntimeException('LOCAL_CONFIG_REQUIRED');
        $config = json_decode(file_get_contents($resolved), true, 512, JSON_THROW_ON_ERROR);
        $s = $config['database'] ?? [];
        if (($s['host'] ?? null) !== '127.0.0.1' || ($s['port'] ?? null) !== 13327
            || ($s['name'] ?? null) !== 'peopleproject_sdo_test'
            || !is_string($s['user'] ?? null) || !is_string($s['password'] ?? null)) {
            throw new RuntimeException('LOCAL_DATABASE_REQUIRED');
        }
        $db = new PDO('mysql:host=127.0.0.1;port=13327;dbname=peopleproject_sdo_test;charset=utf8mb4',
            $s['user'], $s['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
        $db->exec('SET SESSION TRANSACTION READ ONLY');
        return ['db' => $db, 'name' => $s['name']];
    }

    /**
     * @param PDO $db Проверенное read-only соединение. @param string $name Проверенная схема.
     * @param string $root Репозиторий с неизменёнными миграциями и публичной картой структуры.
     * @return array Структура, SHOW CREATE и только 18 version/checksum; строки людей не читаются.
     * @throws RuntimeException При неполном/изменённом каталоге, checksum или отсутствии mutex(1).
     */
    public static function snapshot(PDO $db, string $name, string $root): array
    {
        $meta = self::metadata($db, $name);
        $reference = json_decode(file_get_contents($root . '/docs/sdo/database-schema.json'), true, 512, JSON_THROW_ON_ERROR);
        $expected = array_column($reference['tables'], 'name');
        $actual = array_column($meta['tables'], 'name');
        sort($expected);
        sort($actual);
        if ($actual !== $expected || count($actual) !== 36 || count($meta['columns']) !== 202
            || count(self::foreignNames($meta['foreignKeys'])) !== 40) throw new RuntimeException('SCHEMA_MISMATCH');
        $ddl = [];
        foreach ($actual as $table) {
            self::identifier($table);
            $ddl[$table] = $db->query('SHOW CREATE TABLE `' . $table . '`')->fetch(PDO::FETCH_NUM)[1];
        }
        if ((int)$db->query('SELECT COUNT(*) FROM command_mutex WHERE id=1')->fetchColumn() !== 1) {
            throw new RuntimeException('COMMAND_MUTEX_MISSING');
        }
        return ['serverVersion' => (string)$db->query('SELECT VERSION()')->fetchColumn(),
            'metadata' => $meta, 'ddl' => $ddl, 'migrations' => self::migrations($db, $root)];
    }

    /**
     * @param PDO $db Проверенное соединение. @param string $schema Разрешённое имя схемы.
     * @return array Пять наборов information_schema без счётчиков AUTO_INCREMENT и строк приложения.
     * @throws \PDOException При недоступной metadata; доступ к внешним БД не выполняется.
     */
    private static function metadata(PDO $db, string $schema): array
    {
        $queries = [
            'tables' => "SELECT TABLE_NAME AS name,ENGINE AS engine,TABLE_COLLATION AS collation FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME",
            'columns' => 'SELECT TABLE_NAME AS tableName,COLUMN_NAME AS name,ORDINAL_POSITION AS position,COLUMN_TYPE AS type,IS_NULLABLE AS nullable,COLUMN_DEFAULT AS defaultValue,EXTRA AS extra,COLLATION_NAME AS collation FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? ORDER BY TABLE_NAME,ORDINAL_POSITION',
            'indexes' => 'SELECT TABLE_NAME AS tableName,INDEX_NAME AS name,NON_UNIQUE AS nonUnique,SEQ_IN_INDEX AS position,COLUMN_NAME AS columnName,SUB_PART AS prefixLength,COLLATION AS sortOrder,INDEX_TYPE AS type FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? ORDER BY TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX',
            'checks' => 'SELECT TABLE_NAME AS tableName,CONSTRAINT_NAME AS name,CHECK_CLAUSE AS clause FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=? ORDER BY TABLE_NAME,CONSTRAINT_NAME',
            'foreignKeys' => 'SELECT k.TABLE_NAME AS tableName,k.CONSTRAINT_NAME AS name,k.COLUMN_NAME AS columnName,k.REFERENCED_TABLE_NAME AS targetTable,k.REFERENCED_COLUMN_NAME AS targetColumn,k.ORDINAL_POSITION AS position,r.DELETE_RULE AS onDelete,r.UPDATE_RULE AS onUpdate FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.TABLE_NAME=k.TABLE_NAME AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME WHERE k.CONSTRAINT_SCHEMA=? AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY k.TABLE_NAME,k.CONSTRAINT_NAME,k.ORDINAL_POSITION',
        ];
        $result = [];
        foreach ($queries as $key => $sql) {
            $query = $db->prepare($sql);
            $query->execute([$schema]);
            $result[$key] = $query->fetchAll();
        }
        return $result;
    }

    /**
     * @param PDO $db Локальная БД; читается только schema_migrations. @param string $root Репозиторий.
     * @return list<array{version:string,checksum:string}> Ровно применённые 001–018, checksum проверены по файлам.
     * @throws RuntimeException При несовпадении истории; applied_at и прикладные данные не экспортируются.
     */
    private static function migrations(PDO $db, string $root): array
    {
        $rows = $db->query('SELECT version,checksum FROM schema_migrations ORDER BY version')->fetchAll();
        $files = glob($root . '/database/migrations/*.sql');
        sort($files);
        if (count($rows) !== 18 || count($files) !== 18) throw new RuntimeException('MIGRATIONS_INCOMPLETE');
        foreach ($files as $index => $file) {
            $row = $rows[$index];
            if (!preg_match('/^\d{3}_[a-z0-9_]+\.sql$/D', $row['version'])
                || $row['version'] !== basename($file) || !hash_equals(hash_file('sha256', $file), $row['checksum'])) {
                throw new RuntimeException('MIGRATION_CHECKSUM_MISMATCH');
            }
        }
        return $rows;
    }

    /** @param array $rows Метаданные частей FK. @return list<string> Уникальные таблица/имя без данных людей. */
    public static function foreignNames(array $rows): array
    {
        return array_values(array_unique(array_map(static fn(array $r): string => $r['tableName'] . ':' . $r['name'], $rows)));
    }

    /** @param string $value Имя из metadata. @return void @throws RuntimeException При недопустимом SQL-идентификаторе. */
    public static function identifier(string $value): void
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/D', $value)) throw new RuntimeException('IDENTIFIER_INVALID');
    }
}
