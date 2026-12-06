<?php
declare(strict_types=1);
require_once __DIR__ . '/validate.php';
require_once __DIR__ . '/policy.php';

/**
 * Строит предварительный план: не связывает совпавшие email/имена автоматически.
 * @param PDO $db БД приложения, не БД университетской системы.
 * @param array<string,mixed> $document Канонический JSON, см. directory_validate().
 * @return array<string,mixed> hash/counts/groups/users/conflicts/missingPolicy; записи в БД не создаются.
 * @throws ApiProblem 422 при неверном документе.
 */
function directory_preview(PDO $db, array $document): array
{
    $doc = directory_validate($document);
    $plan = ['hash' => integration_hash($document), 'document' => $doc, 'groups' => [], 'users' => [],
        'conflicts' => [], 'missingPolicy' => 'retain', 'missingUsersRetained' => 0];
    foreach ($doc['groups'] as $group) $plan['groups'][] = directory_plan_group($db, $doc['provider'], $group);
    $groupIds = array_column($doc['groups'], 'externalId');
    foreach ($doc['users'] as $user) $plan['users'][] = directory_plan_user($db, $doc['provider'], $user, $groupIds);
    foreach (array_merge($plan['groups'], $plan['users']) as $item) {
        if ($item['conflict'] !== null) $plan['conflicts'][] = ['externalId' => $item['externalId'], 'reason' => $item['conflict']];
    }
    $known = rows($db, 'SELECT external_id FROM directory_users WHERE provider_id=?', [$doc['provider']]);
    $incoming = array_column($doc['users'], 'externalId');
    foreach ($known as $item) if (!in_array($item['external_id'], $incoming, true)) $plan['missingUsersRetained']++;
    $plan['counts'] = ['groups' => count($doc['groups']), 'users' => count($doc['users']),
        'conflicts' => count($plan['conflicts'])];
    return $plan;
}

/**
 * Определяет создание/обновление группы по постоянной внешней привязке.
 * @param PDO $db БД приложения.
 * @param string $provider Идентификатор источника.
 * @param array<string,mixed> $group Проверенные externalId/name/faculty.
 * @return array<string,mixed> План с groupId/action/conflict без изменения группы.
 */
function directory_plan_group(PDO $db, string $provider, array $group): array
{
    $mapped = row($db, 'SELECT group_id FROM directory_groups WHERE provider_id=? AND external_id=?', [$provider, $group['externalId']]);
    $existing = row($db, 'SELECT id FROM study_groups WHERE name=?', [$group['name']]);
    $conflict = $existing && (!$mapped || $existing['id'] !== $mapped['group_id'])
        ? 'Название уже занято: требуется явная привязка администратора.' : null;
    return ['externalId' => $group['externalId'], 'groupId' => $mapped['group_id'] ?? null,
        'action' => $mapped ? 'update' : 'create-draft', 'conflict' => $conflict, 'candidateLocalId' => $existing['id'] ?? null];
}

/**
 * Планирует пользователя; совпадение email никогда не доказывает право присвоить учётку.
 * @param PDO $db БД приложения.
 * @param string $provider Постоянный ключ источника.
 * @param array<string,mixed> $user Проверенный профиль человека.
 * @param array<int,string> $incomingGroups ID групп в этой же выгрузке.
 * @return array<string,mixed> externalId/userId/action/conflict для preview.
 */
function directory_plan_user(PDO $db, string $provider, array $user, array $incomingGroups): array
{
    $mapped = row($db, 'SELECT user_id FROM directory_users WHERE provider_id=? AND external_id=?', [$provider, $user['externalId']]);
    $emailOwner = row($db, 'SELECT id FROM users WHERE email=?', [$user['email']]);
    $loginOwner = row($db, 'SELECT user_id FROM directory_users WHERE provider_id=? AND login_id=?', [$provider, $user['login']]);
    $conflict = null;
    if ($emailOwner && (!$mapped || $emailOwner['id'] !== $mapped['user_id'])) $conflict = 'Email занят: требуется ручная привязка, автоматическое объединение запрещено.';
    if ($loginOwner && (!$mapped || $loginOwner['user_id'] !== $mapped['user_id'])) $conflict = 'Внешний login уже привязан к другой учётке.';
    if ($user['groupExternalId'] !== null && !in_array($user['groupExternalId'], $incomingGroups, true)) {
        $known = row($db, 'SELECT group_id FROM directory_groups WHERE provider_id=? AND external_id=?', [$provider, $user['groupExternalId']]);
        if (!$known) $conflict = 'Группа студента отсутствует и в выгрузке, и в ранее связанных группах.';
    }
    if ($mapped && $conflict === null) $conflict = directory_role_conflict($db, $mapped['user_id'], $user, $provider);
    $protected = $mapped && row($db, "SELECT user_id FROM user_roles WHERE user_id=? AND role='admin'", [$mapped['user_id']]);
    return ['externalId' => $user['externalId'], 'userId' => $mapped['user_id'] ?? null,
        'action' => $protected ? 'retain-local-admin' : ($mapped ? 'update' : 'create-inactive'), 'conflict' => $conflict, 'candidateLocalId' => $emailOwner['id'] ?? null];
}
