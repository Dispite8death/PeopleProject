<?php
declare(strict_types=1);

/** Обработчики «request-fields». Изменения вызываются внутри WorkspaceService::command(); исходная основа написана пользователем. */

/**
 * Возвращает единственный разрешённый словарь полей API для UPDATE заявки.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @return array<string,string> title→title, description→description, location→location, limit→participant_limit.
 */
function request_update_columns(): array
{
    return ['title' => 'title', 'description' => 'description', 'location' => 'location', 'limit' => 'participant_limit'];
}

/**
 * Отдельно объясняет запрещённые и неизвестные поля PATCH заявки до выполнения валидаторов значений.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции.
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function request_update_keys(array $input): void
{
    $forbiddenNames = [
        'authorId' => 'Идентификатор пользователя', 'lifecycle' => 'Статус заявки',
        'time' => 'Время проведения', 'type' => 'Тип заявки',
        'start_at' => 'Начало мероприятия по заявке', 'end_at' => 'Окончание мероприятия по заявке',
        'audience' => 'Аудитория', 'need_refill' => 'Заполнение',
        'created_at' => 'Дата создания заявки', 'updated_at' => 'Дата последнего обновления заявки',
    ];
    $forbidden = array_intersect_key($input, $forbiddenNames);
    if ($forbidden) {
        $names = array_map(fn($key) => $forbiddenNames[$key] . ' (' . $key . ')', array_keys($forbidden));
        problem(422, 'VALIDATION_ERROR', 'Предпринята попытка изменения полей, запрещенных для редактирования: ' . implode(', ', $names));
    }
    $unknown = array_diff_key($input, request_update_columns());
    if ($unknown) problem(422, 'VALIDATION_ERROR', 'Предпринята попытка использования непредусмотренных полей: ' . implode(', ', array_keys($unknown)));
}

/**
 * Собирает валидаторы разрешённых полей PATCH и проверяет, что лимит не ниже уже подтверждённого состава.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param WorkspaceService $service Сервис с текущим доверенным viewer и общим PDO; для изменений нужна внешняя транзакция.
 * @param string $id Идентификатор заявки или предмета операции, выбранный маршрутом API.
 * @param array $input Разрешённые поля PATCH title/description/location/limit до проверки значений.
 * @return array{title?:string,description?:string,location?:string,limit?:?int} Только переданные и проверенные поля PATCH; отсутствующие поля не заменяются значениями по умолчанию.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function request_update_fields(WorkspaceService $service, string $id, array $input): array
{
    $checks = [];
    if (array_key_exists('limit', $input)) {
        $checks['limit'] = static function () use ($input, $service, $id) {
            $limit = limit_field($input);
            if ($limit !== null && $limit < $service->participantCount($id)) problem(422, 'VALIDATION_ERROR', 'Новый лимит меньше числа уже принятых участников.', ['limit' => 'Лимит не может быть меньше числа подтверждённых участий.']);
            return $limit;
        };
    }
    if (array_key_exists('title', $input)) $checks['title'] = fn() => text_field($input, 'title', 160);
    if (array_key_exists('description', $input)) $checks['description'] = fn() => text_field($input, 'description', 5000);
    if (array_key_exists('location', $input)) $checks['location'] = fn() => text_field($input, 'location', 255, false);
    return validated_fields($checks);
}

/**
 * Сравнивает проверенные значения с записью БД и отдельно выделяет изменение места проведения.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $request Запись requests из БД: id, author_id, lifecycle, starts_at, ends_at, participant_limit и содержимое заявки.
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции.
 * @param array $columns Разрешённое соответствие полей API именам SQL-столбцов заявки.
 * @return array{changed:bool,plansChanged:bool} Наличие правок и отдельный признак изменения места.
 */
function request_update_changes(array $request, array $input, array $columns): array
{
    $changed = false;
    $plansChanged = false;
    foreach ($input as $field => $value) {
        $previous = $request[$columns[$field]];
        if ($field === 'limit' && $previous !== null) $previous = (int)$previous;
        if ($value !== $previous) {
            $changed = true;
            if ($field === 'location') $plansChanged = true;
        }
    }
    return ['changed' => $changed, 'plansChanged' => $plansChanged];
}
