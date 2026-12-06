<?php
declare(strict_types=1);

/**
 * Разводит read-only маршруты; права на персональные отчёты проверяются сервисами.
 * @param WorkspaceService $service Актуальный viewer и БД приложения.
 * @param string $method HTTP метод.
 * @param string $path Путь без query string.
 * @return void При успехе завершает JSON-ответ, иначе возвращает управление kernel.
 */
function api_read_route(WorkspaceService $service, string $method, string $path): void
{
    if ($method !== 'GET') return;
    $db = $service->db;
    $viewer = $service->viewer;
    if ($path === '/api/v1/workspace') json_response(getWorkspace($service));
    if ($path === '/api/v1/profile/notifications') json_response(notification_status($db, $viewer['id']));
    if ($path === '/api/v1/profile/max') json_response(max_status($db, $viewer['id']));
    if ($path === '/api/v1/feedback') json_response(feedback_list($db, $viewer));
    if ($path === '/api/v1/admin/analytics') json_response(admin_analytics($service, $_GET));
    if ($path === '/api/v1/admin/analytics/profiles') json_response(participation_profiles($db, $viewer, $_GET));
    if (preg_match('~^/api/v1/admin/analytics/profiles/(students|groups)/([A-Za-z0-9_-]{1,36})$~D', $path, $m)) {
        json_response($m[1] === 'students' ? participation_student_profile($db, $viewer, $m[2], $_GET) : participation_group_profile($db, $viewer, $m[2], $_GET));
    }
    if (preg_match('~^/api/v1/admin/analytics/requests/([A-Za-z0-9_-]{1,36})$~D', $path, $m)) json_response(admin_request_report($service, $m[1]));
    if (preg_match('~^/api/v1/requests/([A-Za-z0-9_-]{1,36})$~D', $path, $m)) json_response($service->detail($m[1]));
    api_admin_read_route($service, $path);
}

/**
 * Возвращает административные расписания, почту и сведения синхронизации.
 * @param WorkspaceService $service Пользователь и соединение приложения.
 * @param string $path Путь GET-запроса.
 * @return void Неизвестный путь не обрабатывается; секреты интеграций в JSON не попадают.
 * @throws ApiProblem 403 при запросе административного маршрута другой ролью.
 */
function api_admin_read_route(WorkspaceService $service, string $path): void
{
    if (!str_starts_with($path, '/api/v1/admin/')) return;
    $db = $service->db;
    $viewer = $service->viewer;
    require_role($viewer, 'admin');
    if ($path === '/api/v1/admin/integrations/directory') json_response(directory_status($db, $viewer));
    if ($path === '/api/v1/admin/notifications/email-queue') json_response(email_admin_queue($db, $viewer, $_GET));
    if (preg_match('~^/api/v1/admin/notifications/email-queue/([A-Za-z0-9_-]{1,36})$~D', $path, $m)) json_response(email_admin_item($db, $viewer, $m[1]));
    if ($path === '/api/v1/admin/notifications/quota') json_response(email_quota_status($db));
    if ($path === '/api/v1/admin/schedules') json_response(schedule_admin_overview($db));
    if ($path === '/api/v1/admin/schedules/settings') json_response(schedule_settings($db));
    if ($path === '/api/v1/admin/schedules/export') json_response(schedule_export($db, $viewer));
    if (preg_match('~^/api/v1/admin/schedules/groups/([A-Za-z0-9_-]{1,36})$~D', $path, $m)) json_response(schedule_get($db, $m[1]));
}
