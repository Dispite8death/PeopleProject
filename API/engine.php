<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/backend/service.php';
require_once __DIR__ . '/V1/workspace.php';
require_once __DIR__ . '/V1/student-tasks.php';
require_once dirname(__DIR__) . '/app/backend/max-link.php';
require_once dirname(__DIR__) . '/app/backend/feedback.php';
require_once dirname(__DIR__) . '/app/backend/account-access.php';
require_once dirname(__DIR__) . '/app/backend/notification-preferences.php';
require_once dirname(__DIR__) . '/app/backend/email-quota.php';
require_once dirname(__DIR__) . '/app/backend/email-admin.php';
require_once dirname(__DIR__) . '/app/backend/participation-profiles.php';

// Сохранены твои проверки пути. Исходник до правок: docs/learning/original/engine.php.txt.
function CheckURI(array $splice): bool { return ($splice[1] ?? null) === 'api'; }
function CheckV(array $splice, int $currentV): bool { return ($splice[2] ?? null) === ('v' . $currentV); }
function CheckType(array $splice, array $types): bool { return in_array($splice[3] ?? null, $types, true); }

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
try {
    $method = $_SERVER['REQUEST_METHOD'];
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (!is_string($path)) problem(400, 'BAD_REQUEST', 'Некорректный путь.');
    $parts = explode('/', $path);
    if (!CheckURI($parts) || !CheckV($parts, 1) || !CheckType($parts, ['auth', 'workspace', 'requests', 'group-approvals', 'invitations', 'admin', 'profile', 'max', 'feedback'])) {
        problem(404, 'NOT_FOUND', 'Маршрут не найден.');
    }
    if ($path === '/api/v1/max/webhook' && $method === 'POST') {
        $settings = max_settings();
        $secret = $settings['webhookSecret'];
        if (!max_configured() || !is_string($secret) || strlen($secret) < 32
            || !hash_equals($secret, $_SERVER['HTTP_X_MAX_BOT_API_SECRET'] ?? '')) {
            problem(403, 'FORBIDDEN', 'Недопустимый источник события.');
        }
        $update = request_body();
        $db = database();
        max_process_update($db, $update, new MaxApiClient($settings));
        json_response(['received' => true]);
    }
    start_app_session();
    if ($path === '/api/v1/auth/session' && $method === 'GET') {
        json_response(['csrfToken' => $_SESSION['csrf'], 'authenticated' => isset($_SESSION['user_id'])]);
    }
    $input = [];
    if (in_array($method, ['POST', 'PATCH'], true)) {
        check_csrf();
        $input = request_body();
    }
    $db = database();
    if ($path === '/api/v1/auth/login' && $method === 'POST') json_response(login_user($db, $input));
    // Bearer token принимается только в POST body; не в URL и не в command cache.
    if ($path === '/api/v1/auth/access' && $method === 'POST') json_response(account_access_redeem($db, $input));
    $viewer = current_user($db);
    if ($path === '/api/v1/auth/logout' && $method === 'POST') {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        json_response(['csrfToken' => $_SESSION['csrf']]);
    }
    // Не держим файловую блокировку сессии во время SQL. Две вкладки и
    // параллельные запросы проверяются уже транзакцией, а не случайной блокировкой PHP.
    session_write_close();
    $service = new WorkspaceService($db, $viewer);
    if (preg_match('~^/api/v1/admin/users/([A-Za-z0-9_-]{1,36})/access$~D', $path, $m) && $method === 'POST') {
        json_response(account_access_issue($db, $m[1], $input), 201);
    }
    if ($path === '/api/v1/profile/notifications' && $method === 'GET') json_response(notification_status($db, $viewer['id']));
    if ($path === '/api/v1/profile/max' && $method === 'GET') json_response(max_status($db, $viewer['id']));
    // Одноразовый код не пишем открытым текстом в idempotency_results.
    if ($path === '/api/v1/profile/max/code' && $method === 'POST') json_response(max_issue_code($db, $input), 201);
    if ($path === '/api/v1/requests/availability' && $method === 'POST') json_response($service->availability($input));
    if (str_starts_with($path, '/api/v1/admin/schedules') || $path === '/api/v1/admin/notifications/quota') require_role($viewer, 'admin');
    if ($path === '/api/v1/admin/notifications/email-queue' && $method === 'GET') json_response(email_admin_queue($db, $viewer, $_GET));
    if (preg_match('~^/api/v1/admin/notifications/email-queue/([A-Za-z0-9_-]{1,36})$~D', $path, $m) && $method === 'GET') json_response(email_admin_item($db, $viewer, $m[1]));
    if ($path === '/api/v1/admin/notifications/quota' && $method === 'GET') json_response(email_quota_status($db));
    if ($path === '/api/v1/admin/schedules' && $method === 'GET') json_response(schedule_admin_overview($db));
    if ($path === '/api/v1/admin/schedules/settings' && $method === 'GET') json_response(schedule_settings($db));
    if ($path === '/api/v1/admin/schedules/export' && $method === 'GET') json_response(schedule_export($db, $viewer));
    if (preg_match('~^/api/v1/admin/schedules/groups/([A-Za-z0-9_-]{1,36})$~D', $path, $m) && $method === 'GET') json_response(schedule_get($db, $m[1]));
    // Preview neither changes schedules nor stores an idempotency result.
    if ($path === '/api/v1/admin/schedules/import/preview' && $method === 'POST') json_response(analytics_read($db, fn() => schedule_import_preview($db, $viewer, $input)));
    if ($path === '/api/v1/workspace' && $method === 'GET') json_response(getWorkspace($service));
    if ($path === '/api/v1/feedback' && $method === 'GET') json_response(feedback_list($db, $viewer));
    if ($path === '/api/v1/admin/analytics/profiles' && $method === 'GET') json_response(participation_profiles($db, $viewer, $_GET));
    if (preg_match('~^/api/v1/admin/analytics/profiles/(students|groups)/([A-Za-z0-9_-]{1,36})$~D', $path, $m) && $method === 'GET') {
        json_response($m[1] === 'students' ? participation_student_profile($db, $viewer, $m[2], $_GET) : participation_group_profile($db, $viewer, $m[2], $_GET));
    }
    if ($path === '/api/v1/admin/analytics' && $method === 'GET') json_response(admin_analytics($service, $_GET));
    if (preg_match('~^/api/v1/admin/analytics/requests/([A-Za-z0-9_-]{1,36})$~D', $path, $m) && $method === 'GET') json_response(admin_request_report($service, $m[1]));
    if (preg_match('~^/api/v1/requests/([A-Za-z0-9_-]{1,36})$~D', $path, $m) && $method === 'GET') json_response($service->detail($m[1]));

    $operation = null;
    $status = 200;
    if (preg_match('~^/api/v1/admin/notifications/email-queue/([A-Za-z0-9_-]{1,36})$~D', $path, $m) && $method === 'PATCH') {
        $operation = fn() => email_admin_update($db, $service->viewer, $m[1], $input);
    } elseif ($path === '/api/v1/admin/schedules/settings' && $method === 'PATCH') {
        $operation = function () use ($db, $service, $input) { $result = schedule_save_settings($db, $service->viewer, $input); $service->refreshScheduleReservations(); return $result; };
    } elseif (preg_match('~^/api/v1/admin/schedules/groups/([A-Za-z0-9_-]{1,36})$~D', $path, $m) && $method === 'PATCH') {
        $operation = function () use ($db, $service, $m, $input) { $result = schedule_save_group($db, $service->viewer, $m[1], $input); $service->refreshScheduleReservations($m[1]); return $result; };
    } elseif ($path === '/api/v1/admin/schedules/import/apply' && $method === 'POST') {
        $operation = function () use ($db, $service, $input) { $result = schedule_import_apply($db, $service->viewer, $input); $service->refreshScheduleReservations(); return $result; };
    } elseif ($path === '/api/v1/feedback' && $method === 'POST') {
        $operation = fn() => feedback_submit($db, $service->viewer, $input);
        $status = 201;
    } elseif ($path === '/api/v1/profile/notifications' && $method === 'POST') {
        reject_unknown_fields($input, ['channel']);
        if (!is_string($input['channel'] ?? null)) problem(422, 'VALIDATION_ERROR', 'Выберите способ получения уведомлений.', ['channel' => 'Ожидается email, max или none.']);
        $operation = fn() => notification_set_channel($db, $service->viewer['id'], $input['channel']);
    } elseif ($path === '/api/v1/profile/max/preferences' && $method === 'POST') {
        $operation = fn() => max_update_preferences($db, $service->viewer['id'], $input);
    } elseif ($path === '/api/v1/profile/max/unlink' && $method === 'POST') {
        $operation = fn() => max_unlink($db, $service->viewer['id']);
    } elseif ($path === '/api/v1/requests' && $method === 'POST') {
        $operation = fn() => $service->create($input);
        $status = 201;
    } elseif (preg_match('~^/api/v1/requests/([A-Za-z0-9_-]{1,36})$~D', $path, $m) && $method === 'PATCH') {
        $operation = fn() => updateRequest($service, $m[1], $input);
    } elseif (preg_match('~^/api/v1/requests/([A-Za-z0-9_-]{1,36})/(cancel|complete)$~D', $path, $m) && $method === 'POST') {
        $operation = fn() => changeRequestLifecycle($service, $m[1], $m[2]);
    } elseif (preg_match('~^/api/v1/group-approvals/([A-Za-z0-9_-]{1,36})/decision$~D', $path, $m) && $method === 'POST') {
        $operation = fn() => $service->decide($m[1], $input);
    } elseif (preg_match('~^/api/v1/invitations/([A-Za-z0-9_-]{1,36})/response$~D', $path, $m) && $method === 'POST') {
        $operation = fn() => $service->respond($m[1], $input);
    } elseif (preg_match('~^/api/v1/admin/(users|groups)(?:/([A-Za-z0-9_-]{1,36}))?$~D', $path, $m)
        && (($method === 'POST' && !isset($m[2])) || ($method === 'PATCH' && isset($m[2])))) {
        require_role($viewer, 'admin');
        $id = $m[2] ?? null;
        $operation = $m[1] === 'users' ? fn() => saveUser($service, $id, $input) : fn() => saveGroup($service, $id, $input);
        $status = $id === null ? 201 : 200;
    }
    if ($operation === null) problem(404, 'NOT_FOUND', 'Маршрут или метод не найден.');
    $signature = hash('sha256', $method . ' ' . $path . ' ' . json_encode($input, JSON_THROW_ON_ERROR));
    $result = $service->command($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '', $signature, $status, $operation);
    json_response($result['data'], $result['status']);
} catch (ApiProblem $error) {
    http_response_code($error->status);
    echo json_encode(['error' => ['code' => $error->errorCode, 'message' => $error->getMessage(), 'fields' => (object)$error->fields]], JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    error_log('API failure: ' . $error->getMessage());
    http_response_code(503);
    echo json_encode(['error' => ['code' => 'SERVICE_UNAVAILABLE', 'message' => 'Сервис временно недоступен.', 'fields' => new stdClass()]], JSON_UNESCAPED_UNICODE);
}
