<?php
declare(strict_types=1);

/** Административное чтение и управление почтовой очередью. Внутренний модуль «views»; загружается фасадом ../email-admin.php. */

/**
 * Готовит список либо подробную карточку письма и вычисляет доступные сейчас команды.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $item Строка задания доставки с идентификаторами, состоянием, попытками и контекстом уведомления.
 * @param bool $detail true включает полный текст и HTML карточки; false возвращает компактную строку списка.
 * @return array id/state/attempts/availableAt/createdAt/sentAt/lastError/version/recipient/notification/allowedActions/blockedReason; текст уведомления сокращён, если detail=false.
 */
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

/**
 * Проверяет права администратора и отдаёт фильтрованную страницу очереди со счётчиками и квотой.
 *
 * Читает: email_outbox, notifications, users.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $viewer Проверенная учётка: id, name, email, roles, groupId и active; роли не берутся из тела запроса.
 * @param array $query Параметры строки запроса/административного фильтра; не произвольный фрагмент URL.
 * @return array{items:array,pagination:array,counts:array,serverTime:string} Страница карточек email_admin_view(), счётчики всех состояний и время БД для корректного переноса отправки.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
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

/**
 * Возвращает администратору содержимое одного письма и разрешённые действия над ним.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $viewer Проверенная учётка: id, name, email, roles, groupId и active; роли не берутся из тела запроса.
 * @param string $id Идентификатор письма в email_outbox.
 * @return array Подробная карточка email_admin_view(detail=true) после проверки роли admin.
 * @throws ApiProblem Нарушены права, состояние либо контракт входных данных.
 */
function email_admin_item(PDO $db, array $viewer, string $id): array
{
    require_role($viewer, 'admin');
    return analytics_read($db, fn() => email_admin_view($db, email_admin_record($db, $id), true));
}
