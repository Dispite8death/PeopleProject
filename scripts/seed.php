<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/app/database.php';
require dirname(__DIR__) . '/app/backend/support.php';

// Одна учебная группа. Только тестовые учётки; повторный запуск не меняет пароли.
try {
    $db = database();
    $users = [
        ['teacher', 'Анна Миронова', ['teacher', 'curator']],
        ['student', 'Алиса Белова', ['student']],
        ['student2', 'Илья Волков', ['student', 'leader']],
        ['admin', 'Алексей Морозов', ['admin']],
    ];
    $credentials = [];
    $db->beginTransaction();
    row($db, 'SELECT id FROM command_mutex WHERE id = 1 FOR UPDATE');
    foreach ($users as [$id, $name, $roles]) {
        if (row($db, 'SELECT id FROM users WHERE id = ?', [$id])) continue;
        $password = bin2hex(random_bytes(10));
        execute_sql($db, 'INSERT INTO users (id, name, email, password_hash) VALUES (?, ?, ?, ?)', [$id, $name, "$id@example.test", password_hash($password, PASSWORD_DEFAULT)]);
        foreach ($roles as $role) execute_sql($db, 'INSERT INTO user_roles (user_id, role) VALUES (?, ?)', [$id, $role]);
        $credentials[] = "$id@example.test\t$password";
    }
    execute_sql($db, "INSERT IGNORE INTO study_groups (id, name, faculty, curator_id, leader_id, status) VALUES ('g1', 'ИВТ-24-1', 'Информатика', 'teacher', 'student2', 'active')");
    foreach (['student', 'student2'] as $id) execute_sql($db, "INSERT IGNORE INTO group_memberships (user_id, group_id) VALUES (?, 'g1')", [$id]);
    $db->commit();
    if ($credentials) {
        $directory = dirname(__DIR__) . '/.local';
        if (!is_dir($directory)) mkdir($directory, 0700, true);
        $path = $directory . '/pilot-accounts.txt';
        file_put_contents($path, implode(PHP_EOL, $credentials) . PHP_EOL, FILE_APPEND | LOCK_EX);
        chmod($path, 0600);
        echo "Тестовые учётки созданы. Пароли: .local/pilot-accounts.txt (не публиковать).\n";
    } else {
        echo "Учётки уже существуют; данные и пароли сохранены.\n";
    }
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR, 'Seed failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
