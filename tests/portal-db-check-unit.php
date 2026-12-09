<?php
declare(strict_types=1);
/** Локальные unit-проверки отказов, метаданных, отсутствия строк людей и утечек; сеть не используется. */
require_once dirname(__DIR__) . '/app/integrations/portal/source-check/bootstrap.php';
require_once __DIR__ . '/portal-db-check-fakes.php';
use PeopleProject\Portal\SourceCheck\{DatabaseProbe,SchemaCatalog,PrivateSettings,CliCommand,CheckFailure};

$checks = 0;
/** @return void Считает проверку; при несовпадении завершает тест без реквизитов. */
function probe_check(bool $ok, string $description): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($description);
    ++$checks;
}
/** @return void Проверяет только машинный код, не содержимое чужих исключений. */
function probe_code(array $result, string $expected): void
{
    probe_check($result['result']['code'] === $expected, 'Expected code ' . $expected);
}
/** @return array Генерирует только системные metadata подтверждённых полей. */
function probe_metadata(string $profile): array
{
    $rows = [];
    foreach (SchemaCatalog::required($profile) as $table => $columns) {
        foreach ($columns as $name => $type) $rows[] = ['TABLE_NAME' => $table, 'COLUMN_NAME' => $name, 'COLUMN_TYPE' => $type];
    }
    return $rows;
}
/** @return void Сохраняет только синтетические закрытые настройки unit-теста, не рабочий конфиг. */
function probe_settings(string $path, array $override = []): void
{
    $settings = $override + ['enabled' => true, 'host' => '127.0.0.1', 'port' => 13327, 'database' => 'probe_test',
        'username' => 'synthetic', 'password' => 'unit-secret', 'tls' => false];
    file_put_contents($path, json_encode(['version' => 1, 'settings' => $settings], JSON_THROW_ON_ERROR));
    chmod($path, 0600);
}

$folder = sys_get_temp_dir() . '/portal-probe-unit-' . bin2hex(random_bytes(6));
mkdir($folder, 0700);
mkdir($folder . '/public', 0700);
$path = $folder . '/source.json';
probe_settings($path);
$config = ['documentRoot' => $folder . '/public', 'profiles' => ['students' => ['enabled' => true,
    'settingsFile' => $path, 'allowedHosts' => ['127.0.0.1'], 'allowPlaintextLoopback' => true]]];
$fake = new ProbeFakePdo(probe_metadata('students'));
$connections = 0;
$connect = static function (array $settings, array $options) use (&$connections, &$fake): PDO {
    ++$connections;
    probe_check($options[PDO::ATTR_EMULATE_PREPARES] === false, 'Native prepares required');
    probe_check($options[Pdo\Mysql::ATTR_MULTI_STATEMENTS] === false, 'Multiple statements must be disabled');
    return $fake;
};
try {
    probe_code(DatabaseProbe::run([], 'students', $connect), 'PROFILE_DISABLED');
    probe_code(DatabaseProbe::run([], 'invalid-user-input', $connect), 'PROFILE_INVALID');
    probe_code(DatabaseProbe::run(['profiles' => ['schedule' => ['enabled' => true, 'schemaKnown' => true]]], 'schedule', $connect), 'SCHEMA_UNKNOWN');
    probe_check($connections === 0, 'Disabled/unknown profiles opened network');
    $candidate = $config;
    $candidate['profiles']['students']['settingsFile'] = null;
    probe_code(DatabaseProbe::run($candidate, 'students', $connect), 'PROFILE_NOT_CONFIGURED');
    $candidate = $config;
    $candidate['documentRoot'] = null;
    probe_code(DatabaseProbe::run($candidate, 'students', $connect), 'DOCUMENT_ROOT_REQUIRED');
    $candidate = $config;
    $candidate['profiles']['students']['allowedHosts'] = [];
    probe_code(DatabaseProbe::run($candidate, 'students', $connect), 'SOURCE_HOST_NOT_ALLOWED');
    probe_check($connections === 0, 'Empty allowlist connected');
    $candidate['profiles']['students']['allowedHosts'] = [null];
    probe_code(DatabaseProbe::run($candidate, 'students', $connect), 'PROFILE_CONFIG_INVALID');
    probe_settings($path, ['enabled' => false]);
    probe_code(DatabaseProbe::run($config, 'students', $connect), 'SOURCE_DISABLED');
    probe_settings($path, ['host' => 'remote.example.test']);
    $candidate = $config;
    $candidate['profiles']['students']['allowedHosts'] = ['remote.example.test'];
    probe_code(DatabaseProbe::run($candidate, 'students', $connect), 'SOURCE_TLS_REQUIRED');
    probe_check($connections === 0, 'Unencrypted remote host connected');
    probe_settings($path);
    $result = DatabaseProbe::run($config, 'students', $connect);
    probe_code($result, 'OK');
    probe_check($result['result']['details']['rowDataRead'] === false, 'Probe read person rows');
    probe_check($result['result']['details']['identity']['mappingConfirmed'] === false, 'Identity mapping was guessed');
    probe_check(!$result['result']['details']['identity']['guidPresent'], 'Missing optional guid was invented');
    probe_check(!str_contains(json_encode($result), 'secret'), 'Raw server version leaked');
    probe_check(count($fake->queries) === 4 && str_ends_with($fake->queries[3], 'WHERE 1=0'), 'Unexpected SQL or person projection');
    $fake->metadata[] = ['TABLE_NAME' => 'lkstudent', 'COLUMN_NAME' => 'guid', 'COLUMN_TYPE' => 'varchar(64)'];
    $result = DatabaseProbe::run($config, 'students', $connect);
    probe_check($result['result']['details']['identity']['guidPresent'], 'guid metadata not reported');
    $fake = new ProbeFakePdo([['TABLE_NAME' => 'lkstudent', 'COLUMN_NAME' => 'id', 'COLUMN_TYPE' => 'int(11)']]);
    probe_code(DatabaseProbe::run($config, 'students', $connect), 'SCHEMA_MISMATCH');
    $fake = new ProbeFakePdo(probe_metadata('students'));
    $fake->metadata[0]['COLUMN_TYPE'] = 'varchar(45)';
    probe_code(DatabaseProbe::run($config, 'students', $connect), 'SCHEMA_MISMATCH');
    $fake = new ProbeFakePdo(probe_metadata('students'));
    $fake->one = '0';
    probe_code(DatabaseProbe::run($config, 'students', $connect), 'SOURCE_UNAVAILABLE');
    $fake->failQuery = true;
    $result = DatabaseProbe::run($config, 'students', $connect);
    probe_code($result, 'CHECK_FAILED');
    probe_check(!str_contains(json_encode($result), 'unit-secret'), 'Query error leaked password');
    $result = DatabaseProbe::run($config, 'students', static fn() => throw new PDOException('unit-secret'));
    probe_code($result, 'SOURCE_UNAVAILABLE');
    probe_check(!str_contains(json_encode($result), 'unit-secret'), 'Connection error leaked password');
    chmod($path, 0644);
    probe_code(DatabaseProbe::run($config, 'students', $connect), 'PRIVATE_CONFIG_INVALID');
    chmod($path, 0600);
    symlink($path, $folder . '/linked.json');
    $candidate = $config;
    $candidate['profiles']['students']['settingsFile'] = $folder . '/linked.json';
    probe_code(DatabaseProbe::run($candidate, 'students', $connect), 'PRIVATE_CONFIG_INVALID');
    probe_settings($folder . '/public/exposed.json');
    $candidate['profiles']['students']['settingsFile'] = $folder . '/public/exposed.json';
    probe_code(DatabaseProbe::run($candidate, 'students', $connect), 'PRIVATE_CONFIG_INVALID');
    file_put_contents($path, '{malformed-secret');
    probe_code(DatabaseProbe::run($config, 'students', $connect), 'PRIVATE_CONFIG_INVALID');
    probe_settings($path, ['host' => '127.0.0.1;password=unit-secret']);
    probe_code(DatabaseProbe::run($config, 'students', $connect), 'PRIVATE_CONFIG_INVALID');
    probe_settings($path);
    $fake = new ProbeFakePdo(probe_metadata('lk'));
    $candidate = $config;
    $candidate['profiles']['lk'] = $config['profiles']['students'];
    $result = DatabaseProbe::run($candidate, 'lk', $connect);
    probe_code($result, 'OK');
    probe_check($result['result']['details']['tablesChecked'] === 18 && $result['result']['details']['columnsChecked'] === 148, 'Reference count mismatch');
    probe_check(count($fake->queries) === 21, 'Expected 18 empty projections and 3 metadata/scalar queries');
    foreach (array_slice($fake->queries, 3) as $sql) probe_check(str_ends_with($sql, 'WHERE 1=0'), 'Nonempty business query');
    $fake->metadata[0]['COLUMN_TYPE'] = 'int(11)';
    probe_code(DatabaseProbe::run($candidate, 'lk', $connect), 'OK');
    $result = CliCommand::execute(['students', '--password=unit-secret'], '/does/not/exist');
    probe_check($result['exit'] === 2 && !str_contains($result['output'], 'unit-secret'), 'CLI echoed invalid secret argument');
    probe_check(CliCommand::execute(['--help'], false)['exit'] === 0, 'Help requires config');
    probe_check(CliCommand::execute(['students'], false)['exit'] === 2, 'Missing config accepted');
    $module = $folder . '/module.php';
    file_put_contents($module, '<?php return ' . var_export(['profiles' => ['students' => ['enabled' => false]]], true) . ';');
    chmod($module, 0600);
    $result = CliCommand::execute(['students'], $module);
    probe_check($result['exit'] === 3 && str_contains($result['output'], 'PROFILE_DISABLED'), 'CLI failed disabled config');
    probe_check(!is_file($path . '.lock'), 'Readonly probe wrote lock file');
    echo "PASS: $checks portal DB probe unit checks (no network)\n";
} finally {
    foreach (glob($folder . '/public/*') as $file) unlink($file);
    rmdir($folder . '/public');
    foreach (glob($folder . '/*') as $file) unlink($file);
    rmdir($folder);
}
