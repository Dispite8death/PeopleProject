<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/app/database.php';
require dirname(__DIR__) . '/app/backend/support.php';

// Локальная административная операция. Пароли не принимаются аргументами процесса.
// Пример: scripts/php.sh scripts/user-access.php student@example.test
// Активирует учётку, выдаёт случайный пароль в файл .local и закрывает старые сессии.
if (count($argv) !== 2 || trim($argv[1]) === '') {
    fwrite(STDERR, "Использование: php scripts/user-access.php <email или id>\n");
    exit(1);
}
$db = null;
$credentialsPath = null;
try {
    $db = database();
    $password = bin2hex(random_bytes(12));
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    $db->beginTransaction();
    row($db, 'SELECT id FROM command_mutex WHERE id = 1 FOR UPDATE');
    $user = row($db, 'SELECT id, name, email FROM users WHERE id = ? OR email = ?', [$argv[1], mb_strtolower(trim($argv[1]))]);
    if (!$user) throw new RuntimeException('Пользователь не найден. Сначала создайте его через административную форму.');
    $directory = dirname(__DIR__) . '/.local/account-access';
    if (!is_dir($directory) && !mkdir($directory, 0700, true)) throw new RuntimeException('Не удалось создать локальную папку учёток.');
    $credentialsPath = $directory . '/' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.txt';
    $handle = fopen($credentialsPath, 'x');
    if (!$handle) throw new RuntimeException('Не удалось создать файл учётных данных.');
    chmod($credentialsPath, 0600);
    $contents = "Email: {$user['email']}\nПароль: $password\nУчётка: {$user['id']}\n";
    try {
        if (fwrite($handle, $contents) !== strlen($contents)) throw new RuntimeException('Не удалось записать пароль.');
    } finally {
        fclose($handle);
    }
    execute_sql($db, 'UPDATE users SET password_hash = ?, active = 1, session_version = session_version + 1 WHERE id = ?', [$passwordHash, $user['id']]);
    execute_sql($db, 'DELETE FROM account_access_tokens WHERE user_id = ?', [$user['id']]);
    execute_sql($db, 'DELETE FROM max_link_codes WHERE user_id = ?', [$user['id']]);
    $db->commit();
    echo "Учётка активирована. Прежние сессии закрыты.\nУчётные данные: $credentialsPath\nНе публикуйте файл и передайте пароль владельцу безопасным способом.\n";
} catch (Throwable $error) {
    if ($db && $db->inTransaction()) $db->rollBack();
    if ($credentialsPath && is_file($credentialsPath)) unlink($credentialsPath);
    fwrite(STDERR, 'Доступ не выдан: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
