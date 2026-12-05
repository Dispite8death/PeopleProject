<?php
declare(strict_types=1);

/** Обработчики заявок и администрирования. Транзакцией управляет service->command().
 * Основа обработчиков написана пользователем; общие проверки вынесены в помощники.
 */
function updateRequest(WorkspaceService $service, string $id, array $input): array
{
    if (!$id || !$input) {
        problem(422, 'VALIDATION_ERROR', 'Отсутствуют необходимые данные для обновления');
    }
    $dictForibden = [
        'authorId' => 'Идентификатор пользователя',
        'lifecycle' => 'Статус заявки',
        'time' => 'Время проведения',
        'type' => 'Тип заявки',
        'start_at' => 'Начало мероприятия по заявке',
        'end_at' => 'Окончание мероприятия по заявке',
        'audience' => 'Аудитория',
        'need_refill' => 'Заполнение',
        'created_at' => 'Дата создания заявки',
        'updated_at' => 'Дата последнего обновления заявки'
    ];
    $columns = [
        'title'       => 'title',
        'description' => 'description',
        'location'    => 'location',
        'limit'       => 'participant_limit',
    ];
    $checkid = $service->requestRow($id);
    if ($service->viewer['id'] !== $checkid['author_id']) {
        problem(403, 'FORBIDDEN', 'Попытка получения доступа к чужой заявке с возможностью редактирования');
    }
    else if ($checkid['lifecycle'] !== 'active') {
        problem(409, 'STATE_CHANGED', 'Попытка редактирования уже закрытой заявки');
    }
    $forbidden = array_intersect_key($input, $dictForibden);
    if ($forbidden) {
        $names = [];
        foreach (array_keys($forbidden) as $key) {
            $names[] = $dictForibden[$key] . ' (' . $key . ')';
        }
        problem(422, 'VALIDATION_ERROR', 'Предпринята попытка изменения полей, запрещенных для редактирования: ' . implode(', ', $names));
    }
    $unknown = array_diff_key($input, $columns);
    if ($unknown) {
        problem(422, 'VALIDATION_ERROR', 'Предпринята попытка использования непредусмотренных полей: ' . implode(', ', array_keys($unknown)));
    }
    // Независимые ошибки формы собираются вместе, после проверок доступа и состояния.
    $checks = [];
    if (array_key_exists('limit', $input)) {
        $checks['limit'] = static function () use ($input, $service, $id) {
            $limit = limit_field($input);
            if ($limit !== null && $limit < $service->participantCount($id)) {
                problem(422, 'VALIDATION_ERROR', 'Новый лимит меньше числа уже принятых участников.', ['limit' => 'Лимит не может быть меньше числа подтверждённых участий.']);
            }
            return $limit;
        };
    }
    if (array_key_exists('title', $input)) $checks['title'] = fn() => text_field($input, 'title', 160);
    if (array_key_exists('description', $input)) $checks['description'] = fn() => text_field($input, 'description', 5000);
    if (array_key_exists('location', $input)) $checks['location'] = fn() => text_field($input, 'location', 255, false);
    $input = validated_fields($checks);
    $changed = false;
    $plansChanged = false;
    foreach ($input as $field => $value) {
        $previous = $checkid[$columns[$field]];
        if ($field === 'limit' && $previous !== null) $previous = (int)$previous;
        if ($value !== $previous) {
            $changed = true;
            if ($field === 'location') $plansChanged = true;
        }
    }
    // Повтор тех же значений не создаёт новое событие и не меняет updated_at.
    if (!$changed) return $service->requestView($checkid);
    $participantCount = $service->participantCount($id);
    $wasFull = $checkid['participant_limit'] !== null && $participantCount >= (int)$checkid['participant_limit'];
    $set = 'UPDATE requests SET ' . implode(',', array_map(fn($k) => $columns[$k] . ' = ?' , array_keys($input))) . ', ' . 'updated_at = UTC_TIMESTAMP()' . ' WHERE id = ?';
    $params = array_values($input);
    $params[] = $id;
    $service->db->prepare($set)->execute($params);
    if (array_key_exists('limit', $input)) $service->promoteReserved($id);
    $updated = $service->requestRow($id);
    $eventKey = ($plansChanged ? 'plans-updated:' : 'updated:') . $id . ':' . new_id();
    foreach (request_notification_recipients($service, $id) as $recipientId) {
        notify_user($service->db, $recipientId, $id, $plansChanged ? 'Изменилось место мероприятия' : 'Обновлена информация о заявке', $plansChanged ? $updated['title'] . ': новое место — ' . ($updated['location'] !== '' ? $updated['location'] : 'уточняется') . '.' : $updated['title'], $eventKey);
    }
    $isFull = $updated['participant_limit'] !== null && $service->participantCount($id) >= (int)$updated['participant_limit'];
    if (!$wasFull && $isFull) {
        notify_request_full($service->db, $updated);
    }
    return $service->requestView($updated);
}

/** Только адресаты события, без чужих ответов или списков участников в сообщении. */
function request_notification_recipients(WorkspaceService $service, string $id): array
{
    $recipients = rows($service->db, 'SELECT user_id AS recipient_id FROM invitations WHERE request_id = ? UNION SELECT COALESCE(g.curator_id, g.leader_id) AS recipient_id FROM group_approvals a JOIN study_groups g ON g.id = a.group_id WHERE a.request_id = ?', [$id, $id]);
    return array_values(array_filter(array_column($recipients, 'recipient_id'), static fn($value) => $value !== null));
}

function changeRequestLifecycle(WorkspaceService $service, string $id, string $action): array
{
    if (!$id || !$action) {
        problem(422, 'VALIDATION_ERROR', 'Отсутствуют необходимые данные для обновления статуса заявки');
    }
    $request = $service->requestRow($id);
    if ($service->viewer['id'] !== $request['author_id']) {
        problem(403, 'FORBIDDEN', 'Попытка получения доступа к чужой заявке с возможностью редактирования');
    }
    if ($action !== 'cancel' && $action !== 'complete') {
        problem(422, 'VALIDATION_ERROR', 'Ошибка в данных - попытка использования с иными значениями');
    }

    if ($request['lifecycle'] !== 'active') {
        problem(409, 'STATE_CHANGED', 'Попытка отмены заявки вне статуса активной');
    }
    $set = 'UPDATE requests SET lifecycle = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?';
    if ($action === 'cancel') {
        $params = ['cancelled', $request['id']];
    }
    else if ($action === 'complete') {
        $params = ['completed', $request['id']];
    }
    $service->db->prepare($set)->execute($params);
    // Устаревшие приглашения/статусы не должны приходить после закрытия заявки.
    execute_sql($service->db, "UPDATE max_outbox o JOIN notifications n ON n.id = o.notification_id SET o.state = 'cancelled' WHERE n.request_id = ? AND o.state = 'pending'", [$id]);
    execute_sql($service->db, "UPDATE email_outbox o JOIN notifications n ON n.id = o.notification_id SET o.state = 'cancelled', o.last_error = 'REQUEST_CLOSED' WHERE n.request_id = ? AND o.state = 'pending'", [$id]);
    $title = $action === 'cancel' ? 'Заявка отменена' : 'Мероприятие завершено';
    foreach (request_notification_recipients($service, $id) as $recipientId) {
        notify_user($service->db, $recipientId, $id, $title, $request['title'], 'lifecycle:' . $id . ':' . $action);
    }
    // Ответы студентов сохраняются для истории, доступность действий вычисляется по lifecycle.
    return $service->requestView($service->requestRow($id));
}

/** Проверка списка ролей одинакова при создании и редактировании. */
function user_roles_field(array $input): array
{
    $roles = $input['roles'] ?? null;
    $allowed = ['teacher', 'student', 'curator', 'leader', 'admin'];
    if (!is_array($roles) || !array_is_list($roles) || !$roles) {
        problem(422, 'VALIDATION_ERROR', 'Укажите хотя бы одну роль.', ['roles' => 'Ожидается непустой список ролей.']);
    }
    foreach ($roles as $role) {
        if (!is_string($role) || !in_array($role, $allowed, true)) {
            problem(422, 'VALIDATION_ERROR', 'Неизвестная роль.', ['roles' => 'Допустимы teacher, student, curator, leader, admin.']);
        }
    }
    if (count($roles) !== count(array_unique($roles))) {
        problem(422, 'VALIDATION_ERROR', 'Роли повторяются.', ['roles' => 'Каждую роль указывают один раз.']);
    }
    return $roles;
}

function nullable_user_id_field(array $input, string $field): ?string
{
    $value = $input[$field];
    if ($value !== null && (!is_string($value) || !preg_match('/^[A-Za-z0-9_-]{1,36}$/D', $value))) {
        problem(422, 'VALIDATION_ERROR', 'Некорректный идентификатор.', [$field => 'Ожидается идентификатор или null.']);
    }
    return $value;
}

function saveUser(WorkspaceService $service, ?string $id, array $input): array
{
    require_role($service->viewer, 'admin');
    reject_unknown_fields($input, ['name', 'email', 'roles', 'groupId']);
    if (!$input) problem(422, 'VALIDATION_ERROR', 'Нет полей для сохранения.');

    $user = null;
    $currentRoles = [];
    $membership = null;
    if ($id !== null) {
        $user = row($service->db, 'SELECT * FROM users WHERE id = ?', [$id]);
        if (!$user) problem(404, 'NOT_FOUND', 'Пользователь не найден.');
        $currentRoles = array_column(rows($service->db, 'SELECT role FROM user_roles WHERE user_id = ?', [$id]), 'role');
        $membership = row($service->db, 'SELECT group_id FROM group_memberships WHERE user_id = ?', [$id]);
    }

    $checks = [];
    foreach (['name', 'email', 'roles', 'groupId'] as $field) {
        if ($id === null || array_key_exists($field, $input)) {
            $checks[$field] = static function () use ($field, $input) {
                if (!array_key_exists($field, $input)) problem(422, 'VALIDATION_ERROR', 'Обязательное поле отсутствует.', [$field => 'Заполните поле.']);
                if ($field === 'roles') return user_roles_field($input);
                if ($field === 'groupId') return nullable_user_id_field($input, $field);
                if ($field === 'name') return text_field($input, $field, 120);
                $email = mb_strtolower(text_field($input, $field, 254));
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) problem(422, 'VALIDATION_ERROR', 'Неверный email.', ['email' => 'Введите корректный email.']);
                return $email;
            };
        }
    }
    $input = validated_fields($checks);
    $finalRoles = $input['roles'] ?? $currentRoles;
    $finalGroup = array_key_exists('groupId', $input) ? $input['groupId'] : ($membership['group_id'] ?? null);
    $errors = [];
    if (in_array('student', $finalRoles, true)) {
        if ($finalGroup === null) $errors['groupId'] = 'Студенту нужна учебная группа.';
        if (in_array('teacher', $finalRoles, true) || in_array('curator', $finalRoles, true)) $errors['roles'] = 'Студент не может быть преподавателем или куратором.';
    }
    if (in_array('leader', $finalRoles, true) && !in_array('student', $finalRoles, true)) $errors['roles'] = 'Старостой может быть только студент.';
    if ($finalGroup !== null && !row($service->db, 'SELECT id FROM study_groups WHERE id = ?', [$finalGroup])) $errors['groupId'] = 'Указанная группа не существует.';
    if (isset($input['email'])) {
        $existing = row($service->db, 'SELECT id FROM users WHERE email = ?', [$input['email']]);
        if ($existing && $existing['id'] !== $id) $errors['email'] = 'Этот email уже используется.';
    }
    if ($id !== null) {
        $delete = array_diff($currentRoles, $finalRoles);
        if (in_array('curator', $delete, true) && row($service->db, 'SELECT id FROM study_groups WHERE curator_id = ?', [$id])) {
            $errors['roles'] = 'Сначала снимите или замените куратора во всех назначенных группах.';
        }
        if (row($service->db, 'SELECT id FROM study_groups WHERE leader_id = ?', [$id]) &&
            (!in_array('leader', $finalRoles, true) || !in_array('student', $finalRoles, true) || $finalGroup !== ($membership['group_id'] ?? null))) {
            $errors['roles'] = 'Перед изменением ролей или группы назначьте замену старосте.';
        }
        // Участник сохраняет возможность сам отменить уже подтверждённое участие.
        if (in_array('student', $delete, true) && row($service->db, "SELECT i.id FROM invitations i JOIN requests r ON r.id = i.request_id WHERE i.user_id = ? AND i.response IN ('accepted', 'reserved') AND r.lifecycle = 'active' LIMIT 1", [$id])) {
            $errors['roles'] = 'Нельзя снять роль студента, пока есть подтверждённые участия или резерв в активных заявках. Сначала студент должен отменить участие или резерв либо заявка должна быть завершена или отменена.';
        }
        if ((bool)$user['active'] && in_array('admin', $delete, true) && !row($service->db, "SELECT u.id FROM users u JOIN user_roles r ON r.user_id = u.id AND r.role = 'admin' WHERE u.active = 1 AND u.id <> ? LIMIT 1", [$id])) {
            $errors['roles'] = 'Нельзя снять права последнего активного администратора.';
        }
    }
    if ($errors) problem(422, 'VALIDATION_ERROR', 'Проверьте поля пользователя.', $errors);

    // Все записи выполняются в уже начатой service->command() транзакции.
    try {
        if ($id === null) {
            $id = new_id();
            $passwordHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
            execute_sql($service->db, 'INSERT INTO users (id, name, email, password_hash, active) VALUES (?, ?, ?, ?, 0)', [$id, $input['name'], $input['email'], $passwordHash]);
            foreach ($finalRoles as $role) execute_sql($service->db, 'INSERT INTO user_roles (user_id, role) VALUES (?, ?)', [$id, $role]);
            if ($finalGroup !== null) execute_sql($service->db, 'INSERT INTO group_memberships (user_id, group_id) VALUES (?, ?)', [$id, $finalGroup]);
        } else {
            if (array_key_exists('roles', $input)) {
                foreach ($delete as $role) execute_sql($service->db, 'DELETE FROM user_roles WHERE user_id = ? AND role = ?', [$id, $role]);
                foreach (array_diff($finalRoles, $currentRoles) as $role) execute_sql($service->db, 'INSERT INTO user_roles (user_id, role) VALUES (?, ?)', [$id, $role]);
            }
            if (isset($input['name'])) execute_sql($service->db, 'UPDATE users SET name = ? WHERE id = ?', [$input['name'], $id]);
            if (isset($input['email'])) {
                execute_sql($service->db, 'UPDATE users SET email = ? WHERE id = ?', [$input['email'], $id]);
                if ($input['email'] !== $user['email']) execute_sql($service->db, 'DELETE FROM account_access_tokens WHERE user_id = ?', [$id]);
            }
            if (array_key_exists('groupId', $input)) {
                if ($finalGroup === null) execute_sql($service->db, 'DELETE FROM group_memberships WHERE user_id = ?', [$id]);
                elseif ($membership) execute_sql($service->db, 'UPDATE group_memberships SET group_id = ? WHERE user_id = ?', [$finalGroup, $id]);
                else execute_sql($service->db, 'INSERT INTO group_memberships (user_id, group_id) VALUES (?, ?)', [$id, $finalGroup]);
            }
        }
    } catch (PDOException $error) {
        if (($error->errorInfo[1] ?? null) === 1062 && isset($input['email']) && row($service->db, 'SELECT id FROM users WHERE email = ? AND id <> ?', [$input['email'], $id])) {
            problem(422, 'VALIDATION_ERROR', 'Этот email уже используется.', ['email' => 'Укажите другой email.']);
        }
        throw $error;
    }
    return user_view($service->db, row($service->db, 'SELECT * FROM users WHERE id = ?', [$id]));
}

function saveGroup(WorkspaceService $service, ?string $id, array $input): array
{
    require_role($service->viewer, 'admin');
    reject_unknown_fields($input, ['name', 'faculty', 'curatorId', 'leaderId']);
    if (!$input) problem(422, 'VALIDATION_ERROR', 'Нет полей для сохранения.');
    $group = null;
    if ($id !== null) {
        $group = row($service->db, 'SELECT * FROM study_groups WHERE id = ?', [$id]);
        if (!$group) problem(404, 'NOT_FOUND', 'Группа не найдена.');
    }
    $checks = [];
    if ($id === null || array_key_exists('name', $input)) $checks['name'] = fn() => text_field($input, 'name', 60);
    if (array_key_exists('faculty', $input)) $checks['faculty'] = fn() => text_field($input, 'faculty', 160, false);
    foreach (['curatorId', 'leaderId'] as $field) {
        if (array_key_exists($field, $input)) $checks[$field] = fn() => nullable_user_id_field($input, $field);
    }
    $input = validated_fields($checks);
    $name = $input['name'] ?? $group['name'];
    $faculty = $input['faculty'] ?? ($group['faculty'] ?? '');
    $curatorId = array_key_exists('curatorId', $input) ? $input['curatorId'] : ($group['curator_id'] ?? null);
    $leaderId = array_key_exists('leaderId', $input) ? $input['leaderId'] : ($group['leader_id'] ?? null);
    $errors = [];
    $existing = row($service->db, 'SELECT id FROM study_groups WHERE name = ?', [$name]);
    if ($existing && $existing['id'] !== $id) $errors['name'] = 'Название группы уже используется.';
    if ($curatorId !== null && !row($service->db, "SELECT u.id FROM users u JOIN user_roles r ON r.user_id = u.id AND r.role = 'curator' WHERE u.id = ? AND u.active = 1", [$curatorId])) {
        $errors['curatorId'] = 'Куратор должен быть активным пользователем с ролью curator.';
    }
    if ($leaderId !== null && ($id === null || !row($service->db, "SELECT u.id FROM users u JOIN user_roles s ON s.user_id = u.id AND s.role = 'student' JOIN user_roles l ON l.user_id = u.id AND l.role = 'leader' JOIN group_memberships m ON m.user_id = u.id WHERE u.id = ? AND u.active = 1 AND m.group_id = ?", [$leaderId, $id]))) {
        $errors['leaderId'] = 'Староста должен быть активным студентом этой группы с ролью leader.';
    }
    if (($group['status'] ?? 'draft') === 'active' && $leaderId === null) $errors['leaderId'] = 'Действующей группе нужен староста. Сначала назначьте замену.';
    if ($errors) problem(422, 'VALIDATION_ERROR', 'Проверьте поля группы.', $errors);
    // Черновик можно создать до появления студентов. Валидный староста активирует его.
    $status = $leaderId === null ? 'draft' : 'active';
    if ($id === null) $id = new_id();
    try {
        if ($group === null) {
            execute_sql($service->db, 'INSERT INTO study_groups (id, name, faculty, curator_id, leader_id, status) VALUES (?, ?, ?, ?, ?, ?)', [$id, $name, $faculty, $curatorId, $leaderId, $status]);
        } else {
            execute_sql($service->db, 'UPDATE study_groups SET name = ?, faculty = ?, curator_id = ?, leader_id = ?, status = ? WHERE id = ?', [$name, $faculty, $curatorId, $leaderId, $status, $id]);
        }
    } catch (PDOException $error) {
        if (($error->errorInfo[1] ?? null) === 1062 && row($service->db, 'SELECT id FROM study_groups WHERE name = ? AND id <> ?', [$name, $id])) {
            problem(422, 'VALIDATION_ERROR', 'Название группы уже используется.', ['name' => 'Укажите другое название.']);
        }
        throw $error;
    }
    return ['id' => $id, 'name' => $name, 'faculty' => $faculty, 'curatorId' => $curatorId, 'leaderId' => $leaderId, 'status' => $status];
}
