<?php
declare(strict_types=1);
require_once __DIR__ . '/dependencies.php';

/**
 * Выполняет всю цепочку HTTP: источник, сессия, CSRF, права, маршрут и транзакция.
 * @return void Отправляет JSON либо redirect и завершает запрос через json_response().
 * Ошибки домена раскрывают только поля проверки; неожиданные ошибки дают общий 503.
 */
function api_run(): void
{
    api_output_headers();
    try {
        [$method, $path] = api_request_path();
        api_service_route($method, $path);
        start_app_session();
        api_session_route($method, $path);
        $input = api_input($method, $path);
        $db = database();
        api_auth_route($db, $method, $path, $input);
        $viewer = current_user($db);
        if ($path === '/api/v1/auth/logout' && $method === 'POST') api_logout();
        session_write_close();
        $service = new WorkspaceService($db, $viewer);
        api_direct_route($service, $method, $path, $input);
        api_read_route($service, $method, $path);
        $command = api_command_route($service, $method, $path, $input);
        if ($command === null) problem(404, 'NOT_FOUND', 'Маршрут или метод не найден.');
        [$operation, $status] = $command;
        $signature = hash('sha256', $method . ' ' . $path . ' ' . json_encode($input, JSON_THROW_ON_ERROR));
        $result = $service->command($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '', $signature, $status, $operation);
        json_response($result['data'], $result['status']);
    } catch (ApiProblem $error) {
        api_problem_response($error);
    } catch (Throwable $error) {
        error_log('API failure: ' . get_class($error) . ' at ' . basename($error->getFile()) . ':' . $error->getLine());
        api_problem_response(new ApiProblem(503, 'SERVICE_UNAVAILABLE', 'Сервис временно недоступен.'));
    }
}

/**
 * Настраивает единый безопасный формат API до выбора маршрута.
 * @return void Задаёт JSON/no-store/nosniff и запрещает PHP-диагностику в ответе.
 */
function api_output_headers(): void
{
    ini_set('display_errors', '0');
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
}

/**
 * Преобразует доменное исключение в один HTTP-ответ с независимыми ошибками полей.
 * @param ApiProblem $error Безопасная ошибка; исходные секреты в ней недопустимы.
 * @return void Отправляет status и объект error{code,message,fields}.
 */
function api_problem_response(ApiProblem $error): void
{
    http_response_code($error->status);
    echo json_encode(['error' => ['code' => $error->errorCode, 'message' => $error->getMessage(), 'fields' => (object)$error->fields]], JSON_UNESCAPED_UNICODE);
}

/**
 * Завершает локальную сессию приложения без выхода из всех университетских сервисов.
 * @return never Меняет session ID, выдаёт новый CSRF и завершает JSON-ответ.
 * CAS Single Logout не реализован; это не обращение к каталогу пользователей.
 */
function api_logout(): never
{
    $_SESSION = [];
    session_regenerate_id(true);
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    json_response(['csrfToken' => $_SESSION['csrf']]);
}
