<?php
declare(strict_types=1);

/** Обработчики «user-commands». Изменения вызываются внутри WorkspaceService::command(); исходная основа написана пользователем. */

/**
 * Создаёт либо редактирует профиль администраторами без автоматического письма, выдачи пароля или изменения чужих полей.
 *
 * Читает: users.
 *
 * @param WorkspaceService $service Сервис с текущим доверенным viewer и общим PDO; для изменений нужна внешняя транзакция.
 * @param ?string $id Идентификатор пользователя.
 * @param array $input Создание {name:string(1..120),email:string(до254),roles:list<student|teacher|curator|leader|admin>,groupId:string|null}; правка — непустое подмножество тех же полей. При создании все ключи обязательны; при правке пропуск сохраняет прежнее. groupId=null снимает членство с учётом защит старосты/участий. roles непустой, без дублей; email уникален. Клиент не задаёт id/active/password.
 * @return array Безопасная учётка user_view(); новый профиль active=false, пароль не возвращается.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function saveUser(WorkspaceService $service, ?string $id, array $input): array
{
    require_role($service->viewer, 'admin');
    reject_unknown_fields($input, ['name', 'email', 'roles', 'groupId']);
    if (!$input) problem(422, 'VALIDATION_ERROR', 'Нет полей для сохранения.');
    $state = user_edit_state($service->db, $id);
    $input = user_edit_fields($input, $id === null);
    $roles = $input['roles'] ?? $state['roles'];
    $group = array_key_exists('groupId', $input) ? $input['groupId'] : ($state['membership']['group_id'] ?? null);
    $errors = user_edit_constraints($service->db, $id, $input, $roles, $group);
    if ($id !== null) $errors = array_replace($errors, user_edit_removal_constraints($service->db, $id, $state, $roles, $group));
    if ($errors) problem(422, 'VALIDATION_ERROR', 'Проверьте поля пользователя.', $errors);
    try {
        $id = $id === null ? user_create_records($service->db, $input, $roles, $group) : user_update_records($service->db, $id, $input, $state, $roles, $group);
    } catch (PDOException $error) {
        if (($error->errorInfo[1] ?? null) === 1062 && isset($input['email']) && row($service->db, 'SELECT id FROM users WHERE email = ? AND id <> ?', [$input['email'], $id])) problem(422, 'VALIDATION_ERROR', 'Этот email уже используется.', ['email' => 'Укажите другой email.']);
        throw $error;
    }
    return user_view($service->db, row($service->db, 'SELECT * FROM users WHERE id = ?', [$id]));
}

/**
 * Создаёт неактивную учётку со случайным неизвестным паролем и сохраняет её роли и необязательное членство.
 *
 * Изменяет: group_memberships, user_roles, users.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции. Читаемые ключи: email, name.
 * @param array $roles Проверенный непустой список уникальных кодов ролей.
 * @param ?string $group Nullable идентификатор группы для членства либо название исходной группы в замечании.
 * @return string Проверенная строка результата, описанного в назначении функции.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function user_create_records(PDO $db, array $input, array $roles, ?string $group): string
{
    $id = new_id();
    $passwordHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
    execute_sql($db, 'INSERT INTO users (id, name, email, password_hash, active) VALUES (?, ?, ?, ?, 0)', [$id, $input['name'], $input['email'], $passwordHash]);
    foreach ($roles as $role) execute_sql($db, 'INSERT INTO user_roles (user_id, role) VALUES (?, ?)', [$id, $role]);
    if ($group !== null) execute_sql($db, 'INSERT INTO group_memberships (user_id, group_id) VALUES (?, ?)', [$id, $group]);
    return $id;
}

/**
 * Меняет только переданные поля профиля, роли и членство; изменение email отзывает прежнюю ссылку доступа.
 *
 * Читает: account_access_tokens, group_memberships, user_roles. Изменяет: account_access_tokens, group_memberships, user_roles, users.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $id Идентификатор пользователя.
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции. Читаемые ключи: email, name.
 * @param array $state Исходное состояние профиля: user, roles и nullable membership.
 * @param array $roles Проверенный непустой список уникальных кодов ролей.
 * @param ?string $group Nullable идентификатор группы для членства либо название исходной группы в замечании.
 * @return string Проверенная строка результата, описанного в назначении функции.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function user_update_records(PDO $db, string $id, array $input, array $state, array $roles, ?string $group): string
{
    if (array_key_exists('roles', $input)) {
        foreach (array_diff($state['roles'], $roles) as $role) execute_sql($db, 'DELETE FROM user_roles WHERE user_id = ? AND role = ?', [$id, $role]);
        foreach (array_diff($roles, $state['roles']) as $role) execute_sql($db, 'INSERT INTO user_roles (user_id, role) VALUES (?, ?)', [$id, $role]);
    }
    if (isset($input['name'])) execute_sql($db, 'UPDATE users SET name = ? WHERE id = ?', [$input['name'], $id]);
    if (isset($input['email'])) {
        execute_sql($db, 'UPDATE users SET email = ? WHERE id = ?', [$input['email'], $id]);
        if ($input['email'] !== $state['user']['email']) execute_sql($db, 'DELETE FROM account_access_tokens WHERE user_id = ?', [$id]);
    }
    if (array_key_exists('groupId', $input)) {
        if ($group === null) execute_sql($db, 'DELETE FROM group_memberships WHERE user_id = ?', [$id]);
        elseif ($state['membership']) execute_sql($db, 'UPDATE group_memberships SET group_id = ? WHERE user_id = ?', [$group, $id]);
        else execute_sql($db, 'INSERT INTO group_memberships (user_id, group_id) VALUES (?, ?)', [$id, $group]);
    }
    return $id;
}
