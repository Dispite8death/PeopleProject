<?php
declare(strict_types=1);

/** Сессии, проверка учётки и вход в веб-портал. Внутренний модуль «session»; загружается фасадом ../auth.php. */

/**
 * Открывает защищённую PHP-сессию и проверяет пределы бездействия и общего времени входа.
 *
 * Работает с текущей PHP-сессией.
 *
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 */
function start_app_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', '28800');
    session_name((app_config()['portal']['mode'] ?? 'legacy') === 'sdo' ? 'pokemon_sdo_session' : 'pokemon_session');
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

/**
 * Сравнивает CSRF из заголовка с текущей сессией и запрещает неподтверждённое изменение.
 *
 * Работает с текущей PHP-сессией.
 *
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function check_csrf(): void
{
    if (!hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        problem(403, 'CSRF_FAILED', 'Обновите страницу и повторите действие.');
    }
}

/**
 * Повторно читает разрешённую учётку, проверяет доступ к порталу и создаёт новую сессию с отдельным CSRF.
 *
 * Читает: users. Работает с текущей PHP-сессией.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $user Прочитанная сервером запись users; хеш пароля не включается в ответ.
 * @return array{viewer:array,csrfToken:string} Учётка и CSRF новой защищённой сессии.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function auth_establish_session(PDO $db, array $user): array
{
    $current = row($db, 'SELECT * FROM users WHERE id = ? AND active = 1 AND directory_enabled = 1', [$user['id']]);
    if (!$current) problem(401, 'UNAUTHORIZED', 'Учётная запись неактивна или отключена университетом.');
    $viewer = user_view($db, $current);
    require_portal_access($viewer);
    session_regenerate_id(true);
    $_SESSION = [
        'user_id' => $current['id'], 'started_at' => time(), 'last_seen' => time(),
        'session_version' => (int)$current['session_version'], 'csrf' => bin2hex(random_bytes(32)),
    ];
    return ['viewer' => $viewer, 'csrfToken' => $_SESSION['csrf']];
}
