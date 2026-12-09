<?php
declare(strict_types=1);

/** Сессии, проверка учётки и вход в веб-портал. Внутренний модуль «identity»; загружается фасадом ../auth.php. */

/**
 * Собирает безопасное представление учётки: имя, email, роли, текущую группу и признак активации, без хеша пароля.
 *
 * Читает: group_memberships, user_roles, users.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $user Прочитанная сервером запись users; хеш пароля не включается в ответ.
 * @return array{id:string,name:string,email:string,roles:array,groupId:?string,active:bool,directoryEnabled?:bool} Безопасное представление учётки; directoryEnabled добавляется только в профиле sdo.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function user_view(PDO $db, array $user): array
{
    $roles = array_column(rows($db, 'SELECT role FROM user_roles WHERE user_id = ? ORDER BY role', [$user['id']]), 'role');
    $membership = row($db, 'SELECT group_id FROM group_memberships WHERE user_id = ?', [$user['id']]);
    $active = array_key_exists('active', $user) ? (bool)$user['active']
        : (bool)(row($db, 'SELECT active FROM users WHERE id = ?', [$user['id']])['active'] ?? false);
    $view = [
        'id' => $user['id'], 'name' => $user['name'], 'email' => $user['email'] ?? '',
        'roles' => $roles, 'groupId' => $membership['group_id'] ?? null, 'active' => $active,
    ];
    if ((app_config()['portal']['mode'] ?? 'legacy') === 'sdo') {
        $enabled = array_key_exists('directory_enabled', $user) ? $user['directory_enabled'] : (row($db, 'SELECT directory_enabled FROM users WHERE id = ?', [$user['id']])['directory_enabled'] ?? false);
        $view['directoryEnabled'] = (bool)$enabled;
    }
    return $view;
}

/**
 * Заново проверяет существование, активность, разрешение каталога и версию сессии, затем допускает пользователя в портал.
 *
 * Читает: users. Работает с текущей PHP-сессией.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @return array{id:string,name:string,email:string,roles:array,groupId:?string,active:bool,directoryEnabled?:bool} Актуальная разрешённая учётка сессии; в sdo дополнена доступностью каталога.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function current_user(PDO $db): array
{
    $user = isset($_SESSION['user_id'])
        ? row($db, 'SELECT id, name, email, active, directory_enabled, session_version FROM users WHERE id = ? AND active = 1 AND directory_enabled = 1', [$_SESSION['user_id']])
        : null;
    if (!$user || (int)$user['session_version'] !== (int)($_SESSION['session_version'] ?? 1)) {
        unset($_SESSION['user_id']);
        problem(401, 'UNAUTHORIZED', 'Необходимо войти.');
    }
    $viewer = user_view($db, $user);
    require_portal_access($viewer);
    return $viewer;
}

/**
 * Отклоняет действие, если в актуальном списке ролей пользователя нет требуемой роли.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $viewer Проверенная учётка: id, name, email, roles, groupId и active; роли не берутся из тела запроса.
 * @param string $role Код роли teacher/student/curator/leader/admin, проверяемый по актуальной БД.
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function require_role(array $viewer, string $role): void
{
    if (!in_array($role, $viewer['roles'], true)) {
        problem(403, 'FORBIDDEN', 'Недостаточно прав.');
    }
}

/**
 * В профиле sdo допускает веб-вход только администратору, студенту, куратору или старосте; teacher-only направляет в 1С.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $viewer Проверенная учётка: id, name, email, roles, groupId и active; роли не берутся из тела запроса.
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function require_portal_access(array $viewer): void
{
    if ((app_config()['portal']['mode'] ?? 'legacy') !== 'sdo') return;
    if (array_intersect(['admin', 'student', 'curator', 'leader'], $viewer['roles'])) return;
    problem(403, 'EXTERNAL_TEACHER_PORTAL', 'Заявки преподавателей создаются в 1С. Веб-кабинет доступен студентам, кураторам и администраторам.');
}
