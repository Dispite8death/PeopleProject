<?php
declare(strict_types=1);
use PeopleProject\Portal\GroupCatalogue\{CliCommand,GroupWriter};

/** @return array Приватный конфиг только из явной isolated loopback:13327 *_test БД. */
function sg_db_configuration(): array
{
    $path = getenv('POKEMON_CONFIG');
    if (!$path) throw new RuntimeException('Explicit POKEMON_CONFIG required');
    $config = json_decode((string)file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
    $db = $config['database'];
    if ($db['host'] !== '127.0.0.1' || $db['port'] !== 13327 || !preg_match('/^[A-Za-z0-9_]+_test$/D', $db['name'])) {
        throw new RuntimeException('Only isolated loopback:13327 *_test database permitted');
    }
    return $config;
}

/** @return void Фиксирует одну проверку без реквизитов. */
function sg_db_check(bool $ok, string $message): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    ++$checks;
}

/** @return array Выполняет настоящий CLI-класс с native PDO. */
function sg_db_run(array $args, string $module, string $code = 'OK'): array
{
    $r = CliCommand::execute($args, $module);
    $value = json_decode($r['output'], true, 32, JSON_THROW_ON_ERROR);
    if ($code === 'OK') sg_db_check($r['exit'] === 0 && $value['ok'], 'Native source CLI failed: ' . $r['output']);
    else sg_db_check(($value['code'] ?? '') === $code && $r['exit'] !== 0, 'Expected ' . $code . ': ' . $r['output']);
    return $value;
}

/** @return array Применяет только непосредственно просмотренный план, передавая тот же scope. */
function sg_db_apply(array $scope, string $module): array
{
    $plan = sg_db_run($scope, $module);
    return sg_db_run([...$scope, '--apply', '--hash', $plan['hash']], $module);
}

/** @return int Скалярный счётчик из тестовой БД. */
function sg_db_count(PDO $pdo, string $sql, array $params = []): int
{
    $q = $pdo->prepare($sql);
    $q->execute($params);
    return (int)$q->fetchColumn();
}

/** @return void Только синтетическая строка source-fixture, не университетские сведения. */
function sg_db_source(PDO $db, int $id, ?string $number, string $group, string $email): void
{
    $q = $db->prepare("INSERT INTO lkstudent(id,zachetka,`group`,surname,name,patronymic,email) VALUES(?,?,?,'Учебный','Студент','',?)");
    $q->execute([$id, $number, $group, $email]);
}

/** @return void Сохраняет только тестовые server settings с правами0600. */
function sg_db_private(string $path, mixed $value, bool $php = false): void
{
    file_put_contents($path, $php ? '<?php return ' . var_export($value, true) . ';' : json_encode($value, JSON_THROW_ON_ERROR));
    chmod($path, 0600);
}

/** @return array<string,string> Только связи собственного временного provider, не строки людей. */
function sg_db_links(PDO $db, string $provider): array
{
    $q = $db->prepare('SELECT student_number,user_id FROM source_student_identities WHERE source=?');
    $q->execute([$provider]);
    return $q->fetchAll(PDO::FETCH_KEY_PAIR);
}
