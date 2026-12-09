<?php
declare(strict_types=1);

/** Привязки MAX, команды пользователя и ответы бота. Внутренний модуль «profile»; загружается фасадом ../max-link.php. */

/**
 * Выполняет изменение MAX-состояния с общей транзакционной блокировкой либо использует уже открытую транзакцию.
 *
 * Читает: command_mutex.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param callable $operation Операция без аргументов; её результат возвращается, исключение откатывает собственную транзакцию.
 * @return mixed Результат переданной операции без дополнительного преобразования.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_atomic(PDO $db, callable $operation): mixed
{
    if ($db->inTransaction()) return $operation();
    $db->beginTransaction();
    try {
        row($db, 'SELECT id FROM command_mutex WHERE id = 1 FOR UPDATE');
        $result = $operation();
        $db->commit();
        return $result;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

/**
 * Удаляет только просроченные коды привязки и подтверждения MAX, не затрагивая действующие ссылки.
 *
 * Читает: max_bot_confirmations, max_link_codes. Изменяет: max_bot_confirmations, max_link_codes.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_purge_expired(PDO $db): void
{
    max_atomic($db, function () use ($db) {
        execute_sql($db, 'DELETE FROM max_link_codes WHERE expires_at <= UTC_TIMESTAMP()');
        execute_sql($db, 'DELETE FROM max_bot_confirmations WHERE expires_at <= UTC_TIMESTAMP()');
    });
}

/**
 * Готовит владельцу безопасное состояние MAX-привязки без раскрытия внешнего идентификатора и токена бота.
 *
 * Читает: max_links.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $userId Внутренний идентификатор пользователя платформы, не MAX-id и не внешний логин.
 * @return array{available:bool,linked:bool,notificationsEnabled:bool,linkedAt:?string,botUrl:?string} Публичное состояние личной привязки без MAX user_id и токена бота.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_status(PDO $db, string $userId): array
{
    $link = row($db, 'SELECT enabled, linked_at FROM max_links WHERE user_id = ?', [$userId]);
    $settings = max_settings();
    return [
        'available' => max_profile_linking_enabled(), 'linked' => $link !== null,
        'notificationsEnabled' => max_configured() && $link && (bool)$link['enabled'] && notification_channel($db, $userId) === 'max',
        'linkedAt' => $link ? str_replace(' ', 'T', $link['linked_at']) . 'Z' : null,
        'botUrl' => preg_match('/^[A-Za-z0-9_]+$/D', $settings['botUsername']) ? 'https://max.ru/' . $settings['botUsername'] : null,
    ];
}

/**
 * Выдаёт вошедшему пользователю короткоживущий код MAX после явного согласия, сохраняя в БД только хеш.
 *
 * Читает: max_link_codes. Изменяет: max_link_codes.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции. Читаемые ключи: consent.
 * @return array{code:string,expiresAt:string,botUrl:?string} Однократный 12-значный секрет привязки на 10 минут; в БД остаётся только хеш.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_issue_code(PDO $db, array $input): array
{
    if (!max_profile_linking_enabled()) problem(503, 'MAX_LINKING_DISABLED', 'Привязка профилей к MAX выключена.');
    if (($input['consent'] ?? null) !== true) problem(422, 'VALIDATION_ERROR', 'Подтвердите согласие на привязку и личные уведомления.', ['consent' => 'Необходимо согласие.']);
    return max_atomic($db, function () use ($db) {
        $viewer = current_user($db); // Повторная проверка под блокировкой.
        max_purge_expired($db); // Уже внутри общей транзакции, без вложенного commit.
        $current = row($db, 'SELECT created_at FROM max_link_codes WHERE user_id = ?', [$viewer['id']]);
        if ($current && strtotime($current['created_at'] . ' UTC') > time() - 30) problem(429, 'TOO_MANY_ATTEMPTS', 'Новый код можно получить через 30 секунд.');
        do {
            $code = (string)random_int(100000000000, 999999999999);
            $hash = hash('sha256', $code);
        } while (row($db, 'SELECT user_id FROM max_link_codes WHERE code_hash = ?', [$hash]));
        execute_sql($db, 'DELETE FROM max_link_codes WHERE user_id = ?', [$viewer['id']]);
        execute_sql($db, 'INSERT INTO max_link_codes (user_id, code_hash, expires_at) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE))', [$viewer['id'], $hash]);
        return ['code' => $code, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 600), 'botUrl' => max_status($db, $viewer['id'])['botUrl']];
    });
}

/**
 * Меняет доставку MAX для владельца существующей привязки и синхронизирует единственный выбранный канал.
 *
 * Читает: max_bot_confirmations, max_links. Изменяет: max_bot_confirmations.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $userId Внутренний идентификатор пользователя платформы, не MAX-id и не внешний логин.
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции. Читаемые ключи: enabled.
 * @return array Актуальный max_status() после выбора единственного канала.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_update_preferences(PDO $db, string $userId, array $input): array
{
    if (!is_bool($input['enabled'] ?? null)) problem(422, 'VALIDATION_ERROR', 'Укажите enabled как true или false.');
    if (!row($db, 'SELECT user_id FROM max_links WHERE user_id = ?', [$userId])) problem(409, 'MAX_NOT_LINKED', 'Сначала привяжите профиль к MAX.');
    execute_sql($db, 'DELETE FROM max_bot_confirmations WHERE user_id = ?', [$userId]);
    $current = notification_channel($db, $userId);
    // Отключение MAX не снимает отдельно выбранную подписку по почте.
    notification_set_channel($db, $userId, $input['enabled'] ? 'max' : ($current === 'max' ? 'none' : $current));
    return max_status($db, $userId);
}

/**
 * Удаляет MAX-привязку и её временные доказательства владения, прекращая ожидающую доставку.
 *
 * Читает: max_bot_confirmations, max_link_codes, max_links. Изменяет: max_bot_confirmations, max_link_codes, max_links.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $userId Внутренний идентификатор пользователя платформы, не MAX-id и не внешний логин.
 * @return array Актуальный max_status() после удаления связи; почта автоматически не включается.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_unlink(PDO $db, string $userId): array
{
    execute_sql($db, 'DELETE FROM max_bot_confirmations WHERE user_id = ?', [$userId]);
    execute_sql($db, 'DELETE FROM max_link_codes WHERE user_id = ?', [$userId]);
    $channel = notification_channel($db, $userId);
    execute_sql($db, 'DELETE FROM max_links WHERE user_id = ?', [$userId]);
    // Удаление привязки не должно незаметно включать email.
    notification_set_channel($db, $userId, $channel === 'max' ? 'none' : $channel);
    return max_status($db, $userId);
}
