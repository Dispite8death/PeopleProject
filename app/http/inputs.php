<?php
declare(strict_types=1);

/**
 * Читает изменяющий запрос после CSRF; только импорт справочника получает лимит 2 MiB.
 * @param string $method Метод запроса.
 * @param string $path Проверенный путь, не произвольный параметр пользователя.
 * @return array<string,mixed> Декодированный объект либо пустой массив для GET.
 * @throws ApiProblem При CSRF, превышении лимита или повреждённом JSON.
 */
function api_input(string $method, string $path): array
{
    if (!in_array($method, ['POST', 'PATCH'], true)) return [];
    check_csrf();
    if (!str_starts_with($path, '/api/v1/admin/integrations/directory/')) return request_body();
    $raw = file_get_contents('php://input', false, null, 0, 2097153);
    if ($raw === false || strlen($raw) > 2097152) problem(413, 'PAYLOAD_TOO_LARGE', 'Выгрузка больше 2 MiB. Используйте CLI либо уменьшите пакет.');
    try {
        if (!str_starts_with(ltrim($raw), '{')) problem(400, 'BAD_REQUEST', 'Нужен JSON-объект.');
        $input = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException) { problem(400, 'BAD_REQUEST', 'Не удалось разобрать JSON.'); }
    if (!is_array($input)) problem(400, 'BAD_REQUEST', 'Нужен JSON-объект.');
    return $input;
}

/**
 * Выполняет команды без command-cache: секреты доступа и read-only preview.
 * @param WorkspaceService $s Сервис действующего пользователя.
 * @param string $method HTTP метод.
 * @param string $path Путь API.
 * @param array<string,mixed> $input Параметры запроса.
 * @return void Обработанный маршрут завершает JSON-ответ.
 */
function api_direct_route(WorkspaceService $s, string $method, string $path, array $input): void
{
    if ($method !== 'POST') return;
    if (preg_match('~^/api/v1/admin/users/([A-Za-z0-9_-]{1,36})/access$~D', $path, $m)) json_response(account_access_issue($s->db, $m[1], $input), 201);
    if ($path === '/api/v1/profile/max/code') json_response(max_issue_code($s->db, $input), 201);
    if ($path === '/api/v1/requests/availability') {
        api_require_request_editor($s->viewer);
        json_response($s->availability($input));
    }
    if ($path === '/api/v1/admin/schedules/import/preview') {
        require_role($s->viewer, 'admin');
        json_response(analytics_read($s->db, fn() => schedule_import_preview($s->db, $s->viewer, $input)));
    }
    if ($path === '/api/v1/admin/integrations/directory/preview') {
        require_role($s->viewer, 'admin');
        reject_unknown_fields($input, ['document']);
        if (!is_array($input['document'] ?? null)) problem(422, 'VALIDATION_ERROR', 'Нужен document.');
        json_response(analytics_read($s->db, fn() => directory_public_plan(directory_preview($s->db, $input['document']))));
    }
    if ($path === '/api/v1/admin/integrations/directory/fetch-preview') {
        require_role($s->viewer, 'admin');
        reject_unknown_fields($input, []);
        $document = directory_fetch();
        json_response(analytics_read($s->db, fn() => directory_public_plan(directory_preview($s->db, $document))));
    }
}
