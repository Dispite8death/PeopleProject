<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !getenv('POKEMON_CONFIG')) exit(1);
require dirname(__DIR__) . '/app/database.php';
require dirname(__DIR__) . '/app/backend/support.php';
$config = app_config();
if (!str_ends_with($config['database']['name'], '_test')) {
    throw new RuntimeException('Тестовая БД должна оканчиваться на _test.');
}
$db = database();
$action = $argv[1] ?? '';
if ($action === 'prepare') {
    // Только выделенная БД *_test. Учитываем новые зависимые таблицы интеграций,
    // не меняя историю миграций и строку общей блокировки.
    $db->exec('SET FOREIGN_KEY_CHECKS=0');
    try {
        foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (in_array($table, ['schema_migrations', 'command_mutex'], true)) continue;
            $db->exec('DELETE FROM `' . str_replace('`', '``', $table) . '`');
        }
    } finally {
        $db->exec('SET FOREIGN_KEY_CHECKS=1');
    }
    foreach (['idempotency_results', 'invitations', 'group_approvals', 'requests', 'group_memberships', 'study_groups', 'user_roles', 'users', 'login_attempts'] as $table) {
        $db->exec("DELETE FROM $table");
    }
    foreach ([
        ['teacher', ['teacher', 'curator']], ['student', ['student']],
        ['student2', ['student', 'leader']], ['outsider', ['student']], ['admin', ['admin']],
    ] as [$id, $roles]) {
        execute_sql($db, 'INSERT INTO users (id, name, email, password_hash) VALUES (?, ?, ?, ?)', [$id, $id, "$id@example.test", password_hash('test-only-password', PASSWORD_DEFAULT)]);
        foreach ($roles as $role) execute_sql($db, 'INSERT INTO user_roles (user_id, role) VALUES (?, ?)', [$id, $role]);
    }
    execute_sql($db, "INSERT INTO study_groups (id, name, faculty, curator_id, leader_id, status) VALUES ('g1', 'ИВТ', '', 'teacher', 'student2', 'active')");
    foreach (['student', 'student2'] as $id) execute_sql($db, "INSERT INTO group_memberships (user_id, group_id) VALUES (?, 'g1')", [$id]);
 } elseif ($action === 'activate-user') {
    execute_sql($db, 'UPDATE users SET active = 1, password_hash = ?, session_version = session_version + 1 WHERE id = ?', [password_hash('test-only-password', PASSWORD_DEFAULT), $argv[2]]);
} elseif ($action === 'stale-role-snapshot') {
    require_once dirname(__DIR__) . '/app/backend/service.php';
    require_once dirname(__DIR__) . '/API/V1/student-tasks.php';
    $admin = row($db, 'SELECT * FROM users WHERE id = ?', ['admin']);
    $viewer = user_view($db, $admin);
    $_SESSION = ['user_id' => 'admin', 'session_version' => $admin['session_version']];
    execute_sql($db, 'DELETE FROM user_roles WHERE user_id = ? AND role = ?', ['admin', 'admin']);
    $rejected = false;
    try {
        $service = new WorkspaceService($db, $viewer);
        $service->command('stale-admin-check', hash('sha256', 'stale-admin-check'), 200,
            fn() => saveUser($service, 'student', ['name' => 'Не сохранять']));
    } catch (ApiProblem $error) {
        $rejected = $error->status === 403 && $error->errorCode === 'FORBIDDEN';
    } finally {
        execute_sql($db, 'INSERT IGNORE INTO user_roles (user_id, role) VALUES (?, ?)', ['admin', 'admin']);
    }
    if (!$rejected || row($db, 'SELECT name FROM users WHERE id = ?', ['student'])['name'] !== 'student') {
        throw new RuntimeException('Команда использовала устаревшие полномочия.');
    }
} elseif ($action === 'revoke-sessions') {
    execute_sql($db, 'UPDATE users SET session_version = session_version + 1 WHERE id = ?', [$argv[2]]);
} elseif ($action === 'before-migration') {
    $db->exec('ALTER TABLE requests DROP COLUMN updated_at');
    $db->exec("DELETE FROM schema_migrations WHERE version = '002_request_updated_at.sql'");
} elseif ($action === 'after-migration') {
    $missing = $db->query('SELECT COUNT(*) FROM requests WHERE updated_at IS NULL OR updated_at <> created_at')->fetchColumn();
    if ((int)$missing !== 0 || (int)$db->query('SELECT COUNT(*) FROM requests')->fetchColumn() < 1) throw new RuntimeException('Данные миграции не сохранены.');
 } elseif ($action === 'restore-backup') {
    $path = realpath($argv[2]);
    $directory = realpath(dirname(__DIR__) . '/dumps');
    if (!$path || !str_starts_with($path, $directory . DIRECTORY_SEPARATOR)) throw new RuntimeException('Только собственный дамп.');
    $db->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $db->exec('DROP TABLE `' . str_replace('`', '``', $table) . '`');
    }
    $db->exec(file_get_contents($path));
    $db->exec('SET FOREIGN_KEY_CHECKS=1');
} elseif ($action === 'expire-session') {
    // Настоящий файл сессии тестового браузера, только в выделенной тестовой директории.
    session_name('pokemon_session');
    session_id($argv[2]);
    session_start();
    $_SESSION['last_seen'] = time() - 1801;
    session_write_close();
} else {
    throw new RuntimeException('Неизвестное действие fixture.');
}
echo "$action: OK\n";
