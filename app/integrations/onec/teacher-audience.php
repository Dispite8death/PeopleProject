<?php
declare(strict_types=1);
require_once __DIR__ . '/teacher-contract.php';

/**
 * Сверяет ручную аудиторию с тем же selectable direct-workflow, который показан формой; только под command_mutex.
 * @param PDO $db БД в транзакции create. @param array $settings Фиксированный groupProvider.
 * @param array $author Свежий service-viewer под блокировкой. @param array $input request создания.
 * @return void Ничего не меняет; all/free вычисляет createDirect только из серверного mapped-каталога с составом.
 * @throws ApiProblem 422 GROUP_UNAVAILABLE для ручной группы без подтверждённых студентов; староста/куратор не требуются.
 */
function onec_teacher_audience_guard(PDO $db, array $settings, array $author, array $input): void
{
    if (in_array($input['audience'] ?? null, ['all', 'free'], true)) return;
    $groupSettings = $settings;
    $groupSettings['authorProvider'] = $settings['groupProvider'];
    $ids = onec_request_input($db, $groupSettings, $input)['groupIds'];
    $available = (new WorkspaceService($db, $author))->directGroupIds(onec_teacher_catalogue_ids($db, $settings));
    foreach ($ids as $id) {
        if (!in_array($id, $available, true)) problem(422, 'GROUP_UNAVAILABLE', 'У выбранной группы нет подтверждённого состава студентов.');
    }
}

/**
 * Возвращает только согласованный серверный каталог групп, не ID из произвольной формы.
 * @param PDO $db БД. @param array $settings Обязательный groupProvider. @return list<string> Внутренние mapped group_id.
 * Не учитывает старост/кураторов/legacy-status; состав и расписание проверяет direct-core.
 */
function onec_teacher_catalogue_ids(PDO $db, array $settings): array
{
    return array_column(rows($db, 'SELECT group_id FROM directory_groups WHERE provider_id=? ORDER BY group_id', [$settings['groupProvider']]), 'group_id');
}
