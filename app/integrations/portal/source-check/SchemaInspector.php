<?php
declare(strict_types=1);
namespace PeopleProject\Portal\SourceCheck;

/** Проверяет метаданные и пустые проекции; SELECT строк студентов/документов здесь отсутствует. */
final class SchemaInspector
{
    /**
     * @param \PDO $pdo Отдельное соединение с правами SELECT, без legacy bootstrap.
     * @param string $profile Проверенный enum students/lk.
     * @return array Счётчики, известные optional поля/ограничения; никаких значений записей.
     * @throws CheckFailure При несовместимой схеме. Ошибки PDO преобразует вызывающий probe.
     */
    public static function inspect(\PDO $pdo, string $profile): array
    {
        $required = SchemaCatalog::required($profile);
        $available = self::columns($pdo, array_keys($required));
        [$missing, $incompatible, $warnings] = self::differences($required, $available);
        if ($missing || $incompatible) {
            throw new CheckFailure('SCHEMA_MISMATCH', 'Структура источника не соответствует подтверждённым полям.', 4,
                ['missing' => $missing, 'incompatible' => $incompatible]);
        }
        foreach ($required as $table => $columns) {
            $names = array_map(static fn(string $name): string => '`' . $name . '`', array_keys($columns));
            $pdo->query('SELECT ' . implode(',', $names) . ' FROM `' . $table . '` WHERE 1=0');
        }
        $result = ['tablesChecked' => count($required), 'columnsChecked' => array_sum(array_map('count', $required)),
            'rowDataRead' => false, 'warnings' => $warnings, 'compatibility' => 'read_projection_only'];
        if ($profile === 'students') $result['identity'] = self::identity($available['lkstudent'] ?? []);
        return $result;
    }

    /**
     * @param \PDO $pdo Проверенное соединение. @param array<string> $tables Только фиксированные имена reference.
     * @return array Системные типы полей; не читает строки прикладных таблиц, максимум 5000 записей metadata.
     * @throws CheckFailure При неожиданном объёме системного каталога.
     */
    private static function columns(\PDO $pdo, array $tables): array
    {
        $marks = implode(',', array_fill(0, count($tables), '?'));
        $query = $pdo->prepare('SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE FROM information_schema.COLUMNS '
            . 'WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (' . $marks . ') LIMIT 5001');
        $query->execute($tables);
        $columns = [];
        $count = 0;
        while ($row = $query->fetch(\PDO::FETCH_ASSOC)) {
            if (++$count > 5000) throw new CheckFailure('SCHEMA_METADATA_LIMIT', 'Превышен предел метаданных источника.', 4);
            $columns[$row['TABLE_NAME']][$row['COLUMN_NAME']] = $row['COLUMN_TYPE'];
        }
        return $columns;
    }

    /**
     * @param array $required Подтверждённые таблицы/поля/типы. @param array $available Системные метаданные.
     * @return array{array,array,array} Отсутствующие/несовместимые фиксированные имена и предупреждения.
     * JSON alias MariaDB допускается только для чтения и явно отражается предупреждением.
     */
    private static function differences(array $required, array $available): array
    {
        $missing = [];
        $incompatible = [];
        $warnings = [];
        foreach ($required as $table => $columns) {
            foreach ($columns as $name => $type) {
                $actual = $available[$table][$name] ?? null;
                if ($actual === null) { $missing[] = $table . '.' . $name; continue; }
                $actual = SchemaCatalog::normalizeType($actual);
                if ($type === 'json' && $actual === 'longtext') {
                    $warnings[] = $table . '.' . $name . ': MariaDB JSON alias; семантика записи не проверена';
                    continue;
                }
                if (SchemaCatalog::normalizeType($type) !== $actual) $incompatible[] = $table . '.' . $name;
            }
        }
        return [$missing, $incompatible, $warnings];
    }

    /**
     * @param array $columns Поля lkstudent и их типы из metadata, без значений.
     * @return array Наличие альтернативных ID отдельно от неустановленного смысла/связи с личностью ЛК.
     */
    private static function identity(array $columns): array
    {
        return ['id' => true, 'group' => true, 'zachetkaPresent' => isset($columns['zachetka']),
            'guidPresent' => isset($columns['guid']), 'mappingConfirmed' => false,
            'note' => 'id — ключ источника; смысл guid/zachetka и связь с личностью ЛК подтверждает администратор.'];
    }
}
