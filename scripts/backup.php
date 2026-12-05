<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/app/database.php';

// Дамп в НОВУЮ пустую БД. Никаких DROP, автоматического удаления или отката схемы.
$handle = null;
$path = null;
try {
    $db = database();
    if ((int)$db->query("SELECT GET_LOCK('pokemon_schema_migrations', 10)")->fetchColumn() !== 1) throw new RuntimeException('Миграция уже выполняется.');
    try {
        $directory = dirname(__DIR__) . '/dumps';
        if (!is_dir($directory)) mkdir($directory, 0700, true);
        $path = $directory . '/backup-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.sql';
        $handle = fopen($path, 'x');
        if (!$handle) throw new RuntimeException('Не удалось открыть файл дампа.');
        chmod($path, 0600);
        $write = static function (string $text) use ($handle): void {
            if (fwrite($handle, $text) !== strlen($text)) throw new RuntimeException('Не удалось записать дамп.');
        };
        $write("-- ПОКЕМОН. Содержит персональные данные и хеши паролей: не публиковать.\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->beginTransaction();
        foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $name) {
            $table = '`' . str_replace('`', '``', $name) . '`';
            $definition = $db->query("SHOW CREATE TABLE $table")->fetch(PDO::FETCH_NUM)[1];
            $write($definition . ";\n");
            $query = $db->query("SELECT * FROM $table");
            while ($record = $query->fetch(PDO::FETCH_ASSOC)) {
                $columns = implode(', ', array_map(fn($key) => '`' . str_replace('`', '``', $key) . '`', array_keys($record)));
                $values = implode(', ', array_map(fn($value) => $value === null ? 'NULL' : $db->quote((string)$value), array_values($record)));
                $write("INSERT INTO $table ($columns) VALUES ($values);\n");
            }
        }
        $db->commit();
        $write("SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($handle); $handle = null;
        echo 'Дамп сохранён: ' . $path . PHP_EOL;
    } finally {
        $db->query("SELECT RELEASE_LOCK('pokemon_schema_migrations')");
    }
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    if (is_resource($handle)) fclose($handle);
    if ($path && is_file($path)) unlink($path); // Только собственный незавершённый дамп.
    fwrite(STDERR, 'Дамп не создан: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
