<?php
declare(strict_types=1);
require_once __DIR__ . '/teacher-contract.php';
require_once __DIR__ . '/teacher-audience.php';

/**
 * Даёт ограниченную страницу групп без ФИО/контактов ответственных и студентов.
 * @param PDO $db БД. @param array $settings groupProvider. @param array $input Версия/teacher/offset/limit/search?.
 * @return array{groups:array,pagination:array} DTO externalId|null/name/selectable/reason/availability=unknown.
 * @throws ApiProblem При неподтверждённой личности/ID/странице; unmapped/пустой состав видимы с причиной недоступности.
 */
function onec_teacher_groups(PDO $db, array $settings, array $input): array
{
    $teacher = onec_teacher_validate($input, ['offset', 'limit', 'search'], $settings);
    onec_teacher_viewer($db, $settings, $teacher);
    $page = onec_teacher_page($input);
    if (array_key_exists('search', $input) && !is_string($input['search'])) problem(422, 'VALIDATION_ERROR', 'search должен быть строкой.');
    $search = array_key_exists('search', $input) ? text_field($input, 'search', 120, false) : '';
    return analytics_read($db, function () use ($db, $settings, $page, $search): array {
        $where = $search === '' ? '' : " WHERE LOCATE(?, g.name)>0";
        $params = $search === '' ? [] : [$search];
        $total = (int)row($db, 'SELECT COUNT(*) AS n FROM study_groups g' . $where, $params)['n'];
        $groups = array_map('onec_teacher_group_dto', onec_teacher_group_records($db, $settings, $search, $page['offset'], $page['limit']));
        return ['groups' => $groups, 'pagination' => $page + ['total' => $total]];
    });
}

/**
 * Читает один и тот же каталог для обычного списка и аннотаций расписания, включая unmapped/пустые группы.
 * @param PDO $db Своя БД. @param array $settings groupProvider. @param string $search Подстрока имени либо пустая строка.
 * @param int $offset Проверенный неотрицательный сдвиг. @param int $limit Проверенный сервером предел строк 1..5001.
 * @return list<array> Внутренние id/name/status/external_id/student_count; DTO исключает внутренние id и персональные строки.
 * @throws LogicException При неверном серверном диапазоне. Только SELECT; не подключается к внешней БД.
 */
function onec_teacher_group_records(PDO $db, array $settings, string $search, int $offset, int $limit): array
{
    if ($offset < 0 || $limit < 1 || $limit > 5001) throw new LogicException('Invalid catalogue read range.');
    $where = $search === '' ? '' : ' WHERE LOCATE(?, g.name)>0';
    $params = $search === '' ? [] : [$search];
    $sql = "SELECT g.id,g.name,g.status,d.external_id,
        (SELECT COUNT(*) FROM group_memberships m JOIN users u ON u.id=m.user_id
            JOIN user_roles ur ON ur.user_id=u.id AND ur.role='student'
            WHERE m.group_id=g.id AND u.active=1 AND u.directory_enabled=1) AS student_count FROM study_groups g
        LEFT JOIN directory_groups d ON d.group_id=g.id AND d.provider_id=?" . $where
        . ' ORDER BY g.name,g.id LIMIT ' . $limit . ' OFFSET ' . $offset;
    return rows($db, $sql, [$settings['groupProvider'], ...$params]);
}

/**
 * Исключает локальные ID ответственных; внешний ID — только из явного group mapping.
 * @param array $group Строка study_groups + nullable external_id. @return array Без персональных полей.
 * Не меняет БД; direct-состав не зависит от наличия куратора/старосты или legacy draft/active-статуса.
 */
function onec_teacher_group_dto(array $group): array
{
    $mapped = is_string($group['external_id']) && $group['external_id'] !== '';
    $ready = (int)$group['student_count'] > 0;
    $reason = !$mapped ? 'Группа ещё не связана с подтверждённым каталогом.'
        : (!$ready ? 'У группы пока нет подтверждённого состава студентов.' : '');
    return ['externalId' => $group['external_id'], 'name' => $group['name'], 'selectable' => $mapped && $ready,
        'reason' => $reason, 'availability' => 'unknown'];
}

/**
 * Проверяет свободность прежним schedule()/доменным подбором; неизвестное расписание не становится свободным.
 * @param PDO $db БД. @param array $settings source/groupProvider. @param array $input Версия/teacher/startsAt/endsAt/offset?/limit?/search?/onlyFree?.
 * onlyFree: bool; missing=false/null запрещён. false сохраняет весь каталог и ручной выбор ready busy/unknown; true требует free+состав.
 * @return array groups с числом свободных студентов, interval в UTC, pagination по отфильтрованной выдаче и hasKnownSchedule; без людей.
 * @throws ApiProblem При неверном bool/интервале свыше 31 суток/датах/роли. Только своя БД; внешний источник не запрашивается.
 */
function onec_teacher_availability(PDO $db, array $settings, array $input): array
{
    $teacher = onec_teacher_validate($input, ['startsAt', 'endsAt', 'offset', 'limit', 'search', 'onlyFree'], $settings);
    if (array_key_exists('onlyFree', $input) && !is_bool($input['onlyFree'])) problem(422, 'VALIDATION_ERROR', 'onlyFree должен быть boolean.');
    $onlyFree = $input['onlyFree'] ?? false;
    $viewer = onec_teacher_viewer($db, $settings, $teacher);
    $page = onec_teacher_page($input);
    if (array_key_exists('search', $input) && !is_string($input['search'])) problem(422, 'VALIDATION_ERROR', 'search должен быть строкой.');
    $search = array_key_exists('search', $input) ? text_field($input, 'search', 120, false) : '';
    return analytics_read($db, function () use ($db, $settings, $input, $viewer, $page, $search, $onlyFree): array {
        $selection = (new WorkspaceService($db, $viewer))->availabilityDirect(array_intersect_key($input, array_flip(['startsAt', 'endsAt'])), onec_teacher_catalogue_ids($db, $settings));
        $catalogue = onec_teacher_group_records($db, $settings, $search, 0, 5001);
        if (count($catalogue) > 5000) problem(503, 'CATALOGUE_TOO_LARGE', 'Каталог групп превышает допустимый размер для подбора.');
        $items = onec_teacher_availability_items($catalogue, $selection, $onlyFree);
        return ['groups' => array_slice($items, $page['offset'], $page['limit']), 'pagination' => $page + ['total' => count($items)],
            'interval' => ['startsAt' => str_replace(' ', 'T', utc_date($input, 'startsAt')) . 'Z', 'endsAt' => str_replace(' ', 'T', utc_date($input, 'endsAt')) . 'Z'],
            'hasKnownSchedule' => $selection['hasKnownSchedule']];
    });
}

/**
 * Объединяет полный каталог с рассчитанным расписанием, не превращая аннотацию busy/unknown в запрет ручной аудитории.
 * @param list<array> $catalogue Проверенные строки каталога, максимум5000. @param array $selection groups/eligibleGroupIds/hasKnownSchedule.
 * @param bool $onlyFree false: базовый mapped+active-student допуск; true: дополнительно known-free+доступный состав.
 * @return list<array> Узкие group DTO; пустые/unmapped видимы с причиной при false. Только массивы, без SQL/сети/изменений БД.
 */
function onec_teacher_availability_items(array $catalogue, array $selection, bool $onlyFree): array
{
    $calendar = array_column($selection['groups'], null, 'groupId');
    $items = [];
    foreach ($catalogue as $group) {
        $base = onec_teacher_group_dto($group);
        $schedule = $calendar[$group['id']] ?? null;
        $status = $schedule['status'] ?? 'unknown';
        $available = $schedule['availableStudents'] ?? 0;
        $free = $base['selectable'] && $status === 'free' && $available > 0
            && in_array($group['id'], $selection['eligibleGroupIds'], true);
        if ($onlyFree && !$free) continue;
        $items[] = array_replace($base, ['availability' => $status,
            'reason' => $base['selectable'] ? ($schedule['reason'] ?? 'Нет подтверждённых данных расписания.') : $base['reason'],
            'availableStudents' => $available, 'totalStudents' => (int)$group['student_count']]);
    }
    return $items;
}
