<?php
declare(strict_types=1);

/** Документы расписаний, импорт и вычисление свободного времени. Внутренний модуль «storage»; загружается фасадом ../schedule.php. */

/**
 * Сохраняет общие настройки с проверкой прав, версии и совместимости всех существующих расписаний.
 *
 * Читает: group_schedules, study_groups. Изменяет: schedule_settings.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $viewer Проверенная учётка: id, name, email, roles, groupId и active; роли не берутся из тела запроса.
 * @param array $input Полный объект {revision:int>=0,timezone:IANA,weekMode:single|alternating,anchorDate:YYYY-MM-DD|null,anchorType:numerator|denominator|null,bells:list<{period:int,start:HH:MM,end:HH:MM}>}. revision должен совпасть с текущим; при alternating нужен якорь понедельника, при single якорь null. Звонки уникальны, упорядочены, не пересекаются.
 * @return array Сохранённые schedule_settings() с увеличенной revision.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function schedule_save_settings(PDO $db, array $viewer, array $input): array
{
    require_role($viewer, 'admin');
    $next = schedule_validate_settings($input);
    $current = schedule_settings($db);
    if ($next['revision'] !== $current['revision']) problem(409, 'SCHEDULE_CHANGED', 'Настройки уже изменены. Обновите страницу.');
    $conflicts = [];
    foreach (rows($db, 'SELECT s.group_id, s.document_json, g.name FROM group_schedules s JOIN study_groups g ON g.id = s.group_id') as $saved) {
        $doc = json_decode($saved['document_json'], true, 32, JSON_THROW_ON_ERROR);
        try { schedule_validate_document($doc, $next); }
        catch (ApiProblem $error) {
            $conflicts[] = ['groupId' => $saved['group_id'], 'groupName' => $saved['name'], 'fields' => $error->fields];
        }
    }
    if ($conflicts) problem(409, 'SCHEDULE_SETTINGS_CONFLICT', 'Новые звонки или режим недель несовместимы с сохранёнными расписаниями. Сначала исправьте их.', ['groupId' => $conflicts[0]['groupId'], 'conflicts' => $conflicts]);
    $next['revision']++;
    execute_sql($db, 'INSERT INTO schedule_settings (id, revision, settings_json, updated_by) VALUES (1, ?, ?, ?) ON DUPLICATE KEY UPDATE revision = VALUES(revision), settings_json = VALUES(settings_json), updated_by = VALUES(updated_by), updated_at = UTC_TIMESTAMP()', [$next['revision'], json_encode($next, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $viewer['id']]);
    return $next;
}

/**
 * Записывает проверенный документ группы, увеличивая версию и сохраняя автора изменения.
 *
 * Изменяет: group_schedules.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $viewer Проверенная учётка: id, name, email, roles, groupId и active; роли не берутся из тела запроса.
 * @param string $groupId Идентификатор существующей учебной группы.
 * @param array $doc Канонический документ группы с периодом, днями, датированными занятиями и статусом.
 * @return array Сохранённый schedule_get() с увеличенной revision и фактическим updatedAt.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function schedule_store_group(PDO $db, array $viewer, string $groupId, array $doc): array
{
    $doc['revision']++;
    execute_sql($db, 'INSERT INTO group_schedules (group_id, revision, status, valid_from, valid_to, document_json, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE revision = VALUES(revision), status = VALUES(status), valid_from = VALUES(valid_from), valid_to = VALUES(valid_to), document_json = VALUES(document_json), updated_by = VALUES(updated_by), updated_at = UTC_TIMESTAMP()',
        [$groupId, $doc['revision'], $doc['status'], $doc['validFrom'], $doc['validTo'], json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $viewer['id']]);
    return schedule_get($db, $groupId);
}

/**
 * Проверяет право администратора и ожидаемую версию перед сохранением полного документа группы.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $viewer Проверенная учётка: id, name, email, roles, groupId и active; роли не берутся из тела запроса.
 * @param string $groupId Идентификатор существующей учебной группы.
 * @param array $input Полный документ {revision:int,status:draft|published,validFrom:YYYY-MM-DD,validTo:YYYY-MM-DD,days:list<day>,datedLessons?:list<lesson>,reviewNotes?:list<string>,reviewConfirmed?:bool,source?:string|null}. day={weekday:1..7,known:bool,dayOff?:{numerator:bool,denominator:bool},lessons:list<cell>}; cell={period:int,split:false,subject:string(1..500)} либо split=true,numerator:string|null,denominator:string|null. Датированные занятия требуют date/subject и period либо startTime/endTime; неизвестный endTime=null разрешён только в draft. Пропуск dayOff означает обе половины false. Пропуск source сохраняет старое; null очищает. revision защищает параллельные правки.
 * @return array Сохранённый schedule_get() после проверки роли, версии и полного документа. Перепроверку резерва вызывает HTTP-обёртка отдельно.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function schedule_save_group(PDO $db, array $viewer, string $groupId, array $input): array
{
    require_role($viewer, 'admin');
    $current = schedule_get($db, $groupId);
    $doc = schedule_validate_document($input, schedule_settings($db));
    if (!array_key_exists('source', $input)) $doc['source'] = $current['source'] ?? null;
    if ($doc['revision'] !== $current['revision']) problem(409, 'SCHEDULE_CHANGED', 'Расписание уже изменено. Обновите страницу.');
    // Пропуск поля в форме не снимает обязательную проверку неоднозначностей исходного расписания.
    if ($current['reviewNotes'] && !$current['reviewConfirmed'] && !$doc['reviewConfirmed']) {
        $doc['reviewNotes'] = array_values(array_unique(array_merge($current['reviewNotes'], $doc['reviewNotes'])));
        if ($doc['status'] === 'published') schedule_error('reviewConfirmed', 'Подтвердите проверку замечаний исходника.');
    }
    return schedule_store_group($db, $viewer, $groupId, $doc);
}
