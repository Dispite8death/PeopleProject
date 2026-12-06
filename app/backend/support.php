<?php
declare(strict_types=1);

final class ApiProblem extends RuntimeException
{
    /**
     * Создаёт прикладное исключение с HTTP-статусом, машинным кодом и независимыми ошибками полей.
     *
     * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
     *
     * @param int $status HTTP-статус ответа или прикладного исключения.
     * @param string $errorCode Стабильный машинный код ApiProblem, возвращаемый клиенту без подробностей исключения.
     * @param string $message Человеческое описание результата без секрета, пароля или сырого сетевого ответа.
     * @param array $fields Ошибки field => текст либо список сообщений для единого ответа валидации.
     * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = []
    ) {
        parent::__construct($message);
    }
}

/**
 * Бросает ApiProblem с HTTP-статусом, машинным кодом и ошибками полей; ответ формирует общая точка входа API.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param int $status HTTP-статус ответа или прикладного исключения.
 * @param string $code Стабильный машинный код прикладной ошибки.
 * @param string $message Человеческое описание результата без секрета, пароля или сырого сетевого ответа.
 * @param array $fields Ошибки field => текст либо список сообщений для единого ответа валидации.
 * @return never Не возвращается: выдаёт ошибку либо завершает HTTP-ответ.
 */
function problem(int $status, string $code, string $message, array $fields = []): never
{
    throw new ApiProblem($status, $code, $message, $fields);
}

/**
 * Генерирует случайный идентификатор записи из криптографически стойких байтов.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @return string Проверенная строка результата, описанного в назначении функции.
 */
function new_id(): string
{
    return bin2hex(random_bytes(16));
}

/**
 * Выполняет параметризованный SELECT и возвращает список ассоциативных строк.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $sql Фиксированный SQL с плейсхолдерами; значения передаются отдельно через params.
 * @param array $params Значения параметров подготовленного SQL в порядке плейсхолдеров.
 * @return list<array<string,mixed>> Строки SELECT; пустой список при отсутствии результата.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function rows(PDO $db, string $sql, array $params = []): array
{
    $query = $db->prepare($sql);
    $query->execute($params);
    return $query->fetchAll();
}

/**
 * Возвращает первую ассоциативную строку параметризованного SELECT либо null, если данных нет.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $sql Фиксированный SQL с плейсхолдерами; значения передаются отдельно через params.
 * @param array $params Значения параметров подготовленного SQL в порядке плейсхолдеров.
 * @return array<string,mixed>|null Первая строка SELECT либо null.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function row(PDO $db, string $sql, array $params = []): ?array
{
    return rows($db, $sql, $params)[0] ?? null;
}

/**
 * Выполняет параметризованное изменение БД; границами транзакции управляет вызывающий код.
 *
 * Выполняет переданный подготовленный SQL; чтение/изменение таблиц и транзакцию определяет вызывающий код.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $sql Фиксированный SQL с плейсхолдерами; значения передаются отдельно через params.
 * @param array $params Значения параметров подготовленного SQL в порядке плейсхолдеров.
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function execute_sql(PDO $db, string $sql, array $params = []): void
{
    $query = $db->prepare($sql);
    $query->execute($params);
}

/**
 * Устанавливает HTTP-статус, сериализует данные в JSON и завершает выполнение запроса.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param mixed $data Данные JSON-ответа; не должны содержать секреты, кроме явно разрешённой однократной выдачи.
 * @param int $status HTTP-статус ответа или прикладного исключения.
 * @return never Не возвращается: выдаёт ошибку либо завершает HTTP-ответ.
 */
function json_response(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['data' => $data], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

/**
 * Читает ограниченное JSON-тело HTTP-запроса и требует объект, а не список или скаляр.
 *
 * Читает только php://input текущего HTTP-запроса; внешнего сетевого обращения не выполняет.
 *
 * @return array<string,mixed> JSON-объект HTTP-тела; пустой объект допустим, список и некорректный JSON отклоняются.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function request_body(): array
{
    if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
        problem(415, 'INVALID_CONTENT_TYPE', 'Ожидается application/json.');
    }
    $raw = file_get_contents('php://input', false, null, 0, 1048577);
    if ($raw === false || strlen($raw) > 1048576) {
        problem(413, 'BODY_TOO_LARGE', 'Слишком большой запрос.');
    }
    try {
        $decoded = json_decode($raw, false, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        problem(400, 'INVALID_JSON', 'Некорректный JSON.');
    }
    if (!$decoded instanceof stdClass) {
        problem(400, 'INVALID_JSON', 'Тело запроса должно быть объектом.');
    }
    return json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
}

/**
 * Проверяет строковое поле формы, обязательность и длину Unicode, возвращая нормализованный текст.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции.
 * @param string $key Имя проверяемого поля входного объекта.
 * @param int $max Включительная верхняя граница длины либо значения, указанная вызывающим кодом.
 * @param bool $required true требует непустое значение; false разрешает пустое необязательное поле.
 * @return string Проверенная строка результата, описанного в назначении функции.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function text_field(array $input, string $key, int $max, bool $required = true): string
{
    $value = $input[$key] ?? '';
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen(trim($value)) > $max || ($required && trim($value) === '')) {
        problem(422, 'VALIDATION_ERROR', 'Проверьте поля формы.', [$key => "Ожидается строка длиной до $max символов."]);
    }
    return trim($value);
}

/**
 * Проверяет положительный целочисленный лимит участников; null означает отсутствие ограничения.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции. Читаемые ключи: limit.
 * @return ?int Положительное целое 1..2147483647 либо null без ограничения; ключ limit обязателен, 0/строки запрещены.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function limit_field(array $input): ?int
{
    if (!array_key_exists('limit', $input) || ($input['limit'] !== null && (!is_int($input['limit']) || $input['limit'] < 1 || $input['limit'] > 2147483647))) {
        problem(422, 'VALIDATION_ERROR', 'Некорректный лимит.', ['limit' => 'Положительное целое или null.']);
    }
    return $input['limit'];
}

/**
 * Проверяет дату с часовым поясом и преобразует её в UTC-значение для MariaDB.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $input Объект с обязательным input[key]: строка YYYY-MM-DDTHH:MM:SSZ либо YYYY-MM-DDTHH:MM:SS+HH:MM/-HH:MM; миллисекунды и дата без часового пояса не принимаются.
 * @param string $key Имя проверяемого поля входного объекта.
 * @return string Момент в UTC для MariaDB DATETIME: Y-m-d H:i:s, без суффикса Z; не локальное время интерфейса.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function utc_date(array $input, string $key): string
{
    $value = $input[$key] ?? null;
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
        problem(422, 'VALIDATION_ERROR', 'Укажите дату с часовым поясом.', [$key => 'Например, 2026-12-01T10:00:00+11:00.']);
    }
    try {
        $date = new DateTimeImmutable($value);
        $errors = DateTimeImmutable::getLastErrors();
        if ($errors && ($errors['warning_count'] || $errors['error_count'])) {
            throw new RuntimeException();
        }
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    } catch (Exception) {
        problem(422, 'VALIDATION_ERROR', 'Некорректная дата.', [$key => 'Проверьте дату.']);
    }
}

/**
 * Выполняет независимые валидаторы полей, собирает их ошибки и возвращает проверенные значения либо одну ApiProblem.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $checks Ассоциативный массив field => callable(): mixed; валидаторы могут бросать ApiProblem.
 * @return array<string,mixed> Соответствие имени проверки её результату; при любой ошибке вместо частичных данных бросается единый ApiProblem.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function validated_fields(array $checks): array
{
    $values = [];
    $errors = [];
    foreach ($checks as $field => $check) {
        try {
            $values[$field] = $check();
        } catch (ApiProblem $error) {
            if ($error->errorCode !== 'VALIDATION_ERROR') throw $error;
            $errors = array_merge($errors, $error->fields ?: [$field => $error->getMessage()]);
        }
    }
    if ($errors) problem(422, 'VALIDATION_ERROR', 'Проверьте поля формы.', $errors);
    return $values;
}

/**
 * Отклоняет ключи, не включённые в явный список разрешённых полей, до построения SQL.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции.
 * @param array $allowed Явный список допустимых ключей/значений; неизвестные элементы отклоняются.
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function reject_unknown_fields(array $input, array $allowed): void
{
    $unknown = array_diff(array_keys($input), $allowed);
    if ($unknown) {
        problem(422, 'VALIDATION_ERROR', 'Непредусмотренные поля: ' . implode(', ', $unknown));
    }
}
