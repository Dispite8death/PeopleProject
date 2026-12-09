<?php
declare(strict_types=1);

/** Экспорт свежей установочной структуры из собственной локальной _test БД; оригинальный SQL университета не читается. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/schema-install/Source.php';
require_once __DIR__ . '/schema-install/Sql.php';

use PeopleProject\Documentation\SchemaInstall\Source;
use PeopleProject\Documentation\SchemaInstall\Sql;

/**
 * @param array $snapshot Только структура/служебные checksum. @param array $result Результат Sql::render.
 * @param string $root Репозиторий; отчёт строго в собственной .local, без credentials/прикладных строк.
 * @return void Сохраняет actual metadata/fingerprint и счётчики для независимого fresh-import сравнения.
 * @throws RuntimeException При ошибке записи; исходная БД не изменяется.
 */
function install_schema_report(array $snapshot, array $result, string $root): void
{
    $meta = $snapshot['metadata'];
    $indexes = array_unique(array_map(static fn(array $r): string => $r['tableName'] . ':' . $r['name'], $meta['indexes']));
    $report = ['schemaVersion' => 1, 'metadataOnly' => true, 'sourceDatabaseUnchanged' => true,
        'sourceServerVersion' => $snapshot['serverVersion'], 'nativeMySqlVerified' => false,
        'counts' => ['tables' => count($meta['tables']), 'columns' => count($meta['columns']),
            'indexes' => count($indexes), 'checks' => count($meta['checks']),
            'foreignKeys' => count(Source::foreignNames($meta['foreignKeys'])), 'migrations' => count($snapshot['migrations'])],
        'sqlSha256' => hash('sha256', $result['sql']), 'checkRenames' => $result['checkRenames'],
        'technicalSeed' => ['command_mutex' => ['id' => 1]], 'migrations' => $snapshot['migrations'],
        'sourceMetadata' => $meta];
    $directory = $root . '/.local/schema-install';
    if (!is_dir($directory) && !mkdir($directory, 0700, true)) throw new RuntimeException('REPORT_DIRECTORY_FAILED');
    $path = $directory . '/source-report.json';
    if (file_put_contents($path, json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n") === false) {
        throw new RuntimeException('REPORT_WRITE_FAILED');
    }
    chmod($path, 0600);
}

try {
    if (array_slice($argv, 1) === ['--help']) {
        echo "POKEMON_CONFIG=.local/sdo/test-config.json php scripts/documentation/install-schema.php > database/install/module-schema.sql\n";
        exit;
    }
    if (count($argv) !== 1) throw new RuntimeException('ARGUMENTS_INVALID');
    $root = dirname(__DIR__, 2);
    $source = Source::connect($root, (string)getenv('POKEMON_CONFIG'));
    $snapshot = Source::snapshot($source['db'], $source['name'], $root);
    $result = Sql::render($snapshot);
    if ($result['foreignKeyCount'] !== 40) throw new RuntimeException('FOREIGN_KEY_COUNT_MISMATCH');
    install_schema_report($snapshot, $result, $root);
    echo $result['sql'];
} catch (Throwable $error) {
    fwrite(STDERR, "Экспорт схемы не выполнен: проверьте только разрешённую локальную _test БД, структуру и checksum миграций.\n");
    exit(1);
}
