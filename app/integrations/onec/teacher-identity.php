<?php
declare(strict_types=1);
require_once __DIR__ . '/mapping.php';
require_once __DIR__ . '/teacher-provision.php';

/**
 * Канонизирует UUID платформенного пользователя; нестандартный ID возможен только при явном разрешении адаптера.
 * @param mixed $value UUID строкой, не пользователь/ссылка справочника/ФИО. @param bool $allowAdapter Разрешение закрытого конфига.
 * @return string UUID в нижнем регистре либо явно разрешённый стабильный adapter ID без изменения регистра.
 * @throws ApiProblem 422 при неверном формате; не ищет человека по email/имени.
 */
function onec_teacher_platform_id(mixed $value, bool $allowAdapter = false): string
{
    $id = integration_id($value, 'instructorExternalId');
    if ($id === '00000000-0000-0000-0000-000000000000') problem(422, 'VALIDATION_ERROR', 'Текущий пользователь платформы 1С не определён.');
    if (preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/Di', $id)) return strtolower($id);
    if ($allowAdapter) return $id;
    problem(422, 'VALIDATION_ERROR', 'Нужен UUID текущего пользователя платформы 1С.');
}

/**
 * Подтверждает teacher по отдельной 1С-привязке, не занимая UNIQUE directory_users.user_id.
 * @param PDO $db БД. @param array $settings Серверный source. @param string $externalId Канонический UUID/adapter ID.
 * @return array Минимальный service viewer: id/teacher/active=true/directoryEnabled=true/groupId=null.
 * active здесь означает внешний доступ: локальный пароль не активируется. Роли admin/ПДн наружу не передаются.
 * @throws ApiProblem 422 при отозванной/неразрешённой привязке; teacherrole проверяется только при explicit-bindings.
 */
function onec_teacher_identity(PDO $db, array $settings, string $externalId): array
{
    $id = onec_teacher_resolve($db, $settings, $externalId);
    return ['id' => $id, 'roles' => ['teacher'], 'active' => true, 'directoryEnabled' => true, 'groupId' => null];
}

/**
 * Операторская привязка к уже существующему teacher; вызывается закрытым CLI, не HTTP.
 * @param PDO $db БД. @param string $source Отдельная информационная база/источник 1С.
 * @param string $platformUserId UUID либо явно разрешённый CLI adapter ID. @param string $userId Внутренний existing users.id.
 * @param bool $allowAdapter Явный CLI-флаг для нестандартного идентификатора.
 * @return array Без ФИО/контактов: source/platformUserId/userId/identityKind/status. Не создаёт профиль/роли/пароль.
 * @throws ApiProblem При неизвестном teacher, disabled каталоге или попытке перепривязать чужое соответствие.
 */
function onec_teacher_bind(PDO $db, string $source, string $platformUserId, string $userId, bool $allowAdapter = false): array
{
    $source = integration_id($source, 'source', 64);
    $platformUserId = onec_teacher_platform_id($platformUserId, $allowAdapter);
    $userId = integration_id($userId, 'userId', 36);
    $kind = preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $platformUserId) ? 'uuid' : 'adapter';
    $db->beginTransaction();
    try {
        row($db, 'SELECT id FROM command_mutex WHERE id=1 FOR UPDATE');
        if (!row($db, 'SELECT id FROM users WHERE id=? AND directory_enabled=1', [$userId])) problem(422, 'LOCAL_TEACHER_REQUIRED', 'Нужен существующий разрешённый профиль преподавателя.');
        if (!row($db, "SELECT role FROM user_roles WHERE user_id=? AND role='teacher'", [$userId])) problem(403, 'FORBIDDEN', 'Нужна существующая роль teacher.');
        $old = row($db, 'SELECT user_id FROM onec_teacher_identities WHERE source_id=? AND platform_user_id=?', [$source, $platformUserId]);
        if ($old && $old['user_id'] !== $userId) problem(409, 'IDENTITY_ALREADY_BOUND', 'Эта учётная запись 1С уже связана с другим профилем.');
        if (!$old) execute_sql($db, 'INSERT INTO onec_teacher_identities(source_id,platform_user_id,user_id,identity_kind) VALUES(?,?,?,?)', [$source, $platformUserId, $userId, $kind]);
        $db->commit();
        return ['source' => $source, 'platformUserId' => $platformUserId, 'userId' => $userId, 'identityKind' => $kind, 'status' => $old ? 'existing' : 'created'];
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}
