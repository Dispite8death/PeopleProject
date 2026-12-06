<?php
declare(strict_types=1);
require_once __DIR__ . '/validate.php';

/**
 * Явно связывает ранее созданный объект после проверки администратором.
 * @param WorkspaceService $service Действующий admin в command() транзакции.
 * @param array<string,mixed> $input provider/kind/externalId/localId/login?/confirm=true.
 * @return array<string,string> Привязка без паролей и персональных реквизитов.
 * @throws ApiProblem 422/409, если объект/подтверждение отсутствует или уже связан иначе.
 * Не меняет роли, пароль, активность, старосту, расписание или членство.
 */
function directory_bind(WorkspaceService $service, array $input): array
{
    require_role($service->viewer, 'admin');
    reject_unknown_fields($input, ['provider', 'kind', 'externalId', 'localId', 'login', 'confirm']);
    if (!$service->db->inTransaction()) throw new LogicException('Binding requires command transaction.');
    if (($input['confirm'] ?? false) !== true || !in_array($input['kind'] ?? null, ['user', 'group'], true)) {
        problem(422, 'VALIDATION_ERROR', 'Выберите kind=user/group и подтвердите привязку confirm=true.');
    }
    $provider = integration_id($input['provider'] ?? null, 'provider', 64);
    $external = integration_id($input['externalId'] ?? null, 'externalId');
    $local = integration_id($input['localId'] ?? null, 'localId', 36);
    $kind = $input['kind'];
    $table = $kind === 'user' ? 'directory_users' : 'directory_groups';
    $column = $kind === 'user' ? 'user_id' : 'group_id';
    $target = $kind === 'user' ? 'users' : 'study_groups';
    if (!row($service->db, "SELECT id FROM $target WHERE id=?", [$local])) problem(422, 'NOT_FOUND', 'Локальный объект не найден.');
    $current = row($service->db, "SELECT provider_id,external_id,$column FROM $table WHERE (provider_id=? AND external_id=?) OR $column=?", [$provider, $external, $local]);
    if ($current && ($current['provider_id'] !== $provider || $current['external_id'] !== $external || $current[$column] !== $local)) {
        problem(409, 'DIRECTORY_CONFLICT', 'Одна из сторон уже связана иначе. Автоматическая перепривязка запрещена.');
    }
    execute_sql($service->db, 'INSERT IGNORE INTO directory_sources(id,label) VALUES(?,?)', [$provider, $provider]);
    if ($kind === 'user') directory_bind_user($service->db, $provider, $external, $local, $input['login'] ?? $external);
    else execute_sql($service->db, 'INSERT IGNORE INTO directory_groups(provider_id,external_id,group_id,source_hash) VALUES(?,?,?,?)', [$provider, $external, $local, integration_hash($input)]);
    return ['provider' => $provider, 'kind' => $kind, 'externalId' => $external, 'localId' => $local];
}

/**
 * Записывает однозначную привязку внешнего логина существующей учётки.
 * @param PDO $db БД под общей блокировкой.
 * @param string $provider Источник личности.
 * @param string $external Внешний устойчивый ID человека.
 * @param string $local Существующий user_id.
 * @param mixed $login Подтверждённый администратором логин; CAS - только один возможный потребитель.
 * @return void Записывает только связь; уникальность защищена и SQL-ограничением.
 * @throws ApiProblem 409, если login принадлежит другой учётке.
 */
function directory_bind_user(PDO $db, string $provider, string $external, string $local, mixed $login): void
{
    $login = integration_id($login, 'login');
    $taken = row($db, 'SELECT user_id FROM directory_users WHERE provider_id=? AND login_id=?', [$provider, $login]);
    if ($taken && $taken['user_id'] !== $local) problem(409, 'DIRECTORY_CONFLICT', 'Внешний логин уже связан с другой учёткой.');
    execute_sql($db, 'INSERT IGNORE INTO directory_users(provider_id,external_id,user_id,login_id,source_hash) VALUES(?,?,?,?,?)', [$provider, $external, $local, $login, integration_hash(['manual' => $local])]);
}
