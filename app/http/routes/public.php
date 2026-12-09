<?php
declare(strict_types=1);

/**
 * Обрабатывает внешние сервисные входы без браузерных cookie/CSRF.
 * @param string $method Метод запроса.
 * @param string $path Проверенный путь API.
 * @return void Необработанный путь возвращается; обработанный завершает JSON-ответ.
 * @throws ApiProblem При недопустимом сервисном секрете, методе или документе.
 */
function api_service_route(string $method, string $path): void
{
    if (onec_teacher_path($path) !== null) {
        onec_teacher_http(integration_settings('onec'), static fn(): PDO => database());
        exit;
    }
    if (str_starts_with($path, '/api/v1/integrations/onec/')) {
        $settings = onec_authenticate();
        if ($path === '/api/v1/integrations/onec/requests' && $method === 'POST') {
            $result = onec_receive(database(), $settings, request_body(), $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '');
            json_response($result['data'], $result['status']);
        }
        problem(404, 'NOT_FOUND', 'Команда 1С не поддерживается. Пока реализован приём создания.');
    }
    if ($path === '/api/v1/max/webhook' && $method === 'POST') {
        $settings = max_settings();
        $secret = $settings['webhookSecret'];
        if (!max_configured() || !is_string($secret) || strlen($secret) < 32
            || !hash_equals($secret, $_SERVER['HTTP_X_MAX_BOT_API_SECRET'] ?? '')) {
            problem(403, 'FORBIDDEN', 'Недопустимый источник события.');
        }
        max_process_update(database(), request_body(), new MaxApiClient($settings));
        json_response(['received' => true]);
    }
}

/**
 * Обрабатывает начало/возврат CAS и выдачу анонимного CSRF до обычных операций.
 * @param string $method Метод запроса.
 * @param string $path Путь маршрута авторизации.
 * @return void Успех завершает JSON либо redirect; остальные пути продолжают обработку.
 * @throws ApiProblem При неподтверждённом вузовском входе.
 */
function api_session_route(string $method, string $path): void
{
    if ($method !== 'GET') return;
    if ($path === '/api/v1/auth/session') json_response(['csrfToken' => $_SESSION['csrf'], 'authenticated' => isset($_SESSION['user_id'])]);
    if ($path === '/api/v1/auth/institutional/start') {
        header('Location: ' . cas_begin_login(), true, 303);
        exit;
    }
    if ($path === '/api/v1/auth/institutional/callback') {
        cas_complete_login(database(), $_GET);
        header('Location: /', true, 303);
        exit;
    }
}

/**
 * Выполняет локальный вход/погашение ссылки после проверки CSRF.
 * @param PDO $db БД приложения.
 * @param string $method Метод запроса.
 * @param string $path Путь авторизации.
 * @param array<string,mixed> $input Проверенное JSON-тело, не логируется.
 * @return void Обработанный маршрут завершает ответ.
 */
function api_auth_route(PDO $db, string $method, string $path, array $input): void
{
    if ($method !== 'POST') return;
    if ($path === '/api/v1/auth/login') json_response(login_user($db, $input));
    if ($path === '/api/v1/auth/access') json_response(account_access_redeem($db, $input));
}
