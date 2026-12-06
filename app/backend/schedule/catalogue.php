<?php
declare(strict_types=1);

/** Документы расписаний, импорт и вычисление свободного времени. Внутренний модуль «catalogue»; загружается фасадом ../schedule.php. */

/**
 * Собирает административный список групп, наличие расписаний, их версии и состояния публикации.
 *
 * Читает: group_schedules, study_groups.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @return array{settings:array,groups:array,counts:array} Общие настройки, группы с версиями/замечаниями и counts groups/published/draft/missing.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function schedule_admin_overview(PDO $db): array
{
    $groups = [];
    $counts = ['groups' => 0, 'published' => 0, 'draft' => 0, 'missing' => 0];
    foreach (rows($db, 'SELECT g.id, g.name, g.status, s.status AS schedule_status, s.revision, s.valid_from, s.valid_to, s.document_json FROM study_groups g LEFT JOIN group_schedules s ON s.group_id = g.id ORDER BY g.name') as $g) {
        $exists = $g['revision'] !== null;
        $doc = $exists ? json_decode($g['document_json'], true, 32, JSON_THROW_ON_ERROR) : [];
        $review = !empty($doc['reviewNotes']) && !($doc['reviewConfirmed'] ?? false);
        $groups[] = ['id' => $g['id'], 'name' => $g['name'], 'status' => $g['status'], 'hasSchedule' => $exists,
            'scheduleStatus' => $g['schedule_status'], 'revision' => $exists ? (int)$g['revision'] : 0,
            'validFrom' => $g['valid_from'], 'validTo' => $g['valid_to'], 'requiresReview' => $review];
        $counts['groups']++;
        $counts[$exists ? $g['schedule_status'] : 'missing']++;
    }
    return ['settings' => schedule_settings($db), 'groups' => $groups, 'counts' => $counts];
}

/**
 * Возвращает кабинету состояние подключения расписаний, не выдавая неизвестность за отсутствие занятий.
 *
 * Читает: group_schedules, study_groups.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @return array{connected:bool,demoAvailable:bool,publishedGroups:int,timezone:string,weekMode:string} Подключённость подтверждается звонками и опубликованными документами активных групп.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function schedule_status(PDO $db): array
{
    $settings = schedule_settings($db);
    $count = (int)row($db, "SELECT COUNT(*) AS n FROM group_schedules s JOIN study_groups g ON g.id = s.group_id WHERE s.status = 'published' AND g.status = 'active'")['n'];
    return ['connected' => (bool)$settings['bells'] && $count > 0, 'demoAvailable' => false,
        'publishedGroups' => $count, 'timezone' => $settings['timezone'], 'weekMode' => $settings['weekMode']];
}

/**
 * Оставляет только поля канонического документа расписания, исключая служебные атрибуты хранения.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $doc Канонический документ группы с периодом, днями, датированными занятиями и статусом.
 * @return array Только revision/status/validFrom/validTo/days/datedLessons/reviewNotes/reviewConfirmed/source.
 */
function schedule_document_fields(array $doc): array
{
    return array_intersect_key($doc, array_flip(['revision', 'status', 'validFrom', 'validTo', 'days', 'datedLessons', 'reviewNotes', 'reviewConfirmed', 'source']));
}

/**
 * Возвращает известное свободное воскресенье для обеих недель без вымышленных занятий.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @return array{weekday:int,known:bool,dayOff:array,lessons:array} Воскресенье 7, known=true, обе недели свободны, список пар пуст.
 */
function schedule_default_sunday(): array
{
    return ['weekday' => 7, 'known' => true, 'dayOff' => ['numerator' => true, 'denominator' => true], 'lessons' => []];
}

/**
 * Создаёт неделю с неизвестными буднями и свободным воскресеньем по умолчанию.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @return list<array> Семь дней: понедельник–суббота неизвестны, воскресенье свободно по умолчанию.
 */
function schedule_unknown_days(): array
{
    return array_map(fn($weekday) => $weekday === 7 ? schedule_default_sunday() : ['weekday' => $weekday, 'known' => false,
        'dayOff' => ['numerator' => false, 'denominator' => false], 'lessons' => []], range(1, 7));
}
