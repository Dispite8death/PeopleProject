<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

/**
 * Открывает соединение только с БД приложения из серверного конфига.
 * @return PDO UTF-8 соединение с native prepares, UTC и изоляцией READ COMMITTED.
 * @throws PDOException При ошибке соединения или настройки; текст не возвращается браузеру.
 * @throws RuntimeException Когда локальный конфиг отсутствует или некорректен.
 * Не открывает БД 1С/университетского каталога и не выполняет миграции.
 */
function database(): PDO
{
    $db = app_config()['database'];
    $connection = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], $db['port'], $db['name']),
        $db['user'],
        $db['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
         PDO::ATTR_EMULATE_PREPARES => false]
    );
    $connection->exec("SET time_zone = '+00:00'");
    $connection->exec("SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED");
    return $connection;
}
