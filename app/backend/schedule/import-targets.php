<?php
declare(strict_types=1);

/** Документы расписаний, импорт и вычисление свободного времени. Внутренний модуль «import-targets»; загружается фасадом ../schedule.php. */

/**
 * Создаёт рабочие индексы групп и счётчики неизменяющего плана импорта.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $groups Существующие группы из БД для построения индексов по id и нормализованному имени.
 * @param int $total Полное число подходящих строк до применения LIMIT/OFFSET.
 * @param bool $settingsChanged Файл предлагает заменить общие настройки; требуется проверка остальных расписаний.
 * @param array $issues Список замечаний предпросмотра; функция добавляет найденные замечания по ссылке.
 * @return array Индексы byId/byName, seenNames/seenTargets, revisions, issues и счётчики summary.
 */
function schedule_import_state(array $groups, int $total, bool $settingsChanged, array $issues): array
{
    $byId = [];
    $byName = [];
    foreach ($groups as $group) {
        $byId[$group['id']] = $group;
        $byName[mb_strtolower(trim($group['name']))][] = $group;
    }
    return ['byId' => $byId, 'byName' => $byName, 'seenNames' => [], 'seenTargets' => [], 'revisions' => [], 'issues' => $issues,
        'summary' => ['total' => $total, 'matched' => 0, 'missing' => 0, 'createDrafts' => 0, 'replace' => 0, 'skip' => 0, 'reviewRequired' => 0, 'errors' => 0, 'warnings' => 0, 'settingsChanged' => $settingsChanged]];
}

/**
 * Однозначно сопоставляет исходное имя с группой, требуя явное указание при неоднозначности.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param string $name Название исходной группы, используемое только для сопоставления и замечаний.
 * @param array $mappings Явное соответствие исходное название => существующий groupId.
 * @param array $state Рабочее состояние плана импорта: byId/byName, seenNames/seenTargets, revisions, issues и summary; меняется по ссылке. Изменяется по ссылке.
 * @return ?array Проверенные данные операции либо null при отсутствии допустимого контекста.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function schedule_import_target(string $name, array $mappings, array &$state): ?array
{
    $key = mb_strtolower(trim($name));
    if (isset($state['seenNames'][$key])) schedule_error('groupName', 'Обозначение группы повторяется в файле.');
    $state['seenNames'][$key] = true;
    if (isset($mappings[$name])) {
        $target = $state['byId'][$mappings[$name]] ?? null;
        if (!$target) schedule_error('mappings', 'Указанная целевая группа не существует.');
        return $target;
    }
    $matches = $state['byName'][$key] ?? [];
    if (count($matches) > 1) schedule_error('groupName', 'Обозначению соответствуют несколько групп. Укажите сопоставление явно.');
    return $matches[0] ?? null;
}

/**
 * Готовит документ существующей группы с контролем версии, явной замены и осторожным добавлением дат.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $entry Нормализованный элемент импорта: sourceName, document и appendDates.
 * @param array $target Однозначно сопоставленная существующая группа.
 * @param bool $replace Разрешение заменить существующий документ, явно полученное от администратора.
 * @param array $item Элемент предпросмотра {sourceName,groupId,action,status,requiresReview,_document?}; меняется по ссылке, не задание доставки. Изменяется по ссылке.
 * @param array $state Рабочее состояние плана импорта: byId/byName, seenNames/seenTargets, revisions, issues и summary; меняется по ссылке. Изменяется по ссылке.
 * @return array Канонический документ совпавшей группы с учётом версии, режима замены и добавления дат.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function schedule_import_matched(PDO $db, array $entry, array $target, bool $replace, array &$item, array &$state): array
{
    $state['summary']['matched']++;
    $item['groupId'] = $target['id'];
    if (isset($state['seenTargets'][$target['id']])) schedule_error('mappings', 'Несколько исходных расписаний направлены в одну группу.');
    $state['seenTargets'][$target['id']] = true;
    $current = schedule_get($db, $target['id']);
    $state['revisions'][$target['id']] = $current['revision'];
    $doc = $entry['document'];
    $doc['revision'] = $current['revision'];
    if ($current['exists'] && !$replace) schedule_error('replaceExisting', 'У группы уже есть расписание. Для замены требуется явное разрешение.');
    if ($current['exists'] && $entry['appendDates']) {
        $merged = schedule_document_fields($current);
        $merged['datedLessons'] = array_merge($merged['datedLessons'], $doc['datedLessons']);
        $merged['reviewNotes'] = array_values(array_unique(array_merge($merged['reviewNotes'], $doc['reviewNotes'])));
        $merged['reviewConfirmed'] = false;
        $merged['status'] = 'draft';
        $merged['source'] = trim(($merged['source'] ?? '') . '; ' . ($doc['source'] ?? ''), '; ');
        $doc = $merged;
    }
    $item['action'] = $current['exists'] ? 'replace' : 'create';
    if ($current['exists']) $state['summary']['replace']++;
    return $doc;
}

/**
 * Применяет выбранную политику отсутствующей группы: ошибка, пропуск либо будущий черновик.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param string $name Название исходной группы, используемое только для сопоставления и замечаний.
 * @param string $missing Политика отсутствующей группы: error, skip либо createDrafts.
 * @param array $item Элемент предпросмотра отсутствующей группы {sourceName,groupId,action,status,requiresReview}; меняется по ссылке. Изменяется по ссылке.
 * @param array $state Рабочее состояние плана импорта: byId/byName, seenNames/seenTargets, revisions, issues и summary; меняется по ссылке. Изменяется по ссылке.
 * @return bool true означает успешную проверку/обработку; false — отсутствие разрешённого результата.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function schedule_import_missing(string $name, string $missing, array &$item, array &$state): bool
{
    $state['summary']['missing']++;
    if ($missing === 'error') schedule_error('groupName', 'Группы нет в системе. Сопоставьте её, пропустите или выберите создание черновиков.');
    if ($missing === 'skip') {
        $item['action'] = 'skip';
        $state['summary']['skip']++;
        $state['issues'][] = schedule_import_issue('GROUP_SKIPPED', 'Группа отсутствует в системе; её расписание будет пропущено.', $name);
        return false;
    }
    $item['action'] = 'createDraft';
    $state['summary']['createDrafts']++;
    $state['issues'][] = schedule_import_issue('GROUP_DRAFT', 'Будет создана группа-черновик без старосты. Подбор доступен только после активации группы.', $name);
    return true;
}

/**
 * Проверяет совместимость новых общих звонков и недель с расписаниями, не входящими в текущий импорт.
 *
 * Читает: group_schedules.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $settings Проверенные настройки соответствующей подсистемы, загруженные на сервере.
 * @param array $state Рабочее состояние плана импорта: byId/byName, seenNames/seenTargets, revisions, issues и summary; меняется по ссылке. Изменяется по ссылке.
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function schedule_import_other_settings(PDO $db, array $settings, array &$state): void
{
    foreach (rows($db, 'SELECT group_id, document_json FROM group_schedules') as $saved) {
        if (isset($state['seenTargets'][$saved['group_id']])) continue;
        try { schedule_validate_document(json_decode($saved['document_json'], true, 32, JSON_THROW_ON_ERROR), $settings); }
        catch (ApiProblem) {
            $state['issues'][] = schedule_import_issue('SETTINGS_CONFLICT', 'Настройки файла несовместимы с другим сохранённым расписанием. Сначала исправьте его.', $state['byId'][$saved['group_id']]['name'] ?? null, 'error');
        }
    }
}
