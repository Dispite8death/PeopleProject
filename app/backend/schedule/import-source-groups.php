<?php
declare(strict_types=1);

/** Документы расписаний, импорт и вычисление свободного времени. Внутренний модуль «import-source-groups»; загружается фасадом ../schedule.php. */

/**
 * Различает канонический, недельный исходный и датированный форматы и приводит их к единой форме импорта.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $document Объект JSON исходного импорта: schemaVersion канонического экспорта либо schema_version внешнего формата.
 * @param array $options Проверенные параметры импорта: период, mappings, missing, replace и документ.
 * @param array $issues Список замечаний предпросмотра; функция добавляет найденные замечания по ссылке. Изменяется по ссылке.
 * @return list<array{sourceName:string,document:array,appendDates:bool}> Группы единого внутреннего формата для планирования.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function schedule_import_normalize(array $document, array $options, array &$issues): array
{
    if (($document['schemaVersion'] ?? null) === '1.0') return schedule_import_canonical($document);
    if (($document['schema_version'] ?? null) !== '1.0') schedule_error('document.schemaVersion', 'Поддерживается canonical schemaVersion 1.0 либо исходный schema_version 1.0.');
    $from = $options['validFrom'];
    $to = $options['validTo'];
    if ($from === null || $to === null) schedule_error('validFrom', 'Для исходного формата укажите начало и конец действия расписания.');
    if (($document['schedule_type'] ?? null) === 'dated_attestation') return schedule_import_attestation($document, $from, $to, $issues);
    schedule_keys($document, ['schema_version', 'semester', 'week_cycle', 'rules', 'sources', 'groups'], 'document');
    if (isset($document['semester'])) schedule_text($document['semester'], 'document.semester', 200);
    $sources = schedule_import_sources($document);
    $entries = [];
    foreach (schedule_list($document['groups'] ?? null, 'document.groups', 300) as $index => $raw) $entries[] = schedule_import_weekly_group($raw, $index, $sources, $from, $to, $issues);
    return $entries;
}

/**
 * Нормализует одну исходную группу с привязкой к PDF, проверкой обозначения и итоговыми замечаниями.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param mixed $raw Непроверенный объект исходника; сначала проверяются тип и допустимые ключи.
 * @param int $index Индекс исходного элемента для точного пути ошибки.
 * @param array $sources Проверенный словарь source_id => file/hash/pages для исходных PDF.
 * @param string $from Включительное начало периода действия YYYY-MM-DD.
 * @param string $to Включительный конец периода действия YYYY-MM-DD.
 * @param array $issues Список замечаний предпросмотра; функция добавляет найденные замечания по ссылке. Изменяется по ссылке.
 * @return array{sourceName:string,appendDates:bool,document:array} Канонический документ исходной недельной группы.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function schedule_import_weekly_group(mixed $raw, int $index, array $sources, string $from, string $to, array &$issues): array
{
    $raw = schedule_object($raw, "document.groups.$index");
    schedule_keys($raw, ['group', 'source_id', 'source_page', 'source_column', 'group_name_verified', 'group_name_candidates', 'days'], "document.groups.$index");
    $name = schedule_text($raw['group'] ?? null, "document.groups.$index.group", 60);
    $sourceId = schedule_text($raw['source_id'] ?? null, "document.groups.$index.source_id", 100, true);
    $sourcePage = isset($raw['source_page']) ? schedule_int($raw['source_page'], "document.groups.$index.source_page", 1, 10000) : null;
    $column = isset($raw['source_column']) ? schedule_int($raw['source_column'], "document.groups.$index.source_column", 1, 300) : null;
    if ($sourceId !== null && $sources && !isset($sources[$sourceId])) schedule_error("document.groups.$index.source_id", 'Неизвестный источник.');
    if ($sourceId !== null && isset($sources[$sourceId]) && $sourcePage > $sources[$sourceId]['pages']) schedule_error("document.groups.$index.source_page", 'Страница за пределами исходника.');
    $notes = [];
    if (array_key_exists('group_name_verified', $raw) && !schedule_bool($raw['group_name_verified'], "document.groups.$index.group_name_verified")) {
        $candidates = [];
        foreach (schedule_list($raw['group_name_candidates'] ?? [], 'group_name_candidates', 20) as $candidate) $candidates[] = schedule_text($candidate, 'group_name_candidates', 60);
        $notes[] = 'Подтвердите обозначение группы: ' . implode(' / ', $candidates ?: [$name]) . '.';
    }
    [$days, $dated, $skipped] = schedule_import_weekly_days($raw, $index, $name, $from, $to, $notes);
    if ($skipped) $issues[] = schedule_import_issue('DATES_OUTSIDE_PERIOD', "$skipped датированных занятий вне выбранного периода пропущено.", $name);
    $source = implode(', ', array_filter([$sourceId, $sourcePage !== null ? 'стр. ' . $sourcePage : '', $column !== null ? 'столбец ' . $column : '', $sourceId !== null && isset($sources[$sourceId]) ? $sources[$sourceId]['file'] . ' SHA-256 ' . $sources[$sourceId]['hash'] : '']));
    return ['sourceName' => $name, 'appendDates' => false,
        'document' => ['revision' => 0, 'status' => $notes ? 'draft' : 'published', 'validFrom' => $from, 'validTo' => $to,
            'days' => array_values($days), 'datedLessons' => array_values($dated), 'reviewNotes' => array_values(array_unique($notes)), 'reviewConfirmed' => false, 'source' => $source ?: null]];
}

/**
 * Преобразует исходные дни и ячейки группы, исключая повторы и сохраняя неполноту датированных вариантов.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $raw Непроверенный объект исходника; сначала проверяются тип и допустимые ключи.
 * @param int $index Индекс исходного элемента для точного пути ошибки.
 * @param string $name Название исходной группы, используемое только для сопоставления и замечаний.
 * @param string $from Включительное начало периода действия YYYY-MM-DD.
 * @param string $to Включительный конец периода действия YYYY-MM-DD.
 * @param array $notes Список ручных замечаний; пополняется по ссылке, не считается подтверждением. Изменяется по ссылке.
 * @return array{0:array,1:array,2:int} Словарь дней, датированные занятия и число пропущенных дат.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function schedule_import_weekly_days(array $raw, int $index, string $name, string $from, string $to, array &$notes): array
{
    $weekdays = schedule_import_weekdays();
    $days = [];
    $dated = [];
    $skipped = 0;
    foreach (schedule_list($raw['days'] ?? null, "document.groups.$index.days", 7) as $dayIndex => $day) {
        $day = schedule_object($day, "groups.$index.days.$dayIndex");
        schedule_keys($day, ['day', 'day_off', 'lessons'], "groups.$index.days.$dayIndex");
        if (!is_string($day['day'] ?? null) || !isset($weekdays[$day['day']])) schedule_error('day', 'Неизвестный день недели в исходном формате.');
        $weekday = $weekdays[$day['day']];
        if (isset($days[$weekday])) schedule_error('day', 'День недели повторяется.');
        $lessons = [];
        $periods = [];
        foreach (schedule_list($day['lessons'] ?? null, 'lessons', 20) as $lesson) {
            $lesson = schedule_object($lesson, 'lesson');
            schedule_keys($lesson, ['period', 'numerator', 'denominator', 'date_variants', 'requires_review', 'note'], 'lesson');
            $period = schedule_int($lesson['period'] ?? null, 'period', 1, 20);
            if (isset($periods[$period])) schedule_error('period', 'Номер пары повторяется.');
            $periods[$period] = true;
            $weekly = schedule_import_raw_lesson($lesson, $name, $day['day'], $weekday, $from, $to, $dated, $notes, $skipped);
            if ($weekly !== null) $lessons[] = $weekly;
        }
        $days[$weekday] = ['weekday' => $weekday, 'known' => true, 'dayOff' => $day['day_off'] ?? ['numerator' => false, 'denominator' => false], 'lessons' => $lessons];
    }
    foreach (schedule_unknown_days() as $day) if (!isset($days[$day['weekday']])) $days[$day['weekday']] = $day;
    ksort($days);
    return [$days, $dated, $skipped];
}
