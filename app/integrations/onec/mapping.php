<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once dirname(__DIR__, 2) . '/backend/service.php';

/**
 * Ищет автора по утверждённой привязке. Почта и переданный локальный authorId не используются.
 * @param PDO $db БД приложения в транзакции команды.
 * @param array<string,mixed> $settings authorProvider из конфига, не из HTTP тела.
 * @param string $externalId Внешний ID преподавателя, подтверждённый сервером 1С.
 * @return array<string,mixed> Локальное представление пользователя для WorkspaceService.
 * @throws ApiProblem 422 при отсутствии привязки/отключении; 403 при отсутствии роли teacher.
 */
function onec_author(PDO $db, array $settings, string $externalId): array
{
    $provider = integration_id($settings['authorProvider'] ?? null, 'authorProvider', 64);
    $user = row($db, 'SELECT u.* FROM directory_users d JOIN users u ON u.id=d.user_id WHERE d.provider_id=? AND d.external_id=? AND u.directory_enabled=1', [$provider, $externalId]);
    if (!$user) problem(422, 'DIRECTORY_MAPPING_REQUIRED', 'Преподаватель не связан с действующим справочником.');
    $viewer = user_view($db, $user);
    if (!in_array('teacher', $viewer['roles'], true)) problem(403, 'FORBIDDEN', 'В справочнике нет роли преподавателя.');
    return $viewer;
}

/**
 * Переводит внешние группы 1С во внутренние ID; окончательная доступность проверяется create().
 * @param PDO $db БД приложения.
 * @param array<string,mixed> $settings Фиксированный authorProvider - источник групп.
 * @param array<string,mixed> $request Поля заявки и необязательный groupExternalIds.
 * @return array<string,mixed> Вход WorkspaceService::create без внешних идентификаторов.
 * @throws ApiProblem 422 при неверном списке или неизвестной группе.
 */
function onec_request_input(PDO $db, array $settings, array $request): array
{
    $external = $request['groupExternalIds'] ?? [];
    unset($request['groupExternalIds']);
    if (!is_array($external) || !array_is_list($external) || count($external) > 1000) {
        problem(422, 'VALIDATION_ERROR', 'groupExternalIds должен быть ограниченным списком.');
    }
    $request['groupIds'] = [];
    foreach ($external as $id) {
        $id = integration_id($id, 'groupExternalIds');
        $mapping = row($db, 'SELECT group_id FROM directory_groups WHERE provider_id=? AND external_id=?', [$settings['authorProvider'], $id]);
        if (!$mapping) problem(422, 'DIRECTORY_MAPPING_REQUIRED', 'Группа не связана со справочником.');
        $request['groupIds'][] = $mapping['group_id'];
    }
    return $request;
}
