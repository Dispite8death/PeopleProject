<?php
declare(strict_types=1);

/** Документы расписаний, импорт и вычисление свободного времени. Внутренний модуль «import-items»; загружается фасадом ../schedule.php. */

/**
 * Планирует импорт одной группы, собирая ошибки в предпросмотр без частичного сохранения.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $entry Нормализованный элемент импорта: sourceName, document и appendDates.
 * @param array $options Проверенные параметры импорта: период, mappings, missing, replace и документ.
 * @param array $settings Проверенные настройки соответствующей подсистемы, загруженные на сервере.
 * @param array $state Рабочее состояние плана импорта: byId/byName, seenNames/seenTargets, revisions, issues и summary; меняется по ссылке. Изменяется по ссылке.
 * @return array sourceName/groupId/action/status/requiresReview и внутренний _document при допустимой цели.
 */
function schedule_import_plan_item(PDO $db, array $entry, array $options, array $settings, array &$state): array
{
    $name = $entry['sourceName'];
    $item = ['sourceName' => $name, 'groupId' => null, 'action' => 'blocked', 'status' => 'draft', 'requiresReview' => false];
    try {
        $target = schedule_import_target($name, $options['mappings'], $state);
        $doc = $entry['document'];
        if ($target) $doc = schedule_import_matched($db, $entry, $target, $options['replace'], $item, $state);
        elseif (!schedule_import_missing($name, $options['missing'], $item, $state)) return $item;
        $doc = schedule_validate_document($doc, $settings);
        $item['status'] = $doc['status'];
        $item['requiresReview'] = $doc['reviewNotes'] && !$doc['reviewConfirmed'];
        if ($item['requiresReview']) {
            $state['summary']['reviewRequired']++;
            foreach ($doc['reviewNotes'] as $note) $state['issues'][] = schedule_import_issue('REVIEW_REQUIRED', $note, $name);
        }
        $item['_document'] = $doc;
    } catch (ApiProblem $error) {
        $item['action'] = 'blocked';
        foreach ($error->fields ?: ['schedule' => $error->getMessage()] as $path => $message) $state['issues'][] = schedule_import_issue('INVALID_SCHEDULE', $message, $name, 'error', $path);
    }
    return $item;
}

/**
 * Возвращает безопасный предпросмотр импорта без внутренних документов и без изменений БД.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $viewer Проверенная учётка: id, name, email, roles, groupId и active; роли не берутся из тела запроса.
 * @param array $input Тот же объект импорта, что schedule_import_plan(): document/validFrom?/validTo?/missingGroups?/mappings?/replaceExisting?/importSettings?. Возвращает previewToken; сам импорт ничего не сохраняет.
 * @return array{canApply:bool,previewToken:string,summary:array,issues:array,items:array} Безопасный план без _settings/_document; токен связывает файл, версии и цели импорта.
 */
function schedule_import_preview(PDO $db, array $viewer, array $input): array
{
    $plan = schedule_import_plan($db, $viewer, $input);
    unset($plan['_settings']);
    foreach ($plan['items'] as &$item) unset($item['_document']);
    unset($item);
    return $plan;
}

/**
 * Повторно строит и сверяет план по previewToken, затем атомарно сохраняет разрешённые документы и группы-черновики.
 *
 * Изменяет: schedule_settings, study_groups.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $viewer Проверенная учётка: id, name, email, roles, groupId и active; роли не берутся из тела запроса.
 * @param array $input Объект предпросмотра schedule_import_plan() плюс обязательный previewToken:string(64hex). Содержимое, цели и версии должны совпасть с предпросмотром; иначе 409 SCHEDULE_IMPORT_CHANGED. Все сохранения выполняются в одной command-транзакции.
 * @return array{summary:array,items:array,overview:array} Итоги плана, сохранённые sourceName/groupId/revision/status и свежий schedule_admin_overview().
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 * @throws LogicException Операция не может быть выполнена по проверенному внутреннему контракту.
 */
function schedule_import_apply(PDO $db, array $viewer, array $input): array
{
    require_role($viewer, 'admin');
    if (!$db->inTransaction()) throw new LogicException('Schedule import requires the command transaction.');
    $token = $input['previewToken'] ?? null;
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) schedule_error('previewToken', 'Сначала выполните предварительную проверку импорта.');
    $plan = schedule_import_plan($db, $viewer, $input);
    if (!hash_equals($plan['previewToken'], $token)) problem(409, 'SCHEDULE_IMPORT_CHANGED', 'Данные файла, групп или расписаний изменились. Повторите предварительную проверку.');
    if (!$plan['canApply']) schedule_error('document', 'Импорт содержит ошибки. Исправьте их до сохранения.');
    if ($plan['_settings'] !== null) {
        $settings = $plan['_settings'];
        $settings['revision']++;
        execute_sql($db, 'INSERT INTO schedule_settings (id, revision, settings_json, updated_by) VALUES (1, ?, ?, ?) ON DUPLICATE KEY UPDATE revision = VALUES(revision), settings_json = VALUES(settings_json), updated_by = VALUES(updated_by), updated_at = UTC_TIMESTAMP()', [$settings['revision'], json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $viewer['id']]);
    }
    $applied = [];
    foreach ($plan['items'] as $item) {
        if ($item['action'] === 'skip') continue;
        $groupId = $item['groupId'];
        if ($item['action'] === 'createDraft') {
            $groupId = new_id();
            execute_sql($db, "INSERT INTO study_groups (id, name, faculty, status) VALUES (?, ?, '', 'draft')", [$groupId, $item['sourceName']]);
        }
        $saved = schedule_store_group($db, $viewer, $groupId, $item['_document']);
        $applied[] = ['sourceName' => $item['sourceName'], 'groupId' => $groupId, 'revision' => $saved['revision'], 'status' => $saved['status']];
    }
    return ['summary' => $plan['summary'], 'items' => $applied, 'overview' => schedule_admin_overview($db)];
}

/**
 * Экспортирует администратору канонический JSON всех расписаний либо одной выбранной группы.
 *
 * Читает: group_schedules.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $viewer Проверенная учётка: id, name, email, roles, groupId и active; роли не берутся из тела запроса.
 * @param ?string $groupId Идентификатор существующей учебной группы. null снимает ограничение по группе.
 * @return array{schemaVersion:string,exportedAt:string,settings:array,groups:array} Канонический экспорт версии 1.0, пригодный для повторного предпросмотра импорта.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function schedule_export(PDO $db, array $viewer, ?string $groupId = null): array
{
    require_role($viewer, 'admin');
    $groups = [];
    $source = $groupId === null ? rows($db, 'SELECT group_id FROM group_schedules ORDER BY group_id') : [['group_id' => $groupId]];
    foreach ($source as $record) {
        $doc = schedule_get($db, $record['group_id']);
        if (!$doc['exists']) continue;
        $groups[] = ['groupName' => $doc['groupName']] + schedule_document_fields($doc);
    }
    return ['schemaVersion' => '1.0', 'exportedAt' => gmdate('c'), 'settings' => schedule_settings($db), 'groups' => $groups];
}

/**
 * Хеширует JSON с устойчивым порядком ключей объектов для привязки предпросмотра к фактическому состоянию.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param mixed $value Значение до проверки; не приводится молча к требуемому типу.
 * @return string Проверенная строка результата, описанного в назначении функции.
 */
function schedule_canonical_hash(mixed $value): string
{
    $canonicalize = static function (mixed $item) use (&$canonicalize): mixed {
        if (!is_array($item)) return $item;
        if (!array_is_list($item)) ksort($item);
        return array_map($canonicalize, $item);
    };
    return hash('sha256', json_encode($canonicalize($value), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}
