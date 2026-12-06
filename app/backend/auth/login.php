<?php
declare(strict_types=1);

/** Сессии, проверка учётки и вход в веб-портал. Внутренний модуль «login»; загружается фасадом ../auth.php. */

/**
 * Проверяет email и пароль с лимитом попыток, затем создаёт новую сессию только разрешённому пользователю.
 *
 * Читает: users.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $input Объект {email:string,password:string}. Email обрезается и приводится к нижнему регистру; пароль передаётся без trim, не журналируется. Локальный вход проверяет активацию, каталог и разрешённые веб-роли профиля sdo.
 * @return array{viewer:array,csrfToken:string} Учётка и CSRF новой защищённой сессии.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function login_user(PDO $db, array $input): array
{
    $email = mb_strtolower(text_field($input, 'email', 254));
    $password = $input['password'] ?? '';
    if (!is_string($password) || strlen($password) > 1024) {
        problem(422, 'VALIDATION_ERROR', 'Некорректный пароль.');
    }
    $reservations = login_reserve_attempts($db, $email);
    $user = row($db, 'SELECT * FROM users WHERE email = ?', [$email]);
    $hash = $user['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
    if (!password_verify($password, $hash) || !$user || !(bool)$user['active'] || !(bool)($user['directory_enabled'] ?? true)) {
        problem(401, 'INVALID_CREDENTIALS', 'Неверный email или пароль.');
    }
    $viewer = user_view($db, $user);
    require_portal_access($viewer);
    login_release_attempts($db, $reservations);
    return auth_establish_session($db, $user);
}

/**
 * Резервирует попытку входа одновременно для IP и email; параллельные запросы не обходят лимит.
 *
 * Читает: login_attempts. Изменяет: login_attempts.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $email Email профиля в нормализованном регистре; не служит доказательством внешней личности.
 * @return array<string,int> Соответствие хеш bucket => Unix-начало окна только собственных IP/email-резервов.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function login_reserve_attempts(PDO $db, string $email): array
{
    $buckets = [hash('sha256', 'ip:' . ($_SERVER['REMOTE_ADDR'] ?? '')), hash('sha256', 'email:' . $email)];
    $reservations = [];
    $db->beginTransaction();
    try {
        foreach ($buckets as $bucket) {
            $now = time();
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
        return $reservations;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

/**
 * После успешной проверки освобождает только собственную резервацию, не стирая чужие неудачные попытки.
 *
 * Изменяет: login_attempts.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $reservations Собственные резервы попыток: bucket => начало 15-минутного окна.
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function login_release_attempts(PDO $db, array $reservations): void
{
    $db->beginTransaction();
    try {
        foreach ($reservations as $bucket => $windowStarted) {
            execute_sql($db, 'UPDATE login_attempts SET attempts = attempts - 1 WHERE bucket = ? AND window_started = ? AND attempts > 0', [$bucket, $windowStarted]);
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}
