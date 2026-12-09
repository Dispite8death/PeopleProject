<?php
declare(strict_types=1);

/** Документы расписаний, импорт и вычисление свободного времени. Внутренний модуль «availability-intervals»; загружается фасадом ../schedule.php. */

/**
 * Возвращает доступность действующей группы только по опубликованному расписанию; отсутствие данных не означает свободное время.
 *
 * Читает: group_schedules, study_groups.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $groupId Идентификатор существующей учебной группы.
 * @param string $startsAt Начало интервала в ISO 8601 с часовым поясом.
 * @param string $endsAt Конец интервала в ISO 8601 с часовым поясом; граница не включается.
 * @param bool $requireActive true для legacy; false только для подтверждённой direct-группы без ответственных.
 * @return array{status:string,reason:string} Доступность группы; busy может содержать детали пересечения.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function schedule_availability(PDO $db, string $groupId, string $startsAt, string $endsAt, bool $requireActive = true): array
{
    // В БД даты заявки — UTC DATETIME; внешний интервал приходит в ISO 8601 с часовым поясом.
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $startsAt)) $startsAt = str_replace(' ', 'T', $startsAt) . 'Z';
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $endsAt)) $endsAt = str_replace(' ', 'T', $endsAt) . 'Z';
    $group = row($db, 'SELECT status FROM study_groups WHERE id = ?', [$groupId]);
    if (!$group || ($requireActive && $group['status'] !== 'active')) return ['status' => 'unknown', 'reason' => 'Группа отсутствует или ещё не активирована.'];
    $stored = row($db, 'SELECT document_json FROM group_schedules WHERE group_id = ?', [$groupId]);
    return schedule_evaluate(schedule_settings($db), $stored ? json_decode($stored['document_json'], true, 32, JSON_THROW_ON_ERROR) : null, $startsAt, $endsAt);
}

/**
 * Определяет доступность студента через его текущую группу; неизвестное членство возвращает unknown.
 *
 * Читает: group_memberships.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $userId Внутренний идентификатор пользователя платформы, не MAX-id и не внешний логин.
 * @param string $startsAt Начало интервала в ISO 8601 с часовым поясом.
 * @param string $endsAt Конец интервала в ISO 8601 с часовым поясом; граница не включается.
 * @param bool $requireActive true для legacy; direct-заявка передаёт false, сохраняя неизвестные расписания закрытыми.
 * @return array{status:string,reason:string} Доступность по расписанию текущей группы студента.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function schedule_student_availability(PDO $db, string $userId, string $startsAt, string $endsAt, bool $requireActive = true): array
{
    $membership = row($db, 'SELECT group_id FROM group_memberships WHERE user_id = ?', [$userId]);
    if (!$membership) return ['status' => 'unknown', 'reason' => 'У студента не указана учебная группа.'];
    return schedule_availability($db, $membership['group_id'], $startsAt, $endsAt, $requireActive) + ['groupId' => $membership['group_id']];
}

/**
 * Создаёт единообразный результат неизвестной доступности с человеческой причиной.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param string $reason Человеческое объяснение, почему подтверждённый результат определить нельзя.
 * @return array{status:string,reason:string} Результат status=unknown и объяснение неопределённости.
 */
function schedule_unknown_result(string $reason): array
{
    return ['status' => 'unknown', 'reason' => $reason];
}

/**
 * Проверяет ISO-интервал и переводит его в часовой пояс расписания, отклоняя несуществующие даты.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param string $timezone IANA-имя часового пояса расписания, например Asia/Magadan.
 * @param string $startsAt Начало интервала в ISO 8601 с часовым поясом.
 * @param string $endsAt Конец интервала в ISO 8601 с часовым поясом; граница не включается.
 * @return array{0:DateTimeZone,1:DateTimeImmutable,2:DateTimeImmutable}|null Проверенная зона, локальное начало/конец либо null при ошибке.
 */
function schedule_evaluation_interval(string $timezone, string $startsAt, string $endsAt): ?array
{
    try {
        $zone = new DateTimeZone($timezone);
        $dates = [];
        foreach ([$startsAt, $endsAt] as $value) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $value)) return null;
            $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
            $errors = DateTimeImmutable::getLastErrors();
            if ($errors && ($errors['warning_count'] || $errors['error_count'])) return null;
            $dates[] = $date->setTimezone($zone);
        }
        return [$zone, $dates[0], $dates[1]];
    } catch (Exception) {
        return null;
    }
}

/**
 * Собирает недельные и датированные интервалы одного дня либо объясняет нехватку исходных данных.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param ?array $day Нормализованный день недели с known/dayOff/lessons либо null при отсутствии данных.
 * @param array $dated Набор датированных занятий; в импортирующих функциях пополняется по ссылке.
 * @param array $bells Словарь period => интервал start/end из проверенных звонков.
 * @param string $type Тип недели single, numerator либо denominator.
 * @param string $date Календарная дата YYYY-MM-DD либо объект даты в часовом поясе расписания.
 * @return array{0:array,1:?string} Интервалы занятий и nullable причина неизвестности.
 */
function schedule_evaluation_day(?array $day, array $dated, array $bells, string $type, string $date): array
{
    $intervals = [];
    if ($day && $day['known']) foreach ($day['lessons'] as $lesson) {
        if ($lesson['split'] && $type === 'single' && $lesson['numerator'] !== $lesson['denominator']) return [[], 'Половины недельной пары не объединены.'];
        $subject = $lesson['split'] ? ($type === 'single' ? $lesson['numerator'] : $lesson[$type]) : $lesson['subject'];
        if ($subject === null) continue;
        $bell = $bells[$lesson['period']] ?? null;
        if (!$bell) return [[], 'Не найдено время одной из пар.'];
        $intervals[] = ['start' => $bell['start'], 'end' => $bell['end'], 'period' => $lesson['period'], 'subject' => $subject];
    }
    foreach ($dated as $lesson) {
        if ($lesson['date'] !== $date) continue;
        if (isset($lesson['period'])) {
            $bell = $bells[$lesson['period']] ?? null;
            if (!$bell) return [[], 'Не найдено время датированного занятия.'];
            $intervals[] = ['start' => $bell['start'], 'end' => $bell['end'], 'period' => $lesson['period'], 'subject' => $lesson['subject']];
        } else {
            if (!$lesson['endTime']) return [[], 'Неизвестно окончание датированного занятия.'];
            $intervals[] = ['start' => $lesson['startTime'], 'end' => $lesson['endTime'], 'subject' => $lesson['subject']];
        }
    }
    return [$intervals, null];
}
