<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/common/settings.php';

/**
 * Проверяет сервис 1С по TLS и Bearer без использования браузерной сессии.
 * @return array<string,mixed> Настройки утверждённого источника 1С.
 * @throws ApiProblem 503 при выключенном адаптере, 403 при неверном секрете/транспорте.
 * Секрет аутентифицирует сервер 1С; личность преподавателя обязан проверить сервер 1С.
 */
function onec_authenticate(): array
{
    $settings = integration_settings('onec');
    $secret = $settings['token'] ?? '';
    if (($settings['enabled'] ?? false) !== true || !is_string($secret) || strlen($secret) < 32) {
        problem(503, 'INTEGRATION_NOT_CONFIGURED', 'Приём заявок 1С ещё не настроен.');
    }
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $loopback = ($settings['allowLoopbackHttp'] ?? false) === true
        && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ((!$secure && !$loopback) || !is_string($header) || !hash_equals('Bearer ' . $secret, $header)) {
        problem(403, 'INTEGRATION_FORBIDDEN', 'Недопустимый источник команды.');
    }
    return $settings;
}

/**
 * Проверяет поле оболочки команды, не подменяя проверки самой заявки.
 * @param array<string,mixed> $input schemaVersion/externalId/instructorExternalId/request.
 * @return array<string,mixed> Исходная команда с проверенной оболочкой.
 * @throws ApiProblem 422 при другой версии, неизвестных полях или неправильном request.
 */
function onec_validate(array $input): array
{
    reject_unknown_fields($input, ['schemaVersion', 'externalId', 'instructorExternalId', 'request']);
    if (($input['schemaVersion'] ?? null) !== 1) problem(422, 'VALIDATION_ERROR', 'Поддерживается schemaVersion=1.');
    integration_id($input['externalId'] ?? null, 'externalId');
    integration_id($input['instructorExternalId'] ?? null, 'instructorExternalId');
    if (!is_array($input['request'] ?? null) || array_is_list($input['request'])) {
        problem(422, 'VALIDATION_ERROR', 'request должен быть объектом.');
    }
    reject_unknown_fields($input['request'], ['title', 'description', 'type', 'location', 'startsAt', 'endsAt', 'audience', 'limit', 'groupExternalIds']);
    return $input;
}
