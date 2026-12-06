<?php
declare(strict_types=1);

/** Документы расписаний, импорт и вычисление свободного времени. Внутренний модуль «validation-week»; загружается фасадом ../schedule.php. */

/**
 * Проверяет уникальность дней и пар, известность и непротиворечивость признаков выходного.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param mixed $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции.
 * @param array $settings Проверенные настройки соответствующей подсистемы, загруженные на сервере.
 * @param array $bells Словарь period => интервал start/end из проверенных звонков.
 * @return array<int,array> Дни, индексированные ISO-номером 1–7, с нормализованными ячейками.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function schedule_validate_days(mixed $input, array $settings, array $bells): array
{
    $days = [];
    foreach (schedule_list($input, 'days', 7) as $index => $raw) {
        $path = "days.$index";
        $day = schedule_object($raw, $path);
        schedule_keys($day, ['weekday', 'known', 'dayOff', 'lessons'], $path);
        $weekday = schedule_int($day['weekday'] ?? null, "$path.weekday", 1, 7);
        if (isset($days[$weekday])) schedule_error("$path.weekday", 'День недели повторяется.');
        $known = schedule_bool($day['known'] ?? null, "$path.known");
        $off = schedule_object($day['dayOff'] ?? ['numerator' => false, 'denominator' => false], "$path.dayOff");
        schedule_keys($off, ['numerator', 'denominator'], "$path.dayOff");
        $off = ['numerator' => schedule_bool($off['numerator'] ?? null, "$path.dayOff.numerator"), 'denominator' => schedule_bool($off['denominator'] ?? null, "$path.dayOff.denominator")];
        $lessons = [];
        foreach (schedule_list($day['lessons'] ?? null, "$path.lessons", 20) as $lessonIndex => $rawLesson) {
            $cell = "$path.lessons.$lessonIndex";
            $lesson = schedule_validate_cell($rawLesson, $cell, $settings, $bells);
            $period = $lesson['period'];
            if (isset($lessons[$period])) schedule_error("$cell.period", 'Пара в этом дне повторяется.');
            $n = $lesson['split'] ? $lesson['numerator'] : $lesson['subject'];
            $d = $lesson['split'] ? $lesson['denominator'] : $lesson['subject'];
            if (!$known) schedule_error($cell, 'У неизвестного дня не может быть подтверждённых пар.');
            if (($off['numerator'] && $n !== null) || ($off['denominator'] && $d !== null)) schedule_error($cell, 'ДСР противоречит указанным занятиям.');
            $lessons[$period] = $lesson;
        }
        if (!$known && ($off['numerator'] || $off['denominator'])) schedule_error("$path.dayOff", 'Неизвестный день нельзя объявить свободным.');
        ksort($lessons);
        $days[$weekday] = ['weekday' => $weekday, 'known' => $known, 'dayOff' => $off, 'lessons' => array_values($lessons)];
    }
    if (!isset($days[7])) $days[7] = schedule_default_sunday();
    ksort($days);
    return $days;
}

/**
 * Проверяет одну недельную ячейку: номер звонка, общее занятие либо числитель и знаменатель.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param mixed $raw Непроверенный объект исходника; сначала проверяются тип и допустимые ключи.
 * @param string $path Путь поля для сообщения валидации либо проверенный внутренний путь операции.
 * @param array $settings Проверенные настройки соответствующей подсистемы, загруженные на сервере.
 * @param array $bells Словарь period => интервал start/end из проверенных звонков.
 * @return array Номер period и split; при split=true numerator/denominator, иначе subject.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function schedule_validate_cell(mixed $raw, string $path, array $settings, array $bells): array
{
    $lesson = schedule_object($raw, $path);
    $period = schedule_int($lesson['period'] ?? null, "$path.period", 1, 20);
    if (!isset($bells[$period])) schedule_error("$path.period", 'Номер пары отсутствует в расписании звонков.');
    $split = schedule_bool($lesson['split'] ?? null, "$path.split");
    if (!$split) {
        schedule_keys($lesson, ['period', 'split', 'subject'], $path);
        return ['period' => $period, 'split' => false, 'subject' => schedule_text($lesson['subject'] ?? null, "$path.subject", 500)];
    }
    schedule_keys($lesson, ['period', 'split', 'numerator', 'denominator'], $path);
    if (!array_key_exists('numerator', $lesson) || !array_key_exists('denominator', $lesson)) schedule_error($path, 'Укажите обе половины, пустую — как null.');
    $n = schedule_text($lesson['numerator'], "$path.numerator", 500, true);
    $d = schedule_text($lesson['denominator'], "$path.denominator", 500, true);
    if ($n === null && $d === null) schedule_error($path, 'Полностью пустую пару удалите из списка.');
    if ($settings['weekMode'] === 'single' && $n !== $d) schedule_error($path, 'Чередование недель выключено: объедините разные половины явно.');
    return ['period' => $period, 'split' => true, 'numerator' => $n, 'denominator' => $d];
}
