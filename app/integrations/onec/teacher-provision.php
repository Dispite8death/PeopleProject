<?php
declare(strict_types=1);
require_once __DIR__ . '/mapping.php';

/**
 * Получает/создаёт внешнего автора под общей блокировкой даже при первом запросе списка.
 * @param PDO $db БД событий. @param array $settings source/provisionPolicy/_trustedInstructorName после Bearer/JSON validation.
 * @param string $externalId Канонический platform UUID/разрешённый adapter ID.
 * @return string Внутренний users.id. Не открывает веб-сессию, не выдаёт admin или пароль/почту.
 * @throws ApiProblem При отключённом профиле/неразрешённой политике; исключение откатывает только свою транзакцию.
 */
function onec_teacher_resolve(PDO $db, array $settings, string $externalId): string
{
    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        row($db, 'SELECT id FROM command_mutex WHERE id=1 FOR UPDATE');
        $mapping = row($db, 'SELECT m.user_id,m.origin_owned,u.name,u.directory_enabled FROM onec_teacher_identities m
            JOIN users u ON u.id=m.user_id WHERE m.source_id=? AND m.platform_user_id=?', [$settings['source'], $externalId]);
        if ($mapping && !(bool)$mapping['directory_enabled']) problem(422, 'ONEC_IDENTITY_REVOKED', 'Доступ профиля отозван.');
        if (!$mapping) {
            $id = onec_teacher_provision($db, $settings, $externalId);
        } else {
            $id = $mapping['user_id'];
            if (($settings['provisionPolicy'] ?? '') === 'explicit-bindings') onec_teacher_require_local_role($db, $id);
            onec_teacher_sync_name($db, $settings, $mapping);
        }
        if ($own) $db->commit();
        return $id;
    } catch (Throwable $error) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

/**
 * Создаёт только отдельный external-only профиль нового UUID, не сопоставляя совпавшие ФИО/почту.
 * @param PDO $db БД под mutex. @param array $settings Политика и проверенное серверное ФИО.
 * @param string $externalId UUID. @return string Новый внутренний ID; email=NULL, active=0, неизвестный случайный хеш.
 * @throws ApiProblem Если provisionPolicy не admitted-platform-users; ни писем, ни ссылок активации не выдаёт.
 */
function onec_teacher_provision(PDO $db, array $settings, string $externalId): string
{
    $name = $settings['_trustedInstructorName'] ?? null;
    if (($settings['provisionPolicy'] ?? '') !== 'admitted-platform-users' || !is_string($name) || $name === '') {
        problem(422, 'ONEC_IDENTITY_MAPPING_REQUIRED', 'Пользователь 1С не связан с профилем автора.');
    }
    $id = new_id();
    execute_sql($db, 'INSERT INTO users(id,name,email,password_hash,active,directory_enabled) VALUES(?,?,NULL,?,0,1)',
        [$id, $name, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT)]);
    execute_sql($db, "INSERT INTO user_roles(user_id,role) VALUES(?,'teacher')", [$id]);
    $kind = preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $externalId) ? 'uuid' : 'adapter';
    execute_sql($db, 'INSERT INTO onec_teacher_identities(source_id,platform_user_id,user_id,identity_kind,origin_owned) VALUES(?,?,?,?,1)',
        [$settings['source'], $externalId, $id, $kind]);
    return $id;
}

/**
 * Обновляет display name исключительно у своего auto-profile, пока он не привязан к каталогу и не стал admin.
 * @param PDO $db БД под mutex. @param array $settings Проверенное _trustedInstructorName. @param array $mapping Owned/user/name.
 * @return void Не меняет локальные/CLI-bound профили, email, роли, пароль и флаги доступа.
 */
function onec_teacher_sync_name(PDO $db, array $settings, array $mapping): void
{
    $name = $settings['_trustedInstructorName'] ?? null;
    if (!(bool)$mapping['origin_owned'] || !is_string($name) || $name === $mapping['name']) return;
    if (row($db, "SELECT role FROM user_roles WHERE user_id=? AND role='admin'", [$mapping['user_id']])
        || row($db, 'SELECT user_id FROM directory_users WHERE user_id=?', [$mapping['user_id']])) return;
    execute_sql($db, 'UPDATE users SET name=? WHERE id=?', [$name, $mapping['user_id']]);
}

/**
 * В альтернативной политике explicit-bindings проверяет прежнюю локальную роль; admitted-platform-users доверяет допуску платформы.
 * @param PDO $db БД. @param string $id Уже связанный внутренний ID. @return void Не выдаёт/не возвращает admin.
 * @throws ApiProblem 403 если роль teacher не назначена/отозвана при ручной политике.
 */
function onec_teacher_require_local_role(PDO $db, string $id): void
{
    if (!row($db, "SELECT role FROM user_roles WHERE user_id=? AND role='teacher'", [$id])) {
        problem(403, 'FORBIDDEN', 'Роль преподавателя отозвана или не назначена.');
    }
}
