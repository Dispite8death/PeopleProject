<?php
declare(strict_types=1);

/** Документы расписаний, импорт и вычисление свободного времени. Внутренний модуль «import-planning»; загружается фасадом ../schedule.php. */

/**
 * Строит неизменяющий план импорта с сопоставлениями, ошибками, версиями целей и хешем подтверждения.
 *
 * Читает: group_schedules, study_groups.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $viewer Проверенная учётка: id, name, email, roles, groupId и active; роли не берутся из тела запроса.
 * @param array $input Объект {document:object,validFrom?:YYYY-MM-DD,validTo?:YYYY-MM-DD,missingGroups?:error|skip|createDrafts,mappings?:object,replaceExisting?:bool,importSettings?:bool,previewToken?:string}. mappings: исходное название группы => локальный groupId; неизвестные группы обрабатываются только выбранной missingGroups-политикой. document: schemaVersion=1.0 канонического экспорта либо поддерживаемый исходный schema_version; результат — план без записи.
 * @return array{canApply:bool,previewToken:string,summary:array,issues:array,items:array,_settings:?array} Полный внутренний план, включая проверенные документы целей.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function schedule_import_plan(PDO $db, array $viewer, array $input): array
{
    require_role($viewer, 'admin');
    $options = schedule_import_options($input);
    $settings = schedule_settings($db);
    $nextSettings = schedule_import_next_settings($options, $settings);
    $issues = [];
    $entries = schedule_import_normalize($options['document'], ['validFrom' => $options['from'], 'validTo' => $options['to']], $issues);
    if (!$entries) schedule_error('document.groups', 'Файл не содержит расписаний.');
    $groups = rows($db, 'SELECT id, name, status FROM study_groups ORDER BY id');
    $state = schedule_import_state($groups, count($entries), $nextSettings !== null, $issues);
    $items = [];
    foreach ($entries as $entry) $items[] = schedule_import_plan_item($db, $entry, $options, $nextSettings ?? $settings, $state);
    if ($nextSettings !== null) schedule_import_other_settings($db, $nextSettings, $state);
    $summary = $state['summary'];
    $summary['errors'] = count(array_filter($state['issues'], fn($issue) => $issue['severity'] === 'error'));
    $summary['warnings'] = count($state['issues']) - $summary['errors'];
    $forHash = $input;
    unset($forHash['previewToken']);
    $token = schedule_canonical_hash(['input' => $forHash, 'settingsRevision' => $settings['revision'], 'groups' => $groups,
        'targetRevisions' => $state['revisions'], 'allScheduleRevisions' => rows($db, 'SELECT group_id, revision FROM group_schedules ORDER BY group_id')]);
    return ['canApply' => $summary['errors'] === 0, 'previewToken' => $token, 'summary' => $summary,
        'issues' => $state['issues'], 'items' => $items, '_settings' => $nextSettings];
}

/**
 * Проверяет документ и параметры импорта: период, создание отсутствующих групп, сопоставления и разрешение замены.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции. Читаемые ключи: document, importSettings, mappings, missingGroups, nameMappings, replaceExisting, validFrom, validTo.
 * @return array document/from/to/missing/mappings/replace/importSettings после проверки типов и ограничений.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function schedule_import_options(array $input): array
{
    schedule_keys($input, ['document', 'validFrom', 'validTo', 'missingGroups', 'mappings', 'nameMappings', 'replaceExisting', 'importSettings', 'previewToken'], 'import');
    $document = schedule_object($input['document'] ?? null, 'document');
    if (strlen(json_encode($document, JSON_THROW_ON_ERROR)) > 900000) schedule_error('document', 'Файл расписания превышает допустимый объём.');
    $from = isset($input['validFrom']) ? schedule_date($input['validFrom'], 'validFrom') : null;
    $to = isset($input['validTo']) ? schedule_date($input['validTo'], 'validTo') : null;
    if ($from !== null && $to !== null && ($to < $from || (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > 730)) schedule_error('validTo', 'Некорректный период импорта.');
    $missing = $input['missingGroups'] ?? 'error';
    if (!in_array($missing, ['error', 'skip', 'createDrafts'], true)) schedule_error('missingGroups', 'Выберите error, skip или createDrafts.');
    if (isset($input['mappings'], $input['nameMappings'])) schedule_error('mappings', 'Не передавайте два поля сопоставления одновременно.');
    $mappings = schedule_object($input['mappings'] ?? $input['nameMappings'] ?? [], 'mappings');
    if (count($mappings) > 300) schedule_error('mappings', 'Слишком много сопоставлений.');
    foreach ($mappings as $name => $groupId) {
        schedule_text($name, 'mappings', 60);
        if (!is_string($groupId) || !preg_match('/^[A-Za-z0-9_-]{1,36}$/D', $groupId)) schedule_error('mappings', 'Неверный идентификатор целевой группы.');
    }
    return ['document' => $document, 'from' => $from, 'to' => $to, 'missing' => $missing, 'mappings' => $mappings,
        'replace' => schedule_bool($input['replaceExisting'] ?? false, 'replaceExisting'),
        'importSettings' => schedule_bool($input['importSettings'] ?? false, 'importSettings')];
}

/**
 * Проверяет общие настройки из импортируемого файла на основе текущей версии либо оставляет их без изменения.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $options Проверенные параметры импорта: период, mappings, missing, replace и документ.
 * @param array $settings Проверенные настройки соответствующей подсистемы, загруженные на сервере.
 * @return ?array Проверенные данные операции либо null при отсутствии допустимого контекста.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function schedule_import_next_settings(array $options, array $settings): ?array
{
    if (!$options['importSettings']) return null;
    if (!isset($options['document']['settings'])) schedule_error('importSettings', 'В этом файле нет общих настроек.');
    $candidate = schedule_object($options['document']['settings'], 'document.settings');
    $candidate['revision'] = $settings['revision'];
    return schedule_validate_settings($candidate);
}
