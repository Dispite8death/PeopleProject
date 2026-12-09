<?php
declare(strict_types=1);
require_once __DIR__ . '/teacher-contract.php';

/**
 * Аутентифицирует отдельный server-to-server teacherAPI без cookie, Origin и session/CSRF ЛК.
 * @param array $settings Приватные enabled/token/source/authorProvider/allowLoopbackHttp.
 * @param array $server HTTPS/REMOTE_ADDR/HTTP_AUTHORIZATION; forwarded-заголовкам не доверяет.
 * @return array Проверенные серверные настройки; секрет нельзя передавать в DTO/лог.
 * @throws ApiProblem 503 при disabled/пустом конфиге, 403 при неверном Bearer/TLS/браузерном контексте.
 */
function onec_teacher_authenticate(array $settings, array $server): array
{
    $token = $settings['token'] ?? null;
    if (($settings['enabled'] ?? null) !== true || !is_string($token) || strlen($token) < 32) {
        problem(503, 'INTEGRATION_NOT_CONFIGURED', 'Сервис 1С ещё не настроен.');
    }
    $secure = !empty($server['HTTPS']) && $server['HTTPS'] !== 'off';
    $loopback = ($settings['allowLoopbackHttp'] ?? false) === true
        && in_array($server['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    $authorization = $server['HTTP_AUTHORIZATION'] ?? null;
    if ((!$secure && !$loopback) || !is_string($authorization) || !hash_equals('Bearer ' . $token, $authorization)
        || (isset($server['HTTP_ORIGIN']) && $server['HTTP_ORIGIN'] !== '')
        || (isset($server['HTTP_COOKIE']) && $server['HTTP_COOKIE'] !== '')) {
        problem(403, 'INTEGRATION_FORBIDDEN', 'Недопустимый сервисный источник.');
    }
    integration_id($settings['source'] ?? null, 'source', 64);
    integration_id($settings['groupProvider'] ?? null, 'groupProvider', 64);
    if (!in_array($settings['provisionPolicy'] ?? '', ['admitted-platform-users', 'explicit-bindings'], true)) {
        problem(503, 'INTEGRATION_NOT_CONFIGURED', 'Политика допуска преподавателей 1С не настроена.');
    }
    return $settings;
}
