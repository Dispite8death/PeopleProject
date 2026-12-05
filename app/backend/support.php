<?php
declare(strict_types=1);

final class ApiProblem extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = []
    ) {
        parent::__construct($message);
    }
}

function problem(int $status, string $code, string $message, array $fields = []): never
{
    throw new ApiProblem($status, $code, $message, $fields);
}

function new_id(): string
{
    return bin2hex(random_bytes(16));
}

function rows(PDO $db, string $sql, array $params = []): array
{
    $query = $db->prepare($sql);
    $query->execute($params);
    return $query->fetchAll();
}

function row(PDO $db, string $sql, array $params = []): ?array
{
    return rows($db, $sql, $params)[0] ?? null;
}

function execute_sql(PDO $db, string $sql, array $params = []): void
{
    $query = $db->prepare($sql);
    $query->execute($params);
}

function json_response(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['data' => $data], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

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

function text_field(array $input, string $key, int $max, bool $required = true): string
{
    $value = $input[$key] ?? '';
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen(trim($value)) > $max || ($required && trim($value) === '')) {
        problem(422, 'VALIDATION_ERROR', 'Проверьте поля формы.', [$key => "Ожидается строка длиной до $max символов."]);
    }
    return trim($value);
}

function limit_field(array $input): ?int
{
    if (!array_key_exists('limit', $input) || ($input['limit'] !== null && (!is_int($input['limit']) || $input['limit'] < 1 || $input['limit'] > 2147483647))) {
        problem(422, 'VALIDATION_ERROR', 'Некорректный лимит.', ['limit' => 'Положительное целое или null.']);
    }
    return $input['limit'];
}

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

/** Проверяет все независимые поля формы и возвращает подготовленные значения. */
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

function reject_unknown_fields(array $input, array $allowed): void
{
    $unknown = array_diff(array_keys($input), $allowed);
    if ($unknown) {
        problem(422, 'VALIDATION_ERROR', 'Непредусмотренные поля: ' . implode(', ', $unknown));
    }
}
