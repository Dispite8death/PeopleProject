<?php
declare(strict_types=1);

/** Документы расписаний, импорт и вычисление свободного времени. Внутренний модуль «validation-dates»; загружается фасадом ../schedule.php. */

/**
 * Проверяет набор датированных занятий, исключая дубликаты и пересечения по времени.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param mixed $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции.
 * @param string $from Включительное начало периода действия YYYY-MM-DD.
 * @param string $to Включительный конец периода действия YYYY-MM-DD.
 * @param string $status Состояние документа draft либо published; для черновика допустим неизвестный конец датированного занятия.
 * @param array $bells Словарь period => интервал start/end из проверенных звонков.
 * @return list<array> Нормализованные занятия с date/subject и period либо startTime/endTime.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function schedule_validate_dated(mixed $input, string $from, string $to, string $status, array $bells): array
{
    $dated = [];
    $seen = [];
    $intervals = [];
    foreach (schedule_list($input, 'datedLessons', 1500) as $index => $raw) {
        $path = "datedLessons.$index";
        [$lesson, $start, $end, $key] = schedule_validate_dated_item($raw, $path, $from, $to, $status, $bells);
        if (isset($seen[$key])) schedule_error($path, 'Занятие на эту дату и пару/время повторяется; объедините подгруппы в одном названии.');
        $date = $lesson['date'];
        if ($end !== null) {
            foreach ($intervals[$date] ?? [] as [$otherStart, $otherEnd]) {
                if ($start < $otherEnd && $end > $otherStart) schedule_error($path, 'Датированные занятия пересекаются. Объедините одновременно занятые подгруппы в одной записи.');
            }
            $intervals[$date][] = [$start, $end];
        }
        $seen[$key] = true;
        $dated[] = $lesson;
    }
    return $dated;
}

/**
 * Нормализует одно занятие по дате: номер пары либо точное время, но не оба варианта.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param mixed $raw Непроверенный объект исходника; сначала проверяются тип и допустимые ключи.
 * @param string $path Путь поля для сообщения валидации либо проверенный внутренний путь операции.
 * @param string $from Включительное начало периода действия YYYY-MM-DD.
 * @param string $to Включительный конец периода действия YYYY-MM-DD.
 * @param string $status Состояние документа draft либо published; для черновика допустим неизвестный конец датированного занятия.
 * @param array $bells Словарь period => интервал start/end из проверенных звонков.
 * @return array{0:array,1:string,2:?string,3:string} Нормализованное занятие, начало, nullable конец и ключ дубля.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function schedule_validate_dated_item(mixed $raw, string $path, string $from, string $to, string $status, array $bells): array
{
    $lesson = schedule_object($raw, $path);
    schedule_keys($lesson, ['date', 'period', 'startTime', 'endTime', 'subject'], $path);
    $date = schedule_date($lesson['date'] ?? null, "$path.date");
    if ($date < $from || $date > $to) schedule_error("$path.date", 'Дата занятия вне срока действия расписания.');
    $subject = schedule_text($lesson['subject'] ?? null, "$path.subject", 500);
    if (isset($lesson['period'])) {
        if (array_key_exists('startTime', $lesson) || array_key_exists('endTime', $lesson)) schedule_error($path, 'Выберите номер пары либо точное время, не оба варианта.');
        $period = schedule_int($lesson['period'], "$path.period", 1, 20);
        if (!isset($bells[$period])) schedule_error("$path.period", 'Номер пары отсутствует в звонках.');
        return [['date' => $date, 'period' => $period, 'subject' => $subject], $bells[$period]['start'], $bells[$period]['end'], "$date:$period"];
    }
    $start = schedule_time($lesson['startTime'] ?? null, "$path.startTime");
    $end = $lesson['endTime'] ?? null;
    if ($end !== null || $status !== 'draft') {
        $end = schedule_time($end, "$path.endTime");
        if ($end <= $start) schedule_error("$path.endTime", 'Конец занятия должен быть позже начала.');
    }
    return [['date' => $date, 'startTime' => $start, 'endTime' => $end, 'subject' => $subject], $start, $end, "$date:$start"];
}
