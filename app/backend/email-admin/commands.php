<?php
declare(strict_types=1);

/** Административное чтение и управление почтовой очередью. Внутренний модуль «commands»; загружается фасадом ../email-admin.php. */

/**
 * Применяет разрешённую административную команду очереди с проверкой версии, состояния и актуальности уведомления.
 *
 * Изменяет: email_outbox.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $viewer Проверенная учётка: id, name, email, roles, groupId и active; роли не берутся из тела запроса.
 * @param string $id Идентификатор письма в email_outbox.
 * @param array $input Поля входного объекта; разрешённые ключи проверяются валидатором этой операции. Читаемые ключи: action, expectedVersion.
 * @return array{item:array} Свежая подробная карточка email_admin_view() после безопасного изменения задания.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 * @throws LogicException Операция не может быть выполнена по проверенному внутреннему контракту.
 */
function email_admin_update(PDO $db, array $viewer, string $id, array $input): array
{
    require_role($viewer, 'admin');
    if (!$db->inTransaction()) throw new LogicException('Изменение очереди требует command()-транзакцию.');
    reject_unknown_fields($input, ['action', 'deliverAfter', 'expectedVersion']);
    $action = $input['action'] ?? null;
    if (!is_string($action) || !in_array($action, ['reschedule', 'cancel', 'retry'], true)) problem(422, 'VALIDATION_ERROR', 'Выберите действие с письмом.', ['action' => 'Допустимы reschedule, cancel, retry.']);
    if (!is_string($input['expectedVersion'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $input['expectedVersion'])) problem(422, 'VALIDATION_ERROR', 'Откройте свежую карточку письма.', ['expectedVersion' => 'Требуется версия из текущей карточки.']);
    if ($action !== 'reschedule' && array_key_exists('deliverAfter', $input)) problem(422, 'VALIDATION_ERROR', 'Дата разрешена только для переноса отправки.', ['deliverAfter' => 'Уберите поле для этого действия.']);
    $item = email_admin_record($db, $id, true);
    if (!hash_equals(email_admin_version($item), $input['expectedVersion'])) problem(409, 'STATE_CHANGED', 'Письмо уже изменилось. Обновите список и повторите действие.');
    if ($action === 'cancel') {
        if (!in_array($item['state'], ['pending', 'failed'], true)) problem(409, 'STATE_CHANGED', 'Отменить можно только ожидающее письмо или письмо с отказом доставки.');
        execute_sql($db, "UPDATE email_outbox SET state = 'cancelled', lease_until = NULL, last_error = 'ADMIN_CANCELLED' WHERE id = ?", [$id]);
    } elseif ($action === 'reschedule') {
        if ($item['state'] !== 'pending') problem(409, 'STATE_CHANGED', 'Перенести можно только ожидающее письмо.');
        $dateInput = $input;
        // Браузерный Date.toISOString() содержит миллисекунды; очередь БД хранит секунды.
        if (is_string($dateInput['deliverAfter'] ?? null)) {
            $dateInput['deliverAfter'] = preg_replace('/(\d{2}:\d{2}:\d{2})\.\d{1,6}(Z|[+-]\d{2}:\d{2})$/D', '$1$2', $dateInput['deliverAfter']);
        }
        $at = utc_date($dateInput, 'deliverAfter');
        $now = strtotime(row($db, 'SELECT UTC_TIMESTAMP() AS now')['now'] . ' UTC');
        $stamp = strtotime($at . ' UTC');
        if ($stamp <= $now || $stamp > $now + 30 * 86400) problem(422, 'VALIDATION_ERROR', 'Выберите будущее время в пределах 30 суток.', ['deliverAfter' => 'Дата должна быть позже текущего времени и не дальше 30 суток.']);
        execute_sql($db, 'UPDATE email_outbox SET available_at = ? WHERE id = ?', [$at, $id]);
    } else {
        $reason = email_admin_retry_reason($db, $item);
        if ($reason !== null) problem(409, 'STATE_CHANGED', $reason);
        // Номер попытки только растёт: ключ журнала outbox:id:attempt не должен повторяться.
        // Маркер разрешает одну ручную попытку, а не запускает новый цикл автоматических повторов.
        execute_sql($db, "UPDATE email_outbox SET state = 'pending', available_at = UTC_TIMESTAMP(), lease_until = NULL, last_error = 'MANUAL_RETRY_REQUESTED' WHERE id = ?", [$id]);
    }
    return ['item' => email_admin_view($db, email_admin_record($db, $id), true)];
}
