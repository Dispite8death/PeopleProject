<?php
declare(strict_types=1);

/** Документы расписаний, импорт и вычисление свободного времени. Внутренний модуль «availability»; загружается фасадом ../schedule.php. */

/**
 * Определяет single, numerator или denominator по опорному понедельнику и чередованию недель.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $settings Проверенные настройки соответствующей подсистемы, загруженные на сервере.
 * @param DateTimeImmutable $date Календарная дата YYYY-MM-DD либо объект даты в часовом поясе расписания.
 * @return ?string Строка результата либо null, если применимого значения нет.
 */
function schedule_week_type(array $settings, DateTimeImmutable $date): ?string
{
    if ($settings['weekMode'] === 'single') return 'single';
    if (!$settings['anchorDate'] || !in_array($settings['anchorType'], ['numerator', 'denominator'], true)) return null;
    $zone = new DateTimeZone($settings['timezone']);
    // Чередование считаем календарными днями: смена часового пояса и номер ISO-недели не меняют чётность.
    $anchor = new DateTimeImmutable($settings['anchorDate'], $zone);
    $monday = $date->setTimezone($zone)->setTime(0, 0)->modify('monday this week');
    $difference = (int)$anchor->diff($monday)->format('%r%a');
    $same = (abs(intdiv($difference, 7)) % 2) === 0;
    return $same ? $settings['anchorType'] : ($settings['anchorType'] === 'numerator' ? 'denominator' : 'numerator');
}

/**
 * Преобразует локальное время занятия в интервал, отклоняя неоднозначные часы при смене часового пояса.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param string $date Календарная дата YYYY-MM-DD либо объект даты в часовом поясе расписания.
 * @param string $start Локальное начало занятия HH:MM.
 * @param string $end Локальный конец занятия HH:MM.
 * @param DateTimeZone $zone Проверенный часовой пояс для локальных интервалов.
 * @return ?array Проверенные данные операции либо null при отсутствии допустимого контекста.
 */
function schedule_local_interval(string $date, string $start, string $end, DateTimeZone $zone): ?array
{
    $a = new DateTimeImmutable("$date $start:00", $zone);
    $b = new DateTimeImmutable("$date $end:00", $zone);
    if ($a->format('Y-m-d H:i') !== "$date $start" || $b->format('Y-m-d H:i') !== "$date $end" || $b <= $a) return null;
    // При осеннем переводе часов одно местное время может обозначать два разных момента.
    $naive = new DateTimeImmutable("$date 12:00:00", new DateTimeZone('UTC'));
    $offsets = array_unique(array_column($zone->getTransitions($naive->getTimestamp() - 172800, $naive->getTimestamp() + 172800) ?: [], 'offset'));
    foreach ([$start, $end] as $time) {
        $clock = (new DateTimeImmutable("$date $time:00", new DateTimeZone('UTC')))->getTimestamp();
        $matches = 0;
        foreach ($offsets as $offset) if ((new DateTimeImmutable('@' . ($clock - $offset)))->setTimezone($zone)->format('Y-m-d H:i') === "$date $time") $matches++;
        if (count($offsets) && $matches !== 1) return null;
    }
    return [$a, $b];
}

/**
 * Сопоставляет интервал заявки с календарём группы: busy, free либо unknown с приоритетом подтверждённого пересечения.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $settings Проверенные настройки соответствующей подсистемы, загруженные на сервере.
 * @param ?array $doc Канонический документ группы с периодом, днями, датированными занятиями и статусом.
 * @param string $startsAt Начало интервала в ISO 8601 с часовым поясом.
 * @param string $endsAt Конец интервала в ISO 8601 с часовым поясом; граница не включается.
 * @return array{status:string,reason:string,date?:string,startsAt?:string,endsAt?:string} Статус free/busy/unknown; при busy добавляется подтверждённый конфликт.
 */
function schedule_evaluate(array $settings, ?array $doc, string $startsAt, string $endsAt): array
{
    if (!$doc || ($doc['status'] ?? null) !== 'published') return schedule_unknown_result('Для группы нет опубликованного расписания.');
    if (!empty($doc['reviewNotes']) && !($doc['reviewConfirmed'] ?? false)) return schedule_unknown_result('Данные исходника требуют проверки.');
    if (!$settings['bells']) return schedule_unknown_result('Не настроено время пар.');
    $interval = schedule_evaluation_interval($settings['timezone'], $startsAt, $endsAt);
    if ($interval === null) return schedule_unknown_result('Некорректный интервал.');
    [$zone, $start, $end] = $interval;
    if ($end <= $start || $end->getTimestamp() - $start->getTimestamp() > 31 * 86400) return schedule_unknown_result('Подбор по расписанию доступен для интервала до 31 суток.');
    $last = $end->modify('-1 microsecond')->format('Y-m-d');
    if ($start->format('Y-m-d') < $doc['validFrom'] || $last > $doc['validTo']) return schedule_unknown_result('Интервал выходит за срок действия расписания.');
    $bells = array_column($settings['bells'], null, 'period');
    $days = array_column($doc['days'], null, 'weekday');
    if (!isset($days[7])) $days[7] = schedule_default_sunday();
    $unknownReason = null;
    for ($date = $start->setTime(0, 0); $date->format('Y-m-d') <= $last; $date = $date->modify('+1 day')) {
        $isoDate = $date->format('Y-m-d');
        $type = schedule_week_type($settings, $date);
        if ($type === null) return schedule_unknown_result('Не задана привязка недель к календарю.');
        $day = $days[(int)$date->format('N')] ?? null;
        if (!$day || !$day['known']) $unknownReason = 'Для одного из дней расписание неизвестно.';
        [$intervals, $error] = schedule_evaluation_day($day, $doc['datedLessons'], $bells, $type, $isoDate);
        if ($error !== null) return schedule_unknown_result($error);
        foreach ($intervals as $lesson) {
            $local = schedule_local_interval($isoDate, $lesson['start'], $lesson['end'], $zone);
            if (!$local) return schedule_unknown_result('Время занятия неоднозначно в выбранном часовом поясе.');
            if ($start < $local[1] && $end > $local[0]) return ['status' => 'busy', 'reason' => 'В это время у группы занятие.', 'date' => $isoDate,
                'startsAt' => $local[0]->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                'endsAt' => $local[1]->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')];
        }
    }
    return $unknownReason !== null ? schedule_unknown_result($unknownReason) : ['status' => 'free', 'reason' => 'Занятий в указанном интервале нет.'];
}
