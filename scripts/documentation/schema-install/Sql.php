<?php
declare(strict_types=1);
namespace PeopleProject\Documentation\SchemaInstall;

use RuntimeException;

/** Превращает SHOW CREATE в свежую схему: без удаления, отключения FK, исходных счётчиков и пользовательских строк. */
final class Sql
{
    /**
     * @param array $snapshot Проверенная структура Source::snapshot, 18 checksum и никаких прикладных строк.
     * @return array{sql:string,checkRenames:list<array>,foreignKeyCount:int} SQL и объяснимые нормализации.
     * @throws RuntimeException При неподдержанном SHOW CREATE или неоднозначном имени CHECK.
     * Не подключается к БД и не исполняет SQL; все FK добавляются после всех CREATE, включая циклы.
     */
    public static function render(array $snapshot): array
    {
        $creates = [];
        $foreign = [];
        $renames = [];
        $names = [];
        foreach ($snapshot['ddl'] as $table => $definition) {
            $prepared = self::table($table, $definition);
            $creates[] = $prepared['sql'] . ';';
            array_push($foreign, ...$prepared['foreign']);
            array_push($renames, ...$prepared['checkRenames']);
            foreach ($prepared['checkNames'] as $name) {
                if (isset($names[$name])) throw new RuntimeException('CHECK_NAME_COLLISION');
                $names[$name] = true;
            }
        }
        $parts = [self::header(), implode("\n\n", $creates), '-- Foreign keys: all tables already exist.',
            implode("\n", $foreign), self::seeds($snapshot['migrations'])];
        return ['sql' => implode("\n\n", $parts) . "\n", 'checkRenames' => $renames,
            'foreignKeyCount' => count($foreign)];
    }

    /**
     * @param string $table Разрешённое имя таблицы. @param string $definition Одна команда SHOW CREATE.
     * @return array SQL CREATE, ALTER FK, имена/переименования CHECK; столбцы/индексы/выражения сохраняются.
     * @throws RuntimeException При нераспознанной структуре; MariaDB generic CHECK получает префикс таблицы.
     */
    public static function table(string $table, string $definition): array
    {
        Source::identifier($table);
        if (!str_starts_with($definition, 'CREATE TABLE `' . $table . '` (')) throw new RuntimeException('CREATE_INVALID');
        $definition = preg_replace('/\s+AUTO_INCREMENT\s*=\s*\d+\b/i', '', $definition);
        $lines = [];
        $foreign = [];
        foreach (explode("\n", $definition) as $line) {
            if (preg_match('/^\s*(CONSTRAINT `[^`]+` FOREIGN KEY .+?)\s*,?$/D', $line, $match)) {
                if (preg_match('/REFERENCES `[^`]+`\s*\./', $match[1])) throw new RuntimeException('CROSS_SCHEMA_FOREIGN_KEY');
                $foreign[] = 'ALTER TABLE `' . $table . '` ADD ' . rtrim($match[1], ', ') . ';';
            } else $lines[] = $line;
        }
        $sql = preg_replace('/,\s*\n\)/', "\n)", implode("\n", $lines));
        $renames = [];
        $checkNames = [];
        $sql = preg_replace_callback('/CONSTRAINT `([^`]+)` CHECK/', static function (array $m) use ($table, &$renames, &$checkNames): string {
            $name = preg_match('/^CONSTRAINT_\d+$/iD', $m[1]) ? $table . '_' . strtolower($m[1]) : $m[1];
            Source::identifier($name);
            $checkNames[] = $name;
            if ($name !== $m[1]) $renames[] = ['table' => $table, 'from' => $m[1], 'to' => $name];
            return 'CONSTRAINT `' . $name . '` CHECK';
        }, $sql);
        return ['sql' => $sql, 'foreign' => $foreign, 'checkRenames' => $renames, 'checkNames' => $checkNames];
    }

    /**
     * @param list<array{version:string,checksum:string}> $migrations История, проверенная по 001–018.
     * @return string Только mutex(1) и schema_migrations; время импорта назначает DEFAULT.
     * @throws RuntimeException При невалидной служебной строке; произвольные данные не допускаются.
     */
    private static function seeds(array $migrations): string
    {
        $lines = ['-- Only fixed technical seeds, no users or invitation data.', 'START TRANSACTION;',
            'INSERT INTO `command_mutex` (`id`) VALUES (1);'];
        foreach ($migrations as $row) {
            if (!preg_match('/^\d{3}_[a-z0-9_]+\.sql$/D', $row['version'])
                || !preg_match('/^[a-f0-9]{64}$/D', $row['checksum'])) throw new RuntimeException('MIGRATION_ROW_INVALID');
            $lines[] = "INSERT INTO `schema_migrations` (`version`, `checksum`) VALUES ('"
                . $row['version'] . "', '" . $row['checksum'] . "');";
        }
        $lines[] = 'COMMIT;';
        return implode("\n", $lines);
    }

    /** @return string Граница применения SQL; исходная БД/даты/реквизиты отсутствуют. */
    private static function header(): string
    {
        return "-- POKEMON: fresh empty module database only. Prepared by Codex.\n"
            . "-- Choose a NEW EMPTY database explicitly in the SQL client before import.\n"
            . "-- 36 tables, 202 columns, 40 foreign keys; migrations 001-018 already represented.\n"
            . "-- No DROP/USE/CREATE DATABASE, no source AUTO_INCREMENT counters, no personal rows.\n"
            . "-- Generic CHECK names are table-prefixed for MySQL schema-wide uniqueness.\n"
            . "-- Target: MySQL 8.0.16+ / MariaDB 10.11; native MySQL execution not yet verified.\n"
            . "-- Existing databases must be upgraded by their migration process, never by this file.";
    }
}
