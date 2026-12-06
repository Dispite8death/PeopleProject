<?php
declare(strict_types=1);

/** Отчёты заявок и административная аналитика. Внутренний модуль «filters»; загружается фасадом ../analytics.php. */

/**
 * Проверяет необязательную календарную дату фильтра аналитики, не принимая несуществующие даты.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции.
 * @param string $key Имя проверяемого поля входного объекта.
 * @return ?string Строка результата либо null, если применимого значения нет.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function analytics_date(array $input, string $key): ?string
{
    $value = $input[$key] ?? null;
    if ($value === null || $value === '') return null;
    if (is_string($value) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value)) {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Asia/Magadan'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($date && (!$errors || (!$errors['warning_count'] && !$errors['error_count'])) && $date->format('Y-m-d') === $value) return $value;
    }
    problem(422, 'VALIDATION_ERROR', 'Проверьте даты отчёта.', [$key => 'Нужна существующая дата в формате ГГГГ-ММ-ДД.']);
}

/**
 * Читает ограниченный положительный целочисленный параметр страницы или размера выдачи.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции.
 * @param string $key Имя проверяемого поля входного объекта.
 * @param int $default Значение при отсутствии необязательного параметра.
 * @param int $max Включительная верхняя граница длины либо значения, указанная вызывающим кодом.
 * @return int Целочисленный счётчик результата.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function analytics_positive_int(array $input, string $key, int $default, int $max): int
{
    $value = $input[$key] ?? $default;
    if ((!is_int($value) && (!is_string($value) || !preg_match('/^[1-9][0-9]{0,9}$/D', $value))) || (int)$value < 1 || (int)$value > $max) {
        problem(422, 'VALIDATION_ERROR', 'Проверьте параметры страницы.', [$key => "Целое число от 1 до $max."]);
    }
    return (int)$value;
}

/**
 * Нормализует фильтры общей аналитики: статус, тип, период и серверную пагинацию.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции. Читаемые ключи: lifecycle, type.
 * @return array{lifecycle:string,type:string,from:?string,to:?string,page:int,perPage:int} Проверенные фильтры; all снимает ограничение статуса/вида, даты включительны.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function analytics_filters(array $input): array
{
    reject_unknown_fields($input, ['lifecycle', 'type', 'from', 'to', 'page', 'perPage']);
    $filters = validated_fields([
        'lifecycle' => static function () use ($input): string {
            $value = $input['lifecycle'] ?? 'all';
            if (!in_array($value, ['all', 'active', 'cancelled', 'completed'], true)) problem(422, 'VALIDATION_ERROR', 'Неизвестное состояние.', ['lifecycle' => 'Все, активные, отменённые или завершённые.']);
            return $value;
        },
        'type' => static function () use ($input): string {
            $value = $input['type'] ?? 'all';
            if (!in_array($value, ['all', 'help', 'event'], true)) problem(422, 'VALIDATION_ERROR', 'Неизвестный тип.', ['type' => 'Все, мероприятие или помощь.']);
            return $value;
        },
        'from' => static fn(): ?string => analytics_date($input, 'from'),
        'to' => static fn(): ?string => analytics_date($input, 'to'),
        'page' => static fn(): int => analytics_positive_int($input, 'page', 1, 2147483647),
        'perPage' => static fn(): int => analytics_positive_int($input, 'perPage', 25, 100),
    ]);
    if ($filters['from'] !== null && $filters['to'] !== null && $filters['from'] > $filters['to']) {
        problem(422, 'VALIDATION_ERROR', 'Начало периода позже окончания.', ['to' => 'Укажите дату не раньше начала периода.']);
    }
    return $filters;
}

/**
 * Строит SQL-условие аналитики и отдельный список связанных параметров без подстановки пользовательского SQL.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $filters Нормализованные фильтры периода, вида, поиска и серверной пагинации.
 * @return array{0:string,1:array} SQL-условие с префиксом WHERE либо пустая строка и отдельные значения плейсхолдеров.
 */
function analytics_where(array $filters): array
{
    $parts = []; $params = [];
    foreach (['lifecycle', 'type'] as $key) {
        if ($filters[$key] !== 'all') { $parts[] = 'r.' . $key . ' = ?'; $params[] = $filters[$key]; }
    }
    foreach (['from' => ['00:00:00', '>='], 'to' => ['23:59:59', '<=']] as $key => [$clock, $operator]) {
        if ($filters[$key] !== null) {
            $date = new DateTimeImmutable($filters[$key] . ' ' . $clock, new DateTimeZone('Asia/Magadan'));
            $parts[] = 'r.starts_at ' . $operator . ' ?';
            $params[] = $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
    }
    return [$parts ? ' WHERE ' . implode(' AND ', $parts) : '', $params];
}
