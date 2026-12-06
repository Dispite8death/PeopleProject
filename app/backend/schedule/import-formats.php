<?php
declare(strict_types=1);

/** Документы расписаний, импорт и вычисление свободного времени. Внутренний модуль «import-formats»; загружается фасадом ../schedule.php. */

/**
 * Создаёт структурированное замечание предпросмотра с кодом, важностью, группой и путём поля.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param string $code Стабильный машинный код прикладной ошибки.
 * @param string $message Человеческое описание результата без секрета, пароля или сырого сетевого ответа.
 * @param ?string $group Nullable идентификатор группы для членства либо название исходной группы в замечании.
 * @param string $severity Важность замечания warning либо error; ошибки запрещают применение импорта.
 * @param ?string $path Путь поля для сообщения валидации либо проверенный внутренний путь операции.
 * @return array{code:string,message:string,group:?string,severity:string,path:?string} Одно замечание предпросмотра с адресом проблемного поля; severity=error запрещает применение.
 */
function schedule_import_issue(string $code, string $message, ?string $group = null, string $severity = 'warning', ?string $path = null): array
{
    return ['code' => $code, 'message' => $message, 'group' => $group, 'severity' => $severity, 'path' => $path];
}

/**
 * Нормализует группы из канонического экспорта schemaVersion 1.0, не доверяя старым версиям записи.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $document Объект JSON исходного импорта: schemaVersion канонического экспорта либо schema_version внешнего формата.
 * @return list<array{sourceName:string,document:array,appendDates:bool}> Группы канонического экспорта с revision=0.
 */
function schedule_import_canonical(array $document): array
{
    $entries = [];
    schedule_keys($document, ['schemaVersion', 'settings', 'groups', 'exportedAt'], 'document');
    foreach (schedule_list($document['groups'] ?? null, 'document.groups', 300) as $index => $item) {
        $item = schedule_object($item, "document.groups.$index");
        schedule_keys($item, ['groupName', 'groupId', 'exists', 'updatedAt', 'revision', 'status', 'validFrom', 'validTo', 'days', 'datedLessons', 'reviewNotes', 'reviewConfirmed', 'source'], "document.groups.$index");
        $name = schedule_text($item['groupName'] ?? null, "document.groups.$index.groupName", 60);
        $doc = schedule_document_fields($item);
        $doc['revision'] = 0;
        $entries[] = ['sourceName' => $name, 'document' => $doc, 'appendDates' => false];
    }
    return $entries;
}

/**
 * Преобразует исходник датированной аттестации в черновик, сохраняя неизвестную длительность и замечания.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $document Объект JSON исходного импорта: schemaVersion канонического экспорта либо schema_version внешнего формата.
 * @param string $from Включительное начало периода действия YYYY-MM-DD.
 * @param string $to Включительный конец периода действия YYYY-MM-DD.
 * @param array $issues Список замечаний предпросмотра; функция добавляет найденные замечания по ссылке. Изменяется по ссылке.
 * @return list<array{sourceName:string,document:array,appendDates:bool}> Один черновик аттестации с appendDates=true.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function schedule_import_attestation(array $document, string $from, string $to, array &$issues): array
{
    schedule_keys($document, ['schema_version', 'schedule_type', 'group', 'source_file_name', 'source_page', 'events', 'note'], 'document');
    $name = schedule_text($document['group'] ?? null, 'document.group', 60);
    if (isset($document['source_page'])) schedule_int($document['source_page'], 'document.source_page', 1, 10000);
    if (isset($document['note'])) schedule_text($document['note'], 'document.note', 2000, true);
    $notes = [];
    $dated = [];
    foreach (schedule_list($document['events'] ?? null, 'document.events', 300) as $index => $event) {
        $event = schedule_object($event, "document.events.$index");
        schedule_keys($event, ['date', 'day', 'subject', 'start_time', 'end_time', 'period'], "document.events.$index");
        $date = schedule_date($event['date'] ?? null, "document.events.$index.date");
        $weekdays = ['Понедельник' => 1, 'Вторник' => 2, 'Среда' => 3, 'Четверг' => 4, 'Пятница' => 5, 'Суббота' => 6, 'Воскресенье' => 7];
        if (isset($event['day']) && (!is_string($event['day']) || ($weekdays[$event['day']] ?? null) !== (int)(new DateTimeImmutable($date))->format('N'))) schedule_error("document.events.$index.day", 'Дата аттестации не соответствует дню недели.');
        if ($date < $from || $date > $to) {
            $issues[] = schedule_import_issue('DATE_OUTSIDE_PERIOD', 'Датированное событие вне выбранного периода пропущено.', $name);
            continue;
        }
        $subject = schedule_text($event['subject'] ?? null, "document.events.$index.subject");
        if (isset($event['period'])) {
            if (isset($event['start_time']) || isset($event['end_time'])) schedule_error("document.events.$index", 'Для аттестации укажите номер пары либо точное время.');
            $dated[] = ['date' => $date, 'period' => $event['period'], 'subject' => $subject];
        } else {
            $dated[] = ['date' => $date, 'startTime' => $event['start_time'] ?? null, 'endTime' => $event['end_time'] ?? null, 'subject' => $subject];
            if (!isset($event['end_time'])) $notes[] = 'Для аттестации в исходнике не указана длительность. Уточните окончание каждого события.';
        }
    }
    $doc = ['revision' => 0, 'status' => 'draft', 'validFrom' => $from, 'validTo' => $to,
        'days' => schedule_unknown_days(), 'datedLessons' => $dated, 'reviewNotes' => array_values(array_unique($notes)), 'reviewConfirmed' => false,
        'source' => schedule_text($document['source_file_name'] ?? null, 'document.source_file_name', 500, true)];
    return [['sourceName' => $name, 'document' => $doc, 'appendDates' => true]];
}

/**
 * Проверяет идентификаторы исходных PDF, SHA-256, страницы и список дубликатов для прослеживаемости импорта.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $document Объект JSON исходного импорта: schemaVersion канонического экспорта либо schema_version внешнего формата.
 * @return array<string,array{file:string,hash:string,pages:int}> Проверенный словарь метаданных PDF по source_id.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function schedule_import_sources(array $document): array
{
    $sources = [];
    foreach (schedule_list($document['sources'] ?? [], 'document.sources', 100) as $index => $source) {
        $source = schedule_object($source, "document.sources.$index");
        schedule_keys($source, ['source_id', 'file_name', 'sha256', 'page_count', 'duplicate_file_names'], "document.sources.$index");
        $sourceId = schedule_text($source['source_id'] ?? null, "document.sources.$index.source_id", 100);
        if (isset($sources[$sourceId])) schedule_error('document.sources', 'Источник повторяется.');
        $fileName = schedule_text($source['file_name'] ?? null, "document.sources.$index.file_name", 250);
        $hash = $source['sha256'] ?? null;
        if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)) schedule_error("document.sources.$index.sha256", 'Укажите SHA-256 исходника.');
        $pageCount = schedule_int($source['page_count'] ?? null, "document.sources.$index.page_count", 1, 10000);
        foreach (schedule_list($source['duplicate_file_names'] ?? [], "document.sources.$index.duplicate_file_names", 100) as $file) schedule_text($file, 'duplicate_file_names', 250);
        $sources[$sourceId] = ['file' => $fileName, 'hash' => $hash, 'pages' => $pageCount];
    }
    return $sources;
}
