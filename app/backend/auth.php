<?php
declare(strict_types=1);
require_once __DIR__ . '/support.php';

function start_app_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', '28800');
    session_name('pokemon_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
    $now = time();
    if (isset($_SESSION['user_id']) && (
        $now - ($_SESSION['last_seen'] ?? 0) >= 1800 ||
        $now - ($_SESSION['started_at'] ?? 0) >= 28800
    )) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    if (isset($_SESSION['user_id'])) {
        $_SESSION['last_seen'] = $now;
    }
}

function check_csrf(): void
{
    if (!hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        problem(403, 'CSRF_FAILED', 'Обновите страницу и повторите действие.');
    }
}

function user_view(PDO $db, array $user): array
{
    $roles = array_column(rows($db, 'SELECT role FROM user_roles WHERE user_id = ? ORDER BY role', [$user['id']]), 'role');
    $membership = row($db, 'SELECT group_id FROM group_memberships WHERE user_id = ?', [$user['id']]);
    $active = array_key_exists('active', $user) ? (bool)$user['active']
        : (bool)(row($db, 'SELECT active FROM users WHERE id = ?', [$user['id']])['active'] ?? false);
    return [
        'id' => $user['id'], 'name' => $user['name'], 'email' => $user['email'],
        'roles' => $roles, 'groupId' => $membership['group_id'] ?? null, 'active' => $active,
    ];
}

function current_user(PDO $db): array
{
    $user = isset($_SESSION['user_id'])
        ? row($db, 'SELECT id, name, email, active, session_version FROM users WHERE id = ? AND active = 1', [$_SESSION['user_id']])
        : null;
    if (!$user || (int)$user['session_version'] !== (int)($_SESSION['session_version'] ?? 1)) {
        unset($_SESSION['user_id']);
        problem(401, 'UNAUTHORIZED', 'Необходимо войти.');
    }
    return user_view($db, $user);
}

function require_role(array $viewer, string $role): void
{
    if (!in_array($role, $viewer['roles'], true)) {
        problem(403, 'FORBIDDEN', 'Недостаточно прав.');
    }
}

function login_user(PDO $db, array $input): array
{
    $email = mb_strtolower(text_field($input, 'email', 254));
    $password = $input['password'] ?? '';
    if (!is_string($password) || strlen($password) > 1024) {
        problem(422, 'VALIDATION_ERROR', 'Некорректный пароль.');
    }
    // Два независимых лимита: адрес источника и email. Счётчик включает
    // неудачи и выполняемые проверки, чтобы параллельный перебор не обошёл лимит.
    // Успешный вход ниже освобождает только свою попытку, не стирая чужие неудачи.
    $buckets = [hash('sha256', 'ip:' . ($_SERVER['REMOTE_ADDR'] ?? '')), hash('sha256', 'email:' . $email)];
    $reservations = [];
    $db->beginTransaction();
    try {
        foreach ($buckets as $bucket) {
            $now = time();
            // UPSERT сразу берёт write-lock существующего bucket. INSERT IGNORE
            // сначала даёт shared-lock: параллельные SELECT FOR UPDATE могут deadlock.
            execute_sql($db, 'INSERT INTO login_attempts (bucket, attempts, window_started) VALUES (?, 0, ?) ON DUPLICATE KEY UPDATE bucket = VALUES(bucket)', [$bucket, $now]);
            $attempt = row($db, 'SELECT * FROM login_attempts WHERE bucket = ? FOR UPDATE', [$bucket]);
            if ($now - (int)$attempt['window_started'] >= 900) {
                execute_sql($db, 'UPDATE login_attempts SET attempts = 0, window_started = ? WHERE bucket = ?', [$now, $bucket]);
                $attempt['window_started'] = $now;
            } elseif ((int)$attempt['attempts'] >= 20) {
                problem(429, 'TOO_MANY_ATTEMPTS', 'Слишком много попыток. Повторите через 15 минут.');
            }
            execute_sql($db, 'UPDATE login_attempts SET attempts = attempts + 1 WHERE bucket = ?', [$bucket]);
            $reservations[$bucket] = (int)$attempt['window_started'];
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    $user = row($db, 'SELECT * FROM users WHERE email = ?', [$email]);
    // Фиктивный хеш нужен, чтобы неизвестный email тоже проходил password_verify.
    $hash = $user['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
    if (!password_verify($password, $hash) || !$user || !(bool)$user['active']) {
        problem(401, 'INVALID_CREDENTIALS', 'Неверный email или пароль.');
    }
    $db->beginTransaction();
    try {
        foreach ($reservations as $bucket => $windowStarted) {
            // UPDATE берёт блокировку строки. Если за время password_verify
            // началось другое окно, его счётчик не принадлежит этой попытке.
            execute_sql($db, 'UPDATE login_attempts SET attempts = attempts - 1 WHERE bucket = ? AND window_started = ? AND attempts > 0', [$bucket, $windowStarted]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    session_regenerate_id(true);
    $_SESSION = [
        'user_id' => $user['id'], 'started_at' => time(), 'last_seen' => time(),
        'session_version' => (int)$user['session_version'],
        'csrf' => bin2hex(random_bytes(32)),
    ];
    return ['viewer' => user_view($db, $user), 'csrfToken' => $_SESSION['csrf']];
}
