<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/app/database.php';

try {
    $db = database();
    if ((int)$db->query("SELECT GET_LOCK('pokemon_schema_migrations', 10)")->fetchColumn() !== 1) {
        throw new RuntimeException('Не удалось получить блокировку миграций.');
    }
    try {
        $db->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(100) PRIMARY KEY, checksum CHAR(64) NOT NULL, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
        $applied = $db->query('SELECT version, checksum FROM schema_migrations')->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach (glob(dirname(__DIR__) . '/database/migrations/*.sql') as $file) {
            $version = basename($file);
            $checksum = hash_file('sha256', $file);
            if (isset($applied[$version])) {
                if (!hash_equals($applied[$version], $checksum)) throw new RuntimeException("Применённая миграция изменена: $version. Создайте следующую.");
                echo "Уже применена: $version\n";
                continue;
            }
            // MariaDB DDL выполняет implicit commit: общей транзакции здесь нет.
            // SQL-файлы должны допускать повтор после прерывания. Текущие допускают.
            $sql = preg_replace('/^\s*--.*$/m', '', file_get_contents($file));
            foreach (explode(';', $sql) as $statement) {
                if (trim($statement) !== '') $db->exec($statement);
            }
            $query = $db->prepare('INSERT INTO schema_migrations (version, checksum) VALUES (?, ?)');
            $query->execute([$version, $checksum]);
            echo "Применена: $version\n";
        }
    } finally {
        $db->query("SELECT RELEASE_LOCK('pokemon_schema_migrations')");
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Миграция не выполнена: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
