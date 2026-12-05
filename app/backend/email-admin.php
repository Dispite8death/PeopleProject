<?php
declare(strict_types=1);
require_once __DIR__ . '/analytics.php';
require_once __DIR__ . '/email-delivery.php';

function email_admin_states(): array
{
    return ['pending', 'sending', 'sent', 'failed', 'cancelled', 'uncertain'];
}

/** Known negative outcomes only. A syntactically valid unknown code is not proof. */
function email_admin_retry_codes(): array
{
    return ['SMTP_TEMPORARY_FAILURE', 'SMTP_AUTH_FAILED', 'SMTP_RECIPIENT_REJECTED',
        'SMTP_SENDER_REJECTED', 'SMTP_REJECTED', 'SMTP_CONNECTION_FAILED', 'TEMPLATE_ERROR'];
}

function email_admin_select(): string
{
    return "SELECT o.*, n.title, n.text, n.request_id, n.event_key AS notification_event,
        u.name AS recipient_name, u.email AS current_email, u.active AS recipient_active,
        COALESCE(p.channel, 'email') AS current_channel
        FROM email_outbox o JOIN notifications n ON n.id = o.notification_id
        JOIN users u ON u.id = o.user_id LEFT JOIN notification_preferences p ON p.user_id = o.user_id";
}

function email_admin_record(PDO $db, string $id, bool $lock = false): array
{
    if (!preg_match('/^[A-Za-z0-9_-]{1,36}$/D', $id)) problem(404, 'NOT_FOUND', 'Письмо в очереди не найдено.');
    $item = row($db, email_admin_select() . ' WHERE o.id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id]);
    if (!$item) problem(404, 'NOT_FOUND', 'Письмо в очереди не найдено.');
    return $item;
}

/** Optimistic concurrency also detects changes that keep state=pending. */
function email_admin_version(array $item): string
{
    $values = [];
    foreach (['id', 'state', 'attempts', 'available_at', 'lease_until', 'last_error', 'sent_at', 'recipient_email'] as $field) {
        $values[$field] = $field === 'attempts' ? (int)$item[$field] : $item[$field];
    }
    return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
}

function email_admin_text(string $value, int $max): string
{
    $value = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', '', $value) ?? '';
    return mb_strlen($value) > $max ? mb_substr($value, 0, $max - 1) . '…' : $value;
}

function email_admin_current_reason(PDO $db, array $item): ?string
{
    if (!(bool)$item['recipient_active']) return 'Профиль получателя выключен.';
    if ($item['current_email'] !== $item['recipient_email']) return 'Email профиля изменился. Это письмо сохранено для прежнего адреса; адрес в очереди не подменяется.';
    if ($item['current_channel'] !== 'email') return 'Получатель выбрал другой канал уведомлений.';
    if (!email_notification_current($db, $item)) return 'Уведомление утратило актуальность: состояние заявки, согласования или приглашения изменилось.';
    return null;
}

function email_admin_retry_reason(PDO $db, array $item): ?string
{
    if ($item['state'] !== 'failed') return 'Повтор доступен только для письма с доказанным отказом доставки.';
    if (!in_array($item['last_error'], email_admin_retry_codes(), true)) return 'Нет подтверждения, что SMTP не принял письмо. Безопасный повтор недоступен.';
    $history = row($db, "SELECT COALESCE(SUM(state IN ('reserved','accepted','uncertain')),0) AS risky,
        MAX(attempt_number) AS last_attempt FROM email_quota_usage WHERE outbox_id = ?", [$item['id']]);
    if ((int)$history['risky'] > 0 || (int)$history['last_attempt'] > (int)$item['attempts']) {
        return 'История попыток требует проверки. Повтор может доставить дубликат и недоступен.';
    }
    if (!mail_configured()) return 'SMTP выключен или настроен некорректно. Сначала восстановите отправку.';
    return email_admin_current_reason($db, $item);
}

function email_admin_view(PDO $db, array $item, bool $detail = false): array
{
    $actions = [];
    $reason = null;
    if ($item['state'] === 'pending') {
        $actions = ['reschedule', 'cancel'];
        $reason = email_admin_current_reason($db, $item);
    } elseif ($item['state'] === 'failed') {
        $actions = ['cancel'];
        $reason = email_admin_retry_reason($db, $item);
        if ($reason === null) $actions[] = 'retry';
    } elseif ($item['state'] === 'uncertain') $reason = 'Исход отправки неизвестен. Автоматический и ручной повтор запрещены, чтобы не доставить дубликат.';
    elseif ($item['state'] === 'sending') $reason = 'Письмо уже передаётся SMTP. Редактирование и отмена недоступны.';
    elseif ($item['state'] === 'sent') $reason = 'SMTP уже принял письмо. Отозвать или повторить его через очередь нельзя.';
    elseif ($item['state'] === 'cancelled') $reason = 'Отправка отменена. Возобновление старого события не предусмотрено.';
    $code = $item['last_error'];
    $safeCodes = [...email_admin_retry_codes(), 'SMTP_DELIVERY_UNCERTAIN', 'WORKER_INTERRUPTED',
        'UNEXPECTED_DELIVERY_ERROR', 'EMAIL_CHANGED', 'CHANNEL_CHANGED', 'USER_INACTIVE',
        'NOTIFICATION_OBSOLETE', 'POLICY_SUPPRESSED', 'CAPACITY_REOPENED', 'REQUEST_CLOSED', 'ADMIN_CANCELLED', 'MANUAL_RETRY_REQUESTED',
        'MAIL_INVALID_RECIPIENT', 'MAIL_TEST_RECIPIENT_BLOCKED', 'SMTP_DELIVERY_ERROR',
        'MAIL_CONFIG_INVALID', 'MAIL_NOT_CONFIGURED', 'MAIL_DEPENDENCY_MISSING', 'MAIL_EXTENSION_MISSING'];
    if ($code !== null && !in_array($code, $safeCodes, true)) $code = 'UNKNOWN_ERROR';
    return [
        'id' => $item['id'], 'state' => $item['state'], 'attempts' => (int)$item['attempts'],
        'availableAt' => email_quota_iso($item['available_at']), 'createdAt' => email_quota_iso($item['created_at']),
        'sentAt' => email_quota_iso($item['sent_at']), 'lastError' => $code,
        'version' => email_admin_version($item),
        'recipient' => ['id' => $item['user_id'], 'name' => email_admin_text($item['recipient_name'], 120),
            'email' => $item['recipient_email'], 'currentEmail' => $item['current_email'],
            'active' => (bool)$item['recipient_active'], 'channel' => $item['current_channel']],
        'notification' => ['id' => $item['notification_id'], 'title' => email_admin_text($item['title'], 160),
            'text' => email_admin_text($item['text'], $detail ? 4000 : 240), 'requestId' => $item['request_id']],
        'allowedActions' => $actions, 'blockedReason' => $reason,
    ];
}

function email_admin_queue(PDO $db, array $viewer, array $query): array
{
    require_role($viewer, 'admin');
    reject_unknown_fields($query, ['state', 'search', 'page', 'perPage']);
    $state = $query['state'] ?? 'all';
    if (!is_string($state) || !in_array($state, ['all', ...email_admin_states()], true)) problem(422, 'VALIDATION_ERROR', 'Неизвестный статус очереди.', ['state' => 'Выберите статус из списка.']);
    $parse = static function (mixed $value, string $field, int $max): int {
        if ((is_int($value) && $value >= 1 && $value <= $max)
            || (is_string($value) && preg_match('/^[1-9][0-9]{0,5}$/D', $value) && (int)$value <= $max)) return (int)$value;
        problem(422, 'VALIDATION_ERROR', 'Некорректная страница очереди.', [$field => "Нужно целое от 1 до $max."]);
    };
    $page = $parse($query['page'] ?? 1, 'page', 100000);
    $perPage = $parse($query['perPage'] ?? 25, 'perPage', 100);
    $search = $query['search'] ?? '';
    if (!is_string($search) || !mb_check_encoding($search, 'UTF-8') || mb_strlen(trim($search)) > 200 || preg_match('/[\x00-\x1f\x7f]/', $search)) {
        problem(422, 'VALIDATION_ERROR', 'Проверьте строку поиска.', ['search' => 'Не более 200 символов без управляющих знаков.']);
    }
    $search = trim($search);
    return analytics_read($db, function () use ($db, $page, $perPage, $state, $search): array {
        $where = [];
        $params = [];
        if ($state !== 'all') { $where[] = 'o.state = ?'; $params[] = $state; }
        if ($search !== '') {
            $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
            $where[] = "(o.recipient_email LIKE ? ESCAPE '!' OR u.name LIKE ? ESCAPE '!' OR n.title LIKE ? ESCAPE '!' OR o.id LIKE ? ESCAPE '!')";
            array_push($params, $pattern, $pattern, $pattern, $pattern);
        }
        $clause = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $total = (int)row($db, 'SELECT COUNT(*) AS n FROM email_outbox o JOIN notifications n ON n.id = o.notification_id JOIN users u ON u.id = o.user_id' . $clause, $params)['n'];
        $offset = ($page - 1) * $perPage;
        $items = rows($db, email_admin_select() . $clause . " ORDER BY o.dispatch_order DESC LIMIT $perPage OFFSET $offset", $params);
        $counts = array_fill_keys(email_admin_states(), 0);
        foreach (rows($db, 'SELECT state, COUNT(*) AS n FROM email_outbox GROUP BY state') as $count) $counts[$count['state']] = (int)$count['n'];
        return ['items' => array_map(fn($item) => email_admin_view($db, $item), $items),
            'pagination' => ['page' => $page, 'perPage' => $perPage, 'total' => $total, 'pages' => max(1, (int)ceil($total / $perPage))],
            'counts' => $counts, 'serverTime' => email_quota_iso(row($db, 'SELECT UTC_TIMESTAMP(6) AS now')['now'])];
    });
}

function email_admin_item(PDO $db, array $viewer, string $id): array
{
    require_role($viewer, 'admin');
    return analytics_read($db, fn() => email_admin_view($db, email_admin_record($db, $id), true));
}

/** Only under WorkspaceService::command(), with fresh admin rights and mutex. */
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
        // Browser Date.toISOString() includes milliseconds; SQL queue is seconds.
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
        // Attempts stay monotonic: ledger identity outbox:id:attempt cannot collide.
        // This marker makes the next manual send a single attempt, not a new retry cycle.
        execute_sql($db, "UPDATE email_outbox SET state = 'pending', available_at = UTC_TIMESTAMP(), lease_until = NULL, last_error = 'MANUAL_RETRY_REQUESTED' WHERE id = ?", [$id]);
    }
    return ['item' => email_admin_view($db, email_admin_record($db, $id), true)];
}
