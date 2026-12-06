<?php
declare(strict_types=1);
require_once __DIR__ . '/plan.php';
require_once dirname(__DIR__, 3) . '/API/V1/student-tasks.php';

/**
 * Сохраняет одну группу по внешнему ID; новая группа всегда без выдуманного старосты.
 * @param PDO $db БД приложения в уже открытой общей транзакции.
 * @param string $provider Источник справочника.
 * @param array<string,mixed> $group Проверенная запись externalId/name/faculty.
 * @return string Внутренний group_id; местное руководство группы не изменяется.
 */
function directory_write_group(PDO $db, string $provider, array $group): string
{
    $mapping = row($db, 'SELECT group_id FROM directory_groups WHERE provider_id=? AND external_id=?', [$provider, $group['externalId']]);
    $id = $mapping['group_id'] ?? new_id();
    if ($mapping) {
        execute_sql($db, 'UPDATE study_groups SET name=?,faculty=? WHERE id=?', [$group['name'], $group['faculty'], $id]);
    } else {
        execute_sql($db, "INSERT INTO study_groups(id,name,faculty,status) VALUES(?,?,?,'draft')", [$id, $group['name'], $group['faculty']]);
    }
    execute_sql($db, 'INSERT INTO directory_groups(provider_id,external_id,group_id,source_hash) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE source_hash=VALUES(source_hash),last_seen_at=UTC_TIMESTAMP()',
        [$provider, $group['externalId'], $id, integration_hash($group)]);
    return $id;
}

/**
 * Обновляет принадлежащего источнику человека через общие бизнес-проверки saveUser.
 * @param WorkspaceService $service Сервис действующего администратора, транзакция уже открыта.
 * @param string $provider Источник справочника.
 * @param array<string,mixed> $person Проверенные реквизиты; пароль источника отсутствует.
 * @return string Внутренний user_id. Новому человеку не отправляется письмо/пароль.
 * @throws ApiProblem При конфликте ролей, участий или назначений; откатывается весь импорт.
 */
function directory_write_user(WorkspaceService $service, string $provider, array $person): string
{
    $db = $service->db;
    $mapping = row($db, 'SELECT user_id FROM directory_users WHERE provider_id=? AND external_id=?', [$provider, $person['externalId']]);
    if ($mapping && row($db, "SELECT user_id FROM user_roles WHERE user_id=? AND role='admin'", [$mapping['user_id']])) {
        execute_sql($db, 'UPDATE directory_users SET last_seen_at=UTC_TIMESTAMP() WHERE user_id=?', [$mapping['user_id']]);
        return $mapping['user_id'];
    }
    $groupId = directory_person_group($db, $provider, $person['groupExternalId']);
    $roles = $person['roles'];
    if ($mapping) {
        $local = array_column(rows($db, 'SELECT role FROM user_roles WHERE user_id=?', [$mapping['user_id']]), 'role');
        $roles = array_values(array_unique(array_merge($roles, array_intersect($local, ['admin', 'leader']))));
    }
    $view = saveUser($service, $mapping['user_id'] ?? null, ['name' => $person['name'], 'email' => $person['email'], 'roles' => $roles, 'groupId' => $groupId]);
    $enabled = (int)$person['enabled'];
    execute_sql($db, 'UPDATE users SET session_version=session_version+IF(directory_enabled<>?,1,0),directory_enabled=? WHERE id=?', [$enabled, $enabled, $view['id']]);
    execute_sql($db, 'INSERT INTO directory_users(provider_id,external_id,user_id,login_id,source_hash) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE login_id=VALUES(login_id),source_hash=VALUES(source_hash),last_seen_at=UTC_TIMESTAMP()',
        [$provider, $person['externalId'], $view['id'], $person['login'], integration_hash($person)]);
    return $view['id'];
}

/**
 * Находит группу студента по внешней привязке, а не по похожему названию.
 * @param PDO $db БД приложения после обработки групп этой выгрузки.
 * @param string $provider Источник внешнего ID.
 * @param ?string $externalId Внешняя группа; null для человека без членства.
 * @return ?string Внутренний ID либо null.
 * @throws ApiProblem 422, если привязка группы отсутствует.
 */
function directory_person_group(PDO $db, string $provider, ?string $externalId): ?string
{
    if ($externalId === null) return null;
    $mapping = row($db, 'SELECT group_id FROM directory_groups WHERE provider_id=? AND external_id=?', [$provider, $externalId]);
    if (!$mapping) problem(422, 'DIRECTORY_MAPPING_REQUIRED', 'Группа не связана с источником.');
    return $mapping['group_id'];
}
