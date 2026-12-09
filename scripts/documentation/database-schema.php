<?php
declare(strict_types=1);

/**
 * Экспортирует только структуру отдельной локальной SDO-БД в JSON для PDF.
 * Запуск: POKEMON_CONFIG=.local/sdo/test-config.json bash scripts/php.sh scripts/documentation/database-schema.php
 * Учётные данные, строки пользователей и содержимое таблиц не экспортируются.
 */
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__, 2) . '/app/database.php';

/**
 * Подтверждает разрешённую локальную dev-БД до чтения information_schema.
 * @return array{db:PDO,name:string} Проверенное соединение и имя схемы.
 * @throws RuntimeException При отсутствии явного конфига или другом сервере/профиле.
 */
function schema_document_connection(): array
{
    if (!getenv('POKEMON_CONFIG')) throw new RuntimeException('Нужен явный приватный POKEMON_CONFIG.');
    $config = app_config();
    $settings = $config['database'];
    if (($config['portal']['mode'] ?? '') !== 'sdo' || $settings['name'] !== 'peopleproject_sdo_test'
        || $settings['host'] !== '127.0.0.1' || $settings['port'] !== 13327) {
        throw new RuntimeException('Экспорт разрешён только из локальной _test БД SDO на 13327.');
    }
    return ['db' => database(), 'name' => $settings['name']];
}

/**
 * Выполняет подготовленный запрос метаданных без подстановки имени схемы в SQL.
 * @param PDO $db Соединение только с локальным приложением.
 * @param string $query Фиксированный SELECT по information_schema.
 * @param string $schema Имя уже проверенной схемы.
 * @return list<array<string,mixed>> Метаданные, не строки пользовательских таблиц.
 */
function schema_document_rows(PDO $db, string $query, string $schema): array
{
    $statement = $db->prepare($query);
    $statement->execute([$schema]);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Группирует столбцы составного внешнего ключа, сохраняя их порядок.
 * @param list<array<string,mixed>> $rows Строки KEY_COLUMN_USAGE+REFERENTIAL_CONSTRAINTS.
 * @return list<array<string,mixed>> Полные связи с таблицами, столбцами и правилами.
 */
function schema_document_relations(array $rows): array
{
    $relations = [];
    foreach ($rows as $row) {
        $key = $row['tableName'] . ':' . $row['name'];
        if (!isset($relations[$key])) {
            $relations[$key] = ['table' => $row['tableName'], 'name' => $row['name'],
                'columns' => [], 'targetTable' => $row['targetTable'], 'targetColumns' => [],
                'onDelete' => $row['onDelete'], 'onUpdate' => $row['onUpdate']];
        }
        $relations[$key]['columns'][] = $row['columnName'];
        $relations[$key]['targetColumns'][] = $row['targetColumn'];
    }
    return array_values($relations);
}

/**
 * Группирует поля составных/уникальных индексов, не теряя порядок и тип индекса.
 * @param list<array<string,mixed>> $rows Строки information_schema.STATISTICS.
 * @return array<string,list<array<string,mixed>>> Индексы по имени таблицы.
 */
function schema_document_indexes(array $rows): array
{
    $indexes = [];
    foreach ($rows as $row) {
        $table = $row['tableName'];
        $key = $row['name'];
        if (!isset($indexes[$table][$key])) {
            $indexes[$table][$key] = ['name' => $key, 'unique' => !(bool)$row['nonUnique'],
                'type' => $row['type'], 'columns' => []];
        }
        $indexes[$table][$key]['columns'][] = ['name' => $row['columnName'], 'prefixLength' => $row['prefixLength'], 'order' => $row['sortOrder']];
    }
    return array_map('array_values', $indexes);
}

/**
 * Снимает полную структуру схемы; значения данных и пароли не читаются.
 * @param PDO $db Проверенное _test соединение приложения.
 * @param string $schema Имя схемы, используемое только параметром SELECT.
 * @return array<string,mixed> Таблицы, столбцы, индексы, FK и признаки безопасного экспорта.
 */
function schema_document_export(PDO $db, string $schema): array
{
    $tables = schema_document_rows($db, 'SELECT TABLE_NAME AS name, ENGINE AS engine, TABLE_COLLATION AS collation, TABLE_COMMENT AS comment FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_TYPE=\'BASE TABLE\' ORDER BY TABLE_NAME', $schema);
    $columns = schema_document_rows($db, 'SELECT TABLE_NAME AS tableName, COLUMN_NAME AS name, ORDINAL_POSITION AS position, COLUMN_TYPE AS type, IS_NULLABLE AS nullable, COLUMN_DEFAULT AS defaultValue, COLUMN_KEY AS keyFlag, EXTRA AS extra, COLLATION_NAME AS collation, COLUMN_COMMENT AS comment FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? ORDER BY TABLE_NAME, ORDINAL_POSITION', $schema);
    $indexRows = schema_document_rows($db, 'SELECT TABLE_NAME AS tableName, INDEX_NAME AS name, NON_UNIQUE AS nonUnique, SEQ_IN_INDEX AS position, COLUMN_NAME AS columnName, SUB_PART AS prefixLength, COLLATION AS sortOrder, INDEX_TYPE AS type FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX', $schema);
    $foreignRows = schema_document_rows($db, 'SELECT k.TABLE_NAME AS tableName, k.CONSTRAINT_NAME AS name, k.COLUMN_NAME AS columnName, k.REFERENCED_TABLE_NAME AS targetTable, k.REFERENCED_COLUMN_NAME AS targetColumn, r.DELETE_RULE AS onDelete, r.UPDATE_RULE AS onUpdate FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.TABLE_NAME=k.TABLE_NAME AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME WHERE k.CONSTRAINT_SCHEMA=? AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY k.TABLE_NAME,k.CONSTRAINT_NAME,k.ORDINAL_POSITION', $schema);
    $byTable = [];
    foreach ($columns as $column) {
        $table = $column['tableName'];
        unset($column['tableName']);
        $column['nullable'] = $column['nullable'] === 'YES';
        $byTable[$table][] = $column;
    }
    $checkRows = schema_document_rows($db, 'SELECT TABLE_NAME AS tableName, CONSTRAINT_NAME AS name, CHECK_CLAUSE AS clause FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=? ORDER BY TABLE_NAME,CONSTRAINT_NAME', $schema);
    $checks = [];
    foreach ($checkRows as $check) $checks[$check['tableName']][] = ['name' => $check['name'], 'clause' => $check['clause']];
    $indexes = schema_document_indexes($indexRows);
    foreach ($tables as &$table) {
        $table['columns'] = $byTable[$table['name']] ?? [];
        $table['indexes'] = $indexes[$table['name']] ?? [];
        $table['checks'] = $checks[$table['name']] ?? [];
    }
    unset($table);
    return ['schema' => $schema, 'profile' => 'sdo', 'generatedAtUtc' => gmdate('c'),
        'metadataOnly' => true, 'containsPersonalData' => false, 'containsSecrets' => false,
        'tables' => $tables, 'relations' => schema_document_relations($foreignRows)];
}

try {
    $source = schema_document_connection();
    echo json_encode(schema_document_export($source['db'], $source['name']), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Экспорт структуры не выполнен; проверьте локальный профиль и доступ к metadata.' . PHP_EOL);
    exit(1);
}
