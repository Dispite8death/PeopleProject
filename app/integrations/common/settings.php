<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/backend/support.php';

/**
 * Читает только одну именованную интеграцию из доверенного серверного конфига.
 * @param string $name directory, onec либо cas.
 * @return array<string,mixed> Настройки; секреты нельзя возвращать браузеру или в журнал.
 */
function integration_settings(string $name): array
{
    $value = app_config()['integrations'][$name] ?? [];
    return is_array($value) ? $value : [];
}

/**
 * Проверяет устойчивый ключ источника/объекта до SQL и формирования журналов.
 * @param mixed $value Внешний идентификатор, не ФИО и не пароль.
 * @param string $field Имя поля для ошибки формы.
 * @param int $max Максимальное число UTF-8 символов, по умолчанию 120.
 * @return string Исходный идентификатор без преобразования регистра.
 * @throws ApiProblem 422 при пустом значении, управляющих символах или превышении длины.
 */
function integration_id(mixed $value, string $field, int $max = 120): string
{
    if (!is_string($value) || $value === '' || trim($value) !== $value
        || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $max
        || preg_match('/[\x00-\x20\x7f]/u', $value)) {
        problem(422, 'VALIDATION_ERROR', 'Некорректный внешний идентификатор.', [$field => 'Нужен непустой ID без пробелов и управляющих символов.']);
    }
    return $value;
}

/**
 * Формирует стабильный хеш JSON: порядок полей объекта не меняет смысл команды.
 * @param mixed $value Декодированный JSON; порядок элементов списков сохраняется.
 * @return string SHA-256 канонического представления, без сохранения исходного документа.
 * @throws JsonException При не представимых в JSON значениях.
 */
function integration_hash(mixed $value): string
{
    return hash('sha256', json_encode(integration_canonical($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
}

/**
 * Рекурсивно упорядочивает ключи объектов для идемпотентности обмена.
 * @param mixed $value Скаляры, объекты-массивы или списки JSON.
 * @return mixed Эквивалентное значение с отсортированными ключами объектов.
 */
function integration_canonical(mixed $value): mixed
{
    if (!is_array($value)) return $value;
    if (!array_is_list($value)) ksort($value, SORT_STRING);
    foreach ($value as $key => $item) $value[$key] = integration_canonical($item);
    return $value;
}

/**
 * Разрешает только HTTPS без userinfo/query-secret; HTTP возможен лишь на loopback-тестах.
 * @param string $url Согласованный адрес, заданный администратором вне веб-интерфейса.
 * @param bool $allowLoopback Разрешён ли локальный незашифрованный fake-server.
 * @return bool Пригоден ли URL. Редиректы HTTP-клиент также не выполняет.
 */
function integration_url_valid(string $url, bool $allowLoopback = false): bool
{
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) return false;
    if (($parts['scheme'] ?? '') === 'https') return true;
    return $allowLoopback && ($parts['scheme'] ?? '') === 'http'
        && in_array($parts['host'], ['127.0.0.1', '[::1]'], true);
}
