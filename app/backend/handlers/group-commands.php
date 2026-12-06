<?php
declare(strict_types=1);

/** Обработчики «group-commands». Изменения вызываются внутри WorkspaceService::command(); исходная основа написана пользователем. */

/**
 * Создаёт либо редактирует группу после проверки старосты, куратора и сохранения инварианта действующей группы.
 *
 * Читает: group_memberships, study_groups, user_roles, users. Изменяет: study_groups.
 *
 * @param WorkspaceService $service Сервис с текущим доверенным viewer и общим PDO; для изменений нужна внешняя транзакция.
 * @param ?string $id Идентификатор группы.
 * @param array $input Создание {name:string(1..60),faculty?:string(0..160),curatorId?:string|null,leaderId?:string|null}; правка — непустое подмножество. Пропуск сохраняет прежнее, явный null снимает назначение; действующую группу нельзя оставить без старосты. Куратор должен иметь curator; староста — student+leader и принадлежать этой группе. Новая группа без старосты создаётся draft.
 * @return array Карточка группы id/name/faculty/curatorId/leaderId/status после проверки ответственных.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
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
