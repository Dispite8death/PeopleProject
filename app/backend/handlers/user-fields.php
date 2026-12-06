<?php
declare(strict_types=1);

/** Обработчики «user-fields». Изменения вызываются внутри WorkspaceService::command(); исходная основа написана пользователем. */

/**
 * Проверяет непустой список уникальных известных ролей, не принимая ассоциативный массив вместо списка.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции. Читаемые ключи: roles.
 * @return list<string> Непустые уникальные известные роли без автоматического изменения сочетаний.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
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

/**
 * Проверяет строковый идентификатор связанной записи либо явное null для снятия связи.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции.
 * @param string $field Имя одного разрешённого поля профиля.
 * @return ?string Строка результата либо null, если применимого значения нет.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function nullable_user_id_field(array $input, string $field): ?string
{
    $value = $input[$field];
    if ($value !== null && (!is_string($value) || !preg_match('/^[A-Za-z0-9_-]{1,36}$/D', $value))) {
        problem(422, 'VALIDATION_ERROR', 'Некорректный идентификатор.', [$field => 'Ожидается идентификатор или null.']);
    }
    return $value;
}

/**
 * Читает существующий профиль, роли и членство либо возвращает пустое исходное состояние для создания.
 *
 * Читает: group_memberships, user_roles, users.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param ?string $id Идентификатор пользователя.
 * @return array{user:?array,roles:array,membership:?array} Снимок профиля перед редактированием либо пустая основа создания.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function user_edit_state(PDO $db, ?string $id): array
{
    if ($id === null) return ['user' => null, 'roles' => [], 'membership' => null];
    $user = row($db, 'SELECT * FROM users WHERE id = ?', [$id]);
    if (!$user) problem(404, 'NOT_FOUND', 'Пользователь не найден.');
    return ['user' => $user,
        'roles' => array_column(rows($db, 'SELECT role FROM user_roles WHERE user_id = ?', [$id]), 'role'),
        'membership' => row($db, 'SELECT group_id FROM group_memberships WHERE user_id = ?', [$id])];
}

/**
 * Выбирает обязательные при создании и фактически переданные при правке поля, затем собирает ошибки вместе.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции.
 * @param bool $creating true проверяет все обязательные поля новой учётки; false — только переданные правки.
 * @return array{name?:string,email?:string,roles?:array,groupId?:?string} Проверенные поля создания либо переданный PATCH; при создании присутствуют все четыре ключа.
 */
function user_edit_fields(array $input, bool $creating): array
{
    $checks = [];
    foreach (['name', 'email', 'roles', 'groupId'] as $field) {
        if ($creating || array_key_exists($field, $input)) $checks[$field] = fn() => user_edit_field($input, $field);
    }
    return validated_fields($checks);
}

/**
 * Проверяет одно поле профиля: имя, нормализованный email, роли либо nullable идентификатор группы.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции.
 * @param string $field Имя одного разрешённого поля профиля.
 * @return mixed Результат переданной операции без дополнительного преобразования.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function user_edit_field(array $input, string $field): mixed
{
    if (!array_key_exists($field, $input)) problem(422, 'VALIDATION_ERROR', 'Обязательное поле отсутствует.', [$field => 'Заполните поле.']);
    if ($field === 'roles') return user_roles_field($input);
    if ($field === 'groupId') return nullable_user_id_field($input, $field);
    if ($field === 'name') return text_field($input, $field, 120);
    $email = mb_strtolower(text_field($input, $field, 254));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) problem(422, 'VALIDATION_ERROR', 'Неверный email.', ['email' => 'Введите корректный email.']);
    return $email;
}
