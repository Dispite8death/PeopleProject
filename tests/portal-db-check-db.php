<?php
declare(strict_types=1);
/** Собственная синтетическая fixture: только явная loopback:13327 БД *_test, без исходного дампа. */
require_once dirname(__DIR__) . '/app/integrations/portal/source-check/bootstrap.php';
use PeopleProject\Portal\SourceCheck\{DatabaseProbe,SchemaCatalog,CliCommand};

$checks = 0;
/** @return void Фиксирует результат; реквизиты/исходные PDO-ошибки не печатает. */
function probe_db_check(bool $ok, string $message): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    ++$checks;
}
/** @return array Загружает только явный локальный тестовый конфиг, не университетские реквизиты. */
function probe_db_config(): array
{
    $path = getenv('POKEMON_CONFIG');
    if (!$path) throw new RuntimeException('Explicit POKEMON_CONFIG is required');
    $value = json_decode((string)file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
    $db = $value['database'];
    if ($db['host'] !== '127.0.0.1' || (int)$db['port'] !== 13327 || !str_ends_with($db['name'], '_test')
        || !preg_match('/^[A-Za-z0-9_]+_test$/D', $db['name'])) throw new RuntimeException('Only isolated loopback:13327 *_test database is permitted');
    return $db;
}
/** @return void Проверяет отсутствие fixture-таблиц заранее, не удаляет существующие таблицы/строки. */
function probe_db_unused(PDO $pdo, array $names): void
{
    $query = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('
        . implode(',', array_fill(0, count($names), '?')) . ')');
    $query->execute($names);
    if ((int)$query->fetchColumn() !== 0) throw new RuntimeException('Fixture table already exists; no table has been changed');
}
/** @return void Создаёт пустую минимальную структуру из metadata, без SQL-дампа/боевых строк/колляций MySQL8. */
function probe_db_fixture(PDO $pdo, array $tables, array &$created): void
{
    foreach ($tables as $table => $columns) {
        $fields = [];
        foreach ($columns as $name => $type) $fields[] = '`' . $name . '` ' . $type . ' NULL';
        $pdo->exec('CREATE TABLE `' . $table . '` (' . implode(',', $fields)
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT=\'PeopleProject synthetic DB probe test\'');
        $created[] = $table;
    }
}

$db = probe_db_config();
$pdo = new PDO('mysql:host=127.0.0.1;port=13327;dbname=' . $db['name'] . ';charset=utf8mb4', $db['user'], $db['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$tables = SchemaCatalog::required('lk') + ['lkstudent' => ['id' => 'int', 'group' => 'varchar(15)', 'guid' => 'varchar(64)', 'zachetka' => 'varchar(45)']];
probe_db_unused($pdo, array_keys($tables));
$folder = sys_get_temp_dir() . '/portal-probe-db-' . bin2hex(random_bytes(6));
mkdir($folder, 0700);
mkdir($folder . '/public', 0700);
$created = [];
try {
    probe_db_fixture($pdo, $tables, $created);
    $pdo->exec("INSERT INTO lkstudent(id,`group`,guid,zachetka) VALUES (1,'ТЕСТ-1','synthetic-one','test-record-1'),(2,'ТЕСТ-2','synthetic-two','test-record-2')");
    $settings = ['enabled' => true, 'host' => '127.0.0.1', 'port' => 13327, 'database' => $db['name'],
        'username' => $db['user'], 'password' => $db['password'], 'tls' => false];
    $source = $folder . '/source.json';
    file_put_contents($source, json_encode(['version' => 1, 'settings' => $settings], JSON_THROW_ON_ERROR));
    chmod($source, 0600);
    $profile = ['enabled' => true, 'settingsFile' => $source, 'allowedHosts' => ['127.0.0.1'], 'allowPlaintextLoopback' => true];
    $config = ['documentRoot' => $folder . '/public', 'profiles' => ['students' => $profile, 'lk' => $profile]];
    $result = DatabaseProbe::run($config, 'students');
    probe_db_check($result['result']['code'] === 'OK', 'Native students probe failed');
    probe_db_check($result['result']['details']['identity']['guidPresent'], 'Native guid metadata missing');
    probe_db_check($result['result']['details']['identity']['mappingConfirmed'] === false, 'Native identity mapping guessed');
    $result = DatabaseProbe::run($config, 'lk');
    probe_db_check($result['result']['code'] === 'OK', 'Native LK probe failed');
    probe_db_check($result['result']['details']['tablesChecked'] === 18, 'Native LK table count mismatch');
    probe_db_check($result['result']['details']['columnsChecked'] === 148, 'Native LK column count mismatch');
    probe_db_check($result['result']['details']['server']['family'] === 'MariaDB', 'Local test server family mismatch');
    probe_db_check((int)$pdo->query('SELECT COUNT(*) FROM lkstudent')->fetchColumn() === 2, 'Probe changed synthetic source rows');
    $module = $folder . '/module.php';
    file_put_contents($module, '<?php return ' . var_export($config, true) . ';');
    chmod($module, 0600);
    $result = CliCommand::execute(['lk', '--text'], $module);
    probe_db_check($result['exit'] === 0 && str_contains($result['output'], '[OK]'), 'Native CLI composition failed');
    probe_db_check(!str_contains($result['output'], $db['password']), 'CLI disclosed a credential');
    $pdo->exec('ALTER TABLE lkstudent DROP COLUMN `group`');
    probe_db_check(DatabaseProbe::run($config, 'students')['result']['code'] === 'SCHEMA_MISMATCH', 'Missing column was accepted');
    probe_db_check(!is_file($source . '.lock'), 'Native readonly probe created lock file');
    echo "PASS: $checks portal DB probe checks (synthetic local *_test only)\n";
} finally {
    foreach (array_reverse($created) as $table) $pdo->exec('DROP TABLE `' . $table . '`');
    foreach (glob($folder . '/*') as $file) if (is_file($file)) unlink($file);
    rmdir($folder . '/public');
    rmdir($folder);
}
