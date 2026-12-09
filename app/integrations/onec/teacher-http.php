<?php
declare(strict_types=1);
require_once __DIR__ . '/teacher-auth.php';
require_once __DIR__ . '/teacher-groups.php';
require_once __DIR__ . '/teacher-commands.php';
require_once __DIR__ . '/teacher-responses.php';

/**
 * Выбирает только фиксированную версию/команду, не имя PHP-файла из URL.
 * @param string $path Path без query. @return ?string Относительная команда нового API либо null.
 * Нативный и самостоятельный входы используют один контракт; старый /integrations/onec/requests не затрагивается.
 */
function onec_teacher_path(string $path): ?string
{
    foreach (['/events/service/onec/v1', '/api/v1/integrations/onec/teacher/v1'] as $prefix) {
        if ($path === $prefix) return '/';
        if (str_starts_with($path, $prefix . '/')) return substr($path, strlen($prefix));
    }
    return null;
}

/**
 * Выполняет одну явно версионированную операцию после сервисной аутентификации.
 * @param PDO $db БД. @param array $settings Проверенный источник. @param string $operation Фиксированный path.
 * @param array $input JSON-объект. @param string $key Ключ нужен только изменяющим операциям.
 * @return array{status:int,data:array} Только узкие DTO, не workspace пользователей.
 * @throws ApiProblem При неизвестной команде, схеме, полномочиях или доменном ограничении.
 */
function onec_teacher_dispatch(PDO $db, array $settings, string $operation, array $input, string $key): array
{
    $settings = onec_teacher_actor_settings($settings, $input);
    return match ($operation) {
        '/groups/query' => ['status' => 200, 'data' => onec_teacher_groups($db, $settings, $input)],
        '/availability/query' => ['status' => 200, 'data' => onec_teacher_availability($db, $settings, $input)],
        '/requests/query' => ['status' => 200, 'data' => onec_teacher_query($db, $settings, $input)],
        '/requests/detail' => ['status' => 200, 'data' => onec_teacher_detail($db, $settings, $input)],
        '/requests/responses/query' => ['status' => 200, 'data' => onec_teacher_responses($db, $settings, $input)],
        '/requests' => onec_teacher_create($db, $settings, $input, $key),
        '/requests/update' => onec_teacher_mutate($db, $settings, $input, $key, 'update'),
        '/requests/lifecycle' => onec_teacher_mutate($db, $settings, $input, $key, 'lifecycle'),
        default => throw new ApiProblem(404, 'NOT_FOUND', 'Команда 1С не найдена.'),
    };
}

/**
 * HTTP-вход без browser-session/CSRF, с lazy PDO только после Bearer/TLS и разбора JSON.
 * @param array $settings Приватный source/token/provider. @param callable():PDO $database Серверная фабрика, не поле запроса.
 * @return void Печатает {ok:true,data} или {ok:false,error}; существующий API-envelope не меняется.
 * Origin/cookie запрещены, CORS не разрешается. Секреты/исходный JSON и исключения не выводятся.
 */
function onec_teacher_http(array $settings, callable $database): void
{
    header_remove('Access-Control-Allow-Origin');
    header_remove('Access-Control-Allow-Credentials');
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    try {
        $settings = onec_teacher_authenticate($settings, $_SERVER);
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            problem(405, 'METHOD_NOT_ALLOWED', 'Для сервисного обмена требуется POST.');
        }
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        $operation = is_string($path) ? onec_teacher_path($path) : null;
        if ($operation === null) problem(404, 'NOT_FOUND', 'Команда 1С не найдена.');
        $input = request_body();
        $result = onec_teacher_dispatch($database(), $settings, $operation, $input, $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '');
        http_response_code($result['status']);
        echo json_encode(['ok' => true, 'data' => $result['data']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } catch (ApiProblem $error) {
        http_response_code($error->status);
        echo json_encode(['ok' => false, 'error' => ['code' => $error->errorCode, 'message' => $error->getMessage(), 'fields' => (object)$error->fields]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        error_log('1C teacher API: ' . get_class($error));
        http_response_code(503);
        echo '{"ok":false,"error":{"code":"SERVICE_UNAVAILABLE","message":"Сервис временно недоступен.","fields":{}}}';
    }
}
