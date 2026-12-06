<?php
declare(strict_types=1);

/** Обработчики «user-constraints». Изменения вызываются внутри WorkspaceService::command(); исходная основа написана пользователем. */

/**
 * Проверяет итоговое сочетание ролей, наличие группы и уникальность email при создании и редактировании.
 *
 * Читает: study_groups, users.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param ?string $id Идентификатор пользователя.
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции. Читаемые ключи: email.
 * @param array $roles Проверенный непустой список уникальных кодов ролей.
 * @param ?string $group Nullable идентификатор группы для членства либо название исходной группы в замечании.
 * @return array<string,string> Ошибки итоговых ролей, группы и email; пустой массив при допустимости.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function user_edit_constraints(PDO $db, ?string $id, array $input, array $roles, ?string $group): array
{
    $errors = [];
    if (in_array('student', $roles, true)) {
        if ($group === null) $errors['groupId'] = 'Студенту нужна учебная группа.';
        if (in_array('teacher', $roles, true) || in_array('curator', $roles, true)) $errors['roles'] = 'Студент не может быть преподавателем или куратором.';
    }
    if (in_array('leader', $roles, true) && !in_array('student', $roles, true)) $errors['roles'] = 'Старостой может быть только студент.';
    if ($group !== null && !row($db, 'SELECT id FROM study_groups WHERE id = ?', [$group])) $errors['groupId'] = 'Указанная группа не существует.';
    if (isset($input['email'])) {
        $existing = row($db, 'SELECT id FROM users WHERE email = ?', [$input['email']]);
        if ($existing && $existing['id'] !== $id) $errors['email'] = 'Этот email уже используется.';
    }
    return $errors;
}

/**
 * Не даёт снять обязательного ответственного, последнего администратора или роль студента с активным участием.
 *
 * Читает: invitations, requests, study_groups, user_roles, users.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $id Идентификатор пользователя.
 * @param array $state Исходное состояние профиля: user, roles и nullable membership.
 * @param array $roles Проверенный непустой список уникальных кодов ролей.
 * @param ?string $group Nullable идентификатор группы для членства либо название исходной группы в замечании.
 * @return array<string,string> Ошибки снятия ролей/перевода; пустой массив при допустимости.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function user_edit_removal_constraints(PDO $db, string $id, array $state, array $roles, ?string $group): array
{
    $errors = [];
    $removed = array_diff($state['roles'], $roles);
    if (in_array('curator', $removed, true) && row($db, 'SELECT id FROM study_groups WHERE curator_id = ?', [$id])) $errors['roles'] = 'Сначала снимите или замените куратора во всех назначенных группах.';
    if (row($db, 'SELECT id FROM study_groups WHERE leader_id = ?', [$id]) &&
        (!in_array('leader', $roles, true) || !in_array('student', $roles, true) || $group !== ($state['membership']['group_id'] ?? null))) $errors['roles'] = 'Перед изменением ролей или группы назначьте замену старосте.';
    if (in_array('student', $removed, true) && row($db, "SELECT i.id FROM invitations i JOIN requests r ON r.id = i.request_id WHERE i.user_id = ? AND i.response IN ('accepted', 'reserved') AND r.lifecycle = 'active' LIMIT 1", [$id])) $errors['roles'] = 'Нельзя снять роль студента, пока есть подтверждённые участия или резерв в активных заявках. Сначала студент должен отменить участие или резерв либо заявка должна быть завершена или отменена.';
    if ((bool)$state['user']['active'] && in_array('admin', $removed, true) && !row($db, "SELECT u.id FROM users u JOIN user_roles r ON r.user_id = u.id AND r.role = 'admin' WHERE u.active = 1 AND u.id <> ? LIMIT 1", [$id])) $errors['roles'] = 'Нельзя снять права последнего активного администратора.';
    return $errors;
}
