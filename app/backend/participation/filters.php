<?php
declare(strict_types=1);

/** Профили участия по завершённым мероприятиям. Внутренний модуль «filters»; загружается фасадом ../participation-profiles.php. */

/**
 * Явно описывает область профилей: завершённые заявки, историческая группа и отсутствие доказательства посещения.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @return array lifecycle=completed, исключённые статусы, правило исторической группы и ограничения доказательства посещения.
 */
function participation_profile_scope(): array
{
    return ['lifecycle' => 'completed', 'excludedLifecycles' => ['active', 'cancelled'],
        'attendanceConfirmed' => false, 'declinesMayIncludeAutomatic' => true,
        'reservationIsNotNoResponse' => true, 'historicalGroupSource' => 'invitations.group_id'];
}

/**
 * Проверяет вид профиля, поиск, страницу и размер выдачи; запрещает неожиданные параметры.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции. Читаемые ключи: kind, search.
 * @param bool $list true разрешает параметр вида списка students/groups; false проверяет фильтр одного профиля.
 * @return array Проверенные search/page/perPage и kind, если запрошен список профилей.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function participation_profile_query(array $input, bool $list = false): array
{
    reject_unknown_fields($input, $list ? ['kind', 'search', 'page', 'perPage'] : ['page', 'perPage']);
    $filters = ['page' => analytics_positive_int($input, 'page', 1, 100000),
        'perPage' => analytics_positive_int($input, 'perPage', 20, 100)];
    if (!$list) return $filters;
    $kind = $input['kind'] ?? 'students';
    if (!is_string($kind) || !in_array($kind, ['students', 'groups'], true)) {
        problem(422, 'VALIDATION_ERROR', 'Выберите вид профилей.', ['kind' => 'Допустимы students или groups.']);
    }
    $search = $input['search'] ?? '';
    if (!is_string($search) || !mb_check_encoding($search, 'UTF-8') || mb_strlen(trim($search)) > 200 || preg_match('/[\x00-\x1f\x7f]/', $search)) {
        problem(422, 'VALIDATION_ERROR', 'Проверьте строку поиска.', ['search' => 'Не более 200 символов без управляющих знаков.']);
    }
    return $filters + ['kind' => $kind, 'search' => trim($search)];
}

/**
 * Вычисляет серверные номера страниц и общий объём результата без клиентского усечения.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $filters Нормализованные фильтры периода, вида, поиска и серверной пагинации.
 * @param int $total Полное число подходящих строк до применения LIMIT/OFFSET.
 * @return array{page:int,perPage:int,total:int,pages:int} Метаданные серверной страницы, рассчитанные по полному числу результатов.
 */
function participation_profile_pagination(array $filters, int $total): array
{
    return ['page' => $filters['page'], 'perPage' => $filters['perPage'], 'total' => $total,
        'pages' => max(1, (int)ceil($total / $filters['perPage']))];
}

/**
 * Экранирует специальные символы LIKE, чтобы поиск имени не изменял структуру шаблона SQL.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param string $search Пользовательская строка поиска; специальные символы SQL LIKE экранируются.
 * @return string Проверенная строка результата, описанного в назначении функции.
 */
function participation_profile_pattern(string $search): string
{
    return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
}

/**
 * Проверяет допустимую форму идентификатора профиля до запроса к БД.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param string $id Идентификатор заявки или предмета операции, выбранный маршрутом API.
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function participation_profile_id(string $id): void
{
    if (!preg_match('/^[A-Za-z0-9_-]{1,36}$/D', $id)) problem(404, 'NOT_FOUND', 'Профиль не найден.');
}
