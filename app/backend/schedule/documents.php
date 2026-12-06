<?php
declare(strict_types=1);

/** Документы расписаний, импорт и вычисление свободного времени. Внутренний модуль «documents»; загружается фасадом ../schedule.php. */

/**
 * Создаёт несохранённый черновик расписания существующей группы с начальными полями редактора.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $group Прочитанная запись учебной группы с id/name/status и назначенными ответственными.
 * @return array Черновик: groupId/groupName/exists=false/revision=0/status=draft/validFrom/validTo/days/datedLessons/reviewNotes/reviewConfirmed.
 */
function schedule_empty_group(array $group): array
{
    return ['groupId' => $group['id'], 'groupName' => $group['name'], 'exists' => false,
        'revision' => 0, 'status' => 'draft', 'validFrom' => null, 'validTo' => null,
        'days' => schedule_unknown_days(), 'datedLessons' => [], 'reviewNotes' => [], 'reviewConfirmed' => false];
}

/**
 * Читает документ группы либо возвращает её пустой черновик, добавляя фактическую версию и служебные признаки.
 *
 * Читает: group_schedules, study_groups.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $groupId Идентификатор существующей учебной группы.
 * @return array Документ schedule_validate_document() с groupId/groupName/exists/updatedAt либо schedule_empty_group() без сохранения.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function schedule_get(PDO $db, string $groupId): array
{
    $group = row($db, 'SELECT id, name FROM study_groups WHERE id = ?', [$groupId]);
    if (!$group) problem(404, 'NOT_FOUND', 'Группа не найдена.');
    $stored = row($db, 'SELECT * FROM group_schedules WHERE group_id = ?', [$groupId]);
    if (!$stored) return schedule_empty_group($group);
    $doc = json_decode($stored['document_json'], true, 32, JSON_THROW_ON_ERROR);
    return array_merge($doc, ['groupId' => $groupId, 'groupName' => $group['name'], 'exists' => true,
        'revision' => (int)$stored['revision'], 'status' => $stored['status'],
        'validFrom' => $stored['valid_from'], 'validTo' => $stored['valid_to'], 'updatedAt' => str_replace(' ', 'T', $stored['updated_at']) . 'Z']);
}

/**
 * Проверяет целый канонический документ: период, неделю, датированные занятия, неоднозначности и условия публикации.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $input Канонический объект revision/status/validFrom/validTo/days/datedLessons/reviewNotes/reviewConfirmed/source.
 * @param array $settings Проверенные настройки соответствующей подсистемы, загруженные на сервере.
 * @return array{revision:int,status:string,validFrom:string,validTo:string,days:array,datedLessons:array,reviewNotes:array,reviewConfirmed:bool,source:?string} Нормализованный документ; публикация разрешена только при достаточных подтверждённых данных.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function schedule_validate_document(array $input, array $settings): array
{
    schedule_keys($input, ['revision', 'status', 'validFrom', 'validTo', 'days', 'datedLessons', 'reviewNotes', 'reviewConfirmed', 'source'], 'schedule');
    $revision = schedule_int($input['revision'] ?? null, 'revision', 0, 2147483646);
    $status = $input['status'] ?? null;
    if (!in_array($status, ['draft', 'published'], true)) schedule_error('status', 'Выберите draft или published.');
    $from = schedule_date($input['validFrom'] ?? null, 'validFrom');
    $to = schedule_date($input['validTo'] ?? null, 'validTo');
    if ($to < $from || (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > 730) schedule_error('validTo', 'Период должен быть от одного дня до двух лет.');
    $bells = array_column($settings['bells'], null, 'period');
    $days = schedule_validate_days($input['days'] ?? null, $settings, $bells);
    $dated = schedule_validate_dated($input['datedLessons'] ?? [], $from, $to, $status, $bells);
    $notes = [];
    foreach (schedule_list($input['reviewNotes'] ?? [], 'reviewNotes', 100) as $index => $note) $notes[] = schedule_text($note, "reviewNotes.$index", 1000);
    $confirmed = schedule_bool($input['reviewConfirmed'] ?? false, 'reviewConfirmed');
    if ($status === 'published') {
        if (!$settings['bells']) schedule_error('status', 'Сначала настройте звонки.');
        if ($notes && !$confirmed) schedule_error('reviewConfirmed', 'Проверьте отмеченные неоднозначности и подтвердите результат.');
        if (!array_filter($days, fn($day) => $day['known']) && !$dated) schedule_error('days', 'Для публикации нужен хотя бы один известный день или датированное занятие.');
    }
    return ['revision' => $revision, 'status' => $status, 'validFrom' => $from, 'validTo' => $to,
        'days' => array_values($days), 'datedLessons' => $dated, 'reviewNotes' => array_values(array_unique($notes)), 'reviewConfirmed' => $confirmed,
        'source' => schedule_text($input['source'] ?? null, 'source', 500, true)];
}
