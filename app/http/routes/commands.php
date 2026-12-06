<?php
declare(strict_types=1);

/**
 * Выбирает изменяющую операцию, но ещё не выполняет её: блокировка в service->command().
 * @param WorkspaceService $s Сервис пользователя с актуальными правами.
 * @param string $method POST/PATCH.
 * @param string $path Путь API.
 * @param array<string,mixed> $input JSON-тело команды.
 * @return ?array{0:callable,1:int} Callback и статус успеха либо null.
 */
function api_command_route(WorkspaceService $s, string $method, string $path, array $input): ?array
{
    if ($method === 'POST' && $path === '/api/v1/feedback') return [fn() => feedback_submit($s->db, $s->viewer, $input), 201];
    if ($method === 'POST' && $path === '/api/v1/profile/notifications') {
        reject_unknown_fields($input, ['channel']);
        if (!is_string($input['channel'] ?? null)) problem(422, 'VALIDATION_ERROR', 'Выберите способ получения уведомлений.', ['channel' => 'Ожидается email, max или none.']);
        return [fn() => notification_set_channel($s->db, $s->viewer['id'], $input['channel']), 200];
    }
    if ($method === 'POST' && $path === '/api/v1/profile/max/preferences') return [fn() => max_update_preferences($s->db, $s->viewer['id'], $input), 200];
    if ($method === 'POST' && $path === '/api/v1/profile/max/unlink') return [fn() => max_unlink($s->db, $s->viewer['id']), 200];
    if ($method === 'POST' && $path === '/api/v1/requests') {
        api_require_request_editor($s->viewer);
        return [fn() => $s->create($input), 201];
    }
    if ($method === 'PATCH' && preg_match('~^/api/v1/requests/([A-Za-z0-9_-]{1,36})$~D', $path, $m)) {
        api_require_request_editor($s->viewer);
        return [fn() => updateRequest($s, $m[1], $input), 200];
    }
    if ($method === 'POST' && preg_match('~^/api/v1/requests/([A-Za-z0-9_-]{1,36})/(cancel|complete)$~D', $path, $m)) {
        api_require_request_editor($s->viewer);
        return [fn() => changeRequestLifecycle($s, $m[1], $m[2]), 200];
    }
    if ($method === 'POST' && preg_match('~^/api/v1/group-approvals/([A-Za-z0-9_-]{1,36})/decision$~D', $path, $m)) return [fn() => $s->decide($m[1], $input), 200];
    if ($method === 'POST' && preg_match('~^/api/v1/invitations/([A-Za-z0-9_-]{1,36})/response$~D', $path, $m)) return [fn() => $s->respond($m[1], $input), 200];
    return api_admin_command($s, $method, $path, $input);
}

/**
 * Выбирает административные команды пользователей, групп, расписаний и почтовой очереди.
 * @param WorkspaceService $s Сервис пользователя; require_role повторяется в обработчиках.
 * @param string $method POST/PATCH.
 * @param string $path Путь API.
 * @param array<string,mixed> $input Параметры изменяемого объекта.
 * @return ?array{0:callable,1:int} Отложенная команда и HTTP статус.
 */
function api_admin_command(WorkspaceService $s, string $method, string $path, array $input): ?array
{
    if (!str_starts_with($path, '/api/v1/admin/')) return null;
    require_role($s->viewer, 'admin');
    if ($method === 'PATCH' && preg_match('~^/api/v1/admin/notifications/email-queue/([A-Za-z0-9_-]{1,36})$~D', $path, $m)) return [fn() => email_admin_update($s->db, $s->viewer, $m[1], $input), 200];
    if ($method === 'PATCH' && $path === '/api/v1/admin/schedules/settings') return [fn() => api_save_calendar_settings($s, $input), 200];
    if ($method === 'PATCH' && preg_match('~^/api/v1/admin/schedules/groups/([A-Za-z0-9_-]{1,36})$~D', $path, $m)) return [fn() => api_save_group_calendar($s, $m[1], $input), 200];
    if ($method === 'POST' && $path === '/api/v1/admin/schedules/import/apply') return [fn() => schedule_import_apply($s->db, $s->viewer, $input), 200];
    if ($method === 'POST' && $path === '/api/v1/admin/integrations/directory/bind') return [fn() => directory_bind($s, $input), 200];
    if ($method === 'POST' && $path === '/api/v1/admin/integrations/directory/apply') {
        reject_unknown_fields($input, ['document', 'expectedHash']);
        if (!is_array($input['document'] ?? null) || !is_string($input['expectedHash'] ?? null)) problem(422, 'VALIDATION_ERROR', 'Нужны document и expectedHash.');
        return [fn() => directory_apply($s, $input['document'], $input['expectedHash']), 200];
    }
    if (preg_match('~^/api/v1/admin/(users|groups)(?:/([A-Za-z0-9_-]{1,36}))?$~D', $path, $m)
        && (($method === 'POST' && !isset($m[2])) || ($method === 'PATCH' && isset($m[2])))) {
        $id = $m[2] ?? null;
        return [$m[1] === 'users' ? fn() => saveUser($s, $id, $input) : fn() => saveGroup($s, $id, $input), $id === null ? 201 : 200];
    }
    return null;
}

/**
 * Сохраняет звонки/недели и перепроверяет резерв в той же общей транзакции.
 * @param WorkspaceService $s Сервис действующего администратора.
 * @param array<string,mixed> $input Настройки по контракту schedule_save_settings().
 * @return array<string,mixed> Сохранённые настройки; пересчёт резерва - побочный эффект.
 */
function api_save_calendar_settings(WorkspaceService $s, array $input): array
{
    $result = schedule_save_settings($s->db, $s->viewer, $input);
    $s->refreshScheduleReservations();
    return $result;
}

/**
 * Сохраняет расписание группы и повторно проверяет подходящий резерв.
 * @param WorkspaceService $s Сервис действующего администратора.
 * @param string $id Внутренний идентификатор группы.
 * @param array<string,mixed> $input Календарь по контракту schedule_save_group().
 * @return array<string,mixed> Сохранённый документ. Подтверждённые участия не отменяются.
 */
function api_save_group_calendar(WorkspaceService $s, string $id, array $input): array
{
    $result = schedule_save_group($s->db, $s->viewer, $id, $input);
    $s->refreshScheduleReservations($id);
    return $result;
}
