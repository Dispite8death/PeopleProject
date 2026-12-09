<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/scripts/documentation/schema-install/Source.php';
require_once dirname(__DIR__) . '/scripts/documentation/schema-install/Sql.php';
use PeopleProject\Documentation\SchemaInstall\Source;
use PeopleProject\Documentation\SchemaInstall\Sql;

$checks = 0;

/** @param bool $condition Ожидаемое свойство безопасности/целостности. @return void @throws RuntimeException При нарушении. */
function install_check(bool $condition): void
{
    global $checks;
    if (!$condition) throw new RuntimeException('Schema export assertion failed.');
    $checks++;
}

/** @param callable $action Проверка, которая обязана отказать до сети. @return void @throws RuntimeException При принятии опасного ввода. */
function install_reject(callable $action): void
{
    try {
        $action();
    } catch (RuntimeException $error) {
        install_check(true);
        return;
    }
    install_check(false);
}

$definition = "CREATE TABLE `a` (\n"
    . "  `id` int(11) NOT NULL AUTO_INCREMENT,\n  `peer` int(11) DEFAULT NULL,\n"
    . "  PRIMARY KEY (`id`),\n  KEY `peer` (`peer`),\n"
    . "  CONSTRAINT `a_peer` FOREIGN KEY (`peer`) REFERENCES `b` (`id`),\n"
    . "  CONSTRAINT `CONSTRAINT_1` CHECK (`peer` is null or `peer` > 0)\n"
    . ') ENGINE=InnoDB AUTO_INCREMENT=444 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
$a = Sql::table('a', $definition);
install_check(!str_contains($a['sql'], 'AUTO_INCREMENT='));
install_check(str_contains($a['sql'], '`id` int(11) NOT NULL AUTO_INCREMENT'));
install_check(str_contains($a['sql'], 'KEY `peer` (`peer`)'));
install_check(!str_contains($a['sql'], 'FOREIGN KEY'));
install_check($a['foreign'] === ['ALTER TABLE `a` ADD CONSTRAINT `a_peer` FOREIGN KEY (`peer`) REFERENCES `b` (`id`);']);
install_check(str_contains($a['sql'], 'CONSTRAINT `a_constraint_1` CHECK (`peer` is null or `peer` > 0)'));
install_check($a['checkRenames'] === [['table' => 'a', 'from' => 'CONSTRAINT_1', 'to' => 'a_constraint_1']]);
$b = str_replace(['TABLE `a`', 'a_peer', 'REFERENCES `b`'], ['TABLE `b`', 'b_peer', 'REFERENCES `a`'], $definition);
$migrations = [['version' => '001_example.sql', 'checksum' => str_repeat('a', 64)]];
$result = Sql::render(['ddl' => ['a' => $definition, 'b' => $b], 'migrations' => $migrations]);
install_check(strpos($result['sql'], 'CREATE TABLE `b`') < strpos($result['sql'], 'ALTER TABLE `a`'));
install_check(str_contains($result['sql'], 'CONSTRAINT `b_constraint_1`'));
install_check($result['foreignKeyCount'] === 2);
install_check(!preg_match('/FOREIGN_KEY_CHECKS\s*=\s*0/i', $result['sql']));
install_check(substr_count($result['sql'], 'INSERT INTO `command_mutex` (`id`) VALUES (1);') === 1);
install_check(substr_count($result['sql'], 'INSERT INTO `schema_migrations`') === 1);
install_check(!str_contains($result['sql'], 'INSERT INTO `users`'));
install_check(!preg_match('/^\s*(DROP|USE|CREATE DATABASE)\b/im', $result['sql']));
install_check(str_contains($result['sql'], "'001_example.sql', '" . str_repeat('a', 64) . "'"));
install_reject(static fn() => Source::identifier('a`; DROP TABLE users'));
install_reject(static fn() => Source::connect(dirname(__DIR__), '/etc/pokemon/runtime.json'));
install_reject(static fn() => Sql::table('other', $definition));
install_reject(static fn() => Sql::table('a', str_replace('REFERENCES `b`', 'REFERENCES `foreign_db`.`b`', $definition)));
install_reject(static fn() => Sql::render(['ddl' => [], 'migrations' => [['version' => "bad';", 'checksum' => str_repeat('a', 64)]]]));
install_reject(static fn() => Sql::render(['ddl' => [], 'migrations' => [['version' => '001_example.sql', 'checksum' => 'not-a-hash']]]));
$explicit = str_replace('`CONSTRAINT_1` CHECK', '`same_check` CHECK', $definition);
install_reject(static fn() => Sql::render(['ddl' => ['a' => $explicit, 'b' => str_replace('TABLE `a`', 'TABLE `b`', $explicit)], 'migrations' => []]));
echo "Install schema unit: $checks PASS\n";
