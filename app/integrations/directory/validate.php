<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/common/settings.php';

/**
 * Проверяет каноническую выгрузку справочника, не обращаясь к БД и не меняя учётки.
 * @param array<string,mixed> $document schemaVersion/provider/snapshotId/generatedAt/complete/groups/users.
 * @return array<string,mixed> Нормализованные группы и люди, пригодные для preview.
 * @throws ApiProblem 422 при неподдерживаемой версии, дубликатах или ошибках полей.
 */
function directory_validate(array $document): array
{
    reject_unknown_fields($document, ['schemaVersion', 'provider', 'snapshotId', 'generatedAt', 'complete', 'groups', 'users']);
    if (($document['schemaVersion'] ?? null) !== 1 || !is_bool($document['complete'] ?? null)) {
        problem(422, 'VALIDATION_ERROR', 'Нужны schemaVersion=1 и явный complete=true/false.');
    }
    $provider = integration_id($document['provider'] ?? null, 'provider', 64);
    $snapshot = integration_id($document['snapshotId'] ?? null, 'snapshotId');
    $generated = utc_date($document, 'generatedAt');
    $groups = directory_list($document['groups'] ?? null, 'groups');
    $users = directory_list($document['users'] ?? null, 'users');
    $result = ['schemaVersion' => 1, 'provider' => $provider, 'snapshotId' => $snapshot,
        'generatedAt' => $generated, 'complete' => $document['complete'], 'groups' => [], 'users' => []];
    foreach ($groups as $item) $result['groups'][] = directory_validate_group($item);
    foreach ($users as $item) $result['users'][] = directory_validate_user($item);
    directory_require_unique($result['groups'], 'externalId', 'groups.externalId');
    directory_require_unique($result['groups'], 'name', 'groups.name', true);
    foreach (['externalId', 'login', 'email'] as $key) directory_require_unique($result['users'], $key, 'users.' . $key, $key === 'email');
    return $result;
}

/**
 * Ограничивает коллекции до нормализации, исключая объект вместо списка и чрезмерную память.
 * @param mixed $value Массив JSON из выгрузки.
 * @param string $field groups или users для ошибки поля.
 * @return array<int,array<string,mixed>> Не более 10000 записей-объектов.
 * @throws ApiProblem 422 при неверной форме массива.
 */
function directory_list(mixed $value, string $field): array
{
    if (!is_array($value) || !array_is_list($value) || count($value) > 10000) {
        problem(422, 'VALIDATION_ERROR', 'Ожидается список не более 10000 записей.', [$field => 'Неверная коллекция.']);
    }
    foreach ($value as $item) {
        if (!is_array($item) || array_is_list($item)) problem(422, 'VALIDATION_ERROR', 'Запись должна быть JSON-объектом.', [$field => 'Неверная запись.']);
    }
    return $value;
}

/**
 * Нормализует одну группу: только внешний ID, название и институт/факультет.
 * @param array<string,mixed> $item externalId/name/faculty; руководство назначают в приложении.
 * @return array{externalId:string,name:string,faculty:string} Проверенная запись группы.
 * @throws ApiProblem 422 при неизвестных полях или несоответствии ограничениям БД.
 */
function directory_validate_group(array $item): array
{
    reject_unknown_fields($item, ['externalId', 'name', 'faculty']);
    return ['externalId' => integration_id($item['externalId'] ?? null, 'groups.externalId'),
        'name' => text_field($item, 'name', 60), 'faculty' => text_field($item, 'faculty', 160, false)];
}

/**
 * Проверяет человека без импорта паролей и административных прав внешнего источника.
 * @param array<string,mixed> $item externalId/login/name/email/roles/groupExternalId/enabled.
 * @return array<string,mixed> Нормализованный профиль. enabled не означает заданный пароль.
 * @throws ApiProblem 422 при попытке передать пароль, admin/leader либо несовместимые роли.
 */
function directory_validate_user(array $item): array
{
    reject_unknown_fields($item, ['externalId', 'login', 'name', 'email', 'roles', 'groupExternalId', 'enabled']);
    $id = integration_id($item['externalId'] ?? null, 'users.externalId');
    $roles = directory_validate_roles($item['roles'] ?? null);
    $group = $item['groupExternalId'] ?? null;
    if ($group !== null) $group = integration_id($group, 'users.groupExternalId');
    if (in_array('student', $roles, true) && $group === null) problem(422, 'VALIDATION_ERROR', 'Студенту нужен groupExternalId.');
    $email = mb_strtolower(text_field($item, 'email', 254));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !is_bool($item['enabled'] ?? null)) {
        problem(422, 'VALIDATION_ERROR', 'Нужны корректный email и enabled=true/false.');
    }
    return ['externalId' => $id, 'login' => integration_id($item['login'] ?? $id, 'users.login'),
        'name' => text_field($item, 'name', 120), 'email' => $email, 'roles' => $roles,
        'groupExternalId' => $group, 'enabled' => $item['enabled']];
}

/**
 * Разрешает источнику только роли участия; локальные admin и leader не назначаются извне.
 * @param mixed $roles Список строк student/teacher/curator, от 1 до 2 элементов.
 * @return array<int,string> Уникальный отсортированный список ролей.
 * @throws ApiProblem 422 при неизвестной роли, дубликате или student+teacher/curator.
 */
function directory_validate_roles(mixed $roles): array
{
    if (!is_array($roles) || !array_is_list($roles) || !$roles || count($roles) > 2) {
        problem(422, 'VALIDATION_ERROR', 'Нужен непустой список ролей справочника.');
    }
    foreach ($roles as $role) {
        if (!is_string($role) || !in_array($role, ['student', 'teacher', 'curator'], true)) {
            problem(422, 'VALIDATION_ERROR', 'Справочник не может назначать эту роль.');
        }
    }
    if (count(array_unique($roles)) !== count($roles) || (in_array('student', $roles, true) && count($roles) > 1)) {
        problem(422, 'VALIDATION_ERROR', 'Несовместимые или повторяющиеся роли.');
    }
    sort($roles, SORT_STRING);
    return $roles;
}

/**
 * Находит дубликаты до начала импорта, включая email/названия без учёта регистра.
 * @param array<int,array<string,mixed>> $items Проверенные записи.
 * @param string $key Ключ, уникальный в коллекции.
 * @param string $field Поле для диагностической ошибки.
 * @param bool $fold Нужно ли сравнение Unicode без учёта регистра.
 * @return void Ничего не меняет при успехе.
 * @throws ApiProblem 422 при дублирующемся значении.
 */
function directory_require_unique(array $items, string $key, string $field, bool $fold = false): void
{
    $seen = [];
    foreach ($items as $item) {
        $value = $fold ? mb_strtolower($item[$key]) : $item[$key];
        if (isset($seen[$value])) problem(422, 'VALIDATION_ERROR', 'В выгрузке повторяются идентификаторы или реквизиты.', [$field => 'Устраните дубликаты.']);
        $seen[$value] = true;
    }
}
