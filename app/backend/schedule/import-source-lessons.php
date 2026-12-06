<?php
declare(strict_types=1);

/** Документы расписаний, импорт и вычисление свободного времени. Внутренний модуль «import-source-lessons»; загружается фасадом ../schedule.php. */

/**
 * Возвращает соответствие русских названий дней ISO-номерам 1–7 для исходных расписаний.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @return array<string,int> Соответствие русских названий дней ISO-номерам 1–7.
 */
function schedule_import_weekdays(): array
{
    return ['Понедельник' => 1, 'Вторник' => 2, 'Среда' => 3, 'Четверг' => 4, 'Пятница' => 5, 'Суббота' => 6, 'Воскресенье' => 7];
}

/**
 * Разделяет недельное повторение и набор точных дат одной исходной ячейки; объединять их не разрешает.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $lesson Проверяемая ячейка/занятие: номер пары, недельные половины либо датированные варианты.
 * @param string $name Название исходной группы, используемое только для сопоставления и замечаний.
 * @param string $dayName Русское название дня из исходника, используемое в замечаниях.
 * @param int $weekday ISO-номер дня недели: понедельник 1, воскресенье 7.
 * @param string $from Включительное начало периода действия YYYY-MM-DD.
 * @param string $to Включительный конец периода действия YYYY-MM-DD.
 * @param array $dated Набор датированных занятий; в импортирующих функциях пополняется по ссылке. Изменяется по ссылке.
 * @param array $notes Список ручных замечаний; пополняется по ссылке, не считается подтверждением. Изменяется по ссылке.
 * @param int $skipped Счётчик дат вне выбранного периода, увеличиваемый по ссылке. Изменяется по ссылке.
 * @return ?array Проверенные данные операции либо null при отсутствии допустимого контекста.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function schedule_import_raw_lesson(array $lesson, string $name, string $dayName, int $weekday, string $from, string $to, array &$dated, array &$notes, int &$skipped): ?array
{
    $period = $lesson['period'];
    $weekly = null;
    if (array_key_exists('date_variants', $lesson)) {
        if (array_key_exists('numerator', $lesson) || array_key_exists('denominator', $lesson)) schedule_error('lesson', 'Даты и недельное повторение в одной ячейке несовместимы.');
        foreach (schedule_list($lesson['date_variants'], 'date_variants', 20) as $variant) schedule_import_date_variant($variant, $period, $name, $dayName, $weekday, $from, $to, $dated, $notes, $skipped);
    } else {
        if (!array_key_exists('numerator', $lesson) || !array_key_exists('denominator', $lesson)) schedule_error('lesson', 'Нужны обе половины недельной пары.');
        $n = schedule_text($lesson['numerator'], 'numerator', 500, true);
        $d = schedule_text($lesson['denominator'], 'denominator', 500, true);
        if ($n === null && $d === null) return null;
        $weekly = $n === $d ? ['period' => $period, 'split' => false, 'subject' => $n] : ['period' => $period, 'split' => true, 'numerator' => $n, 'denominator' => $d];
    }
    if (isset($lesson['requires_review']) && schedule_bool($lesson['requires_review'], 'requires_review')) $notes[] = "$name: $dayName, пара $period — проверьте исходную ячейку.";
    if (isset($lesson['note'])) $notes[] = schedule_text($lesson['note'], 'lesson.note', 1000);
    return $weekly;
}

/**
 * Добавляет вариант занятия по точным датам, проверяя день недели, повторы и попадание в период.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param mixed $raw Непроверенный объект исходника; сначала проверяются тип и допустимые ключи.
 * @param int $period Номер пары, связанный с отдельной настройкой звонков.
 * @param string $name Название исходной группы, используемое только для сопоставления и замечаний.
 * @param string $dayName Русское название дня из исходника, используемое в замечаниях.
 * @param int $weekday ISO-номер дня недели: понедельник 1, воскресенье 7.
 * @param string $from Включительное начало периода действия YYYY-MM-DD.
 * @param string $to Включительный конец периода действия YYYY-MM-DD.
 * @param array $dated Набор датированных занятий; в импортирующих функциях пополняется по ссылке. Изменяется по ссылке.
 * @param array $notes Список ручных замечаний; пополняется по ссылке, не считается подтверждением. Изменяется по ссылке.
 * @param int $skipped Счётчик дат вне выбранного периода, увеличиваемый по ссылке. Изменяется по ссылке.
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function schedule_import_date_variant(mixed $raw, int $period, string $name, string $dayName, int $weekday, string $from, string $to, array &$dated, array &$notes, int &$skipped): void
{
    $variant = schedule_object($raw, 'date_variants');
    schedule_keys($variant, ['subject', 'dates', 'dates_complete'], 'date_variants');
    $subject = schedule_text($variant['subject'] ?? null, 'subject');
    if (!schedule_bool($variant['dates_complete'] ?? null, 'dates_complete')) $notes[] = "$name: $dayName, пара $period — часть дат в исходнике обрезана.";
    $seen = [];
    foreach (schedule_list($variant['dates'] ?? null, 'dates', 366) as $date) {
        $date = schedule_date($date, 'dates');
        if ((int)(new DateTimeImmutable($date))->format('N') !== $weekday) schedule_error('dates', 'Дата не соответствует дню недели исходной ячейки.');
        if (isset($seen[$date])) schedule_error('dates', 'Дата в одном варианте повторяется.');
        $seen[$date] = true;
        if ($date < $from || $date > $to) { $skipped++; continue; }
        $key = "$date:$period";
        if (isset($dated[$key])) $dated[$key]['subject'] .= ' / ' . $subject;
        else $dated[$key] = ['date' => $date, 'period' => $period, 'subject' => $subject];
    }
}
