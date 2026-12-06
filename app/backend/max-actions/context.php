<?php
declare(strict_types=1);

/** Проверка и выполнение действий по callback MAX. Внутренний модуль «context»; загружается фасадом ../max-actions.php. */

/**
 * Разбирает версионированную строку кнопки MAX и разрешает только известные виды предметов и действия.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param mixed $payload Версионированные данные кнопки; идентификаторы не заменяют проверку полномочий.
 * @return ?array Проверенные данные операции либо null при отсутствии допустимого контекста.
 */
function max_action_payload(mixed $payload): ?array
{
    if (!is_string($payload) || !preg_match('/^pp1:(approval|invitation):([A-Za-z0-9_-]{1,36}):([A-Za-z0-9_-]{1,36}):(approve|reject|accept|reserve_prompt|reserve_back|reserve|decline|withdraw)$/D', $payload, $parts)) return null;
    $allowed = $parts[1] === 'approval' ? ['approve', 'reject'] : ['accept', 'reserve_prompt', 'reserve_back', 'reserve', 'decline', 'withdraw'];
    if (!in_array($parts[4], $allowed, true)) return null;
    return ['kind' => $parts[1], 'id' => $parts[2], 'notificationId' => $parts[3], 'action' => $parts[4]];
}

/**
 * Связывает MAX-пользователя с активной учёткой и заново проверяет принадлежность уведомления, заявки и кнопки.
 *
 * Читает: max_links, max_outbox, notifications, users.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $sender Десятичный внешний MAX user_id, проверенный max_numeric_id().
 * @param array $payload Версионированные данные кнопки; идентификаторы не заменяют проверку полномочий.
 * @return ?array Проверенные данные операции либо null при отсутствии допустимого контекста.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_action_context(PDO $db, string $sender, array $payload): ?array
{
    $user = row($db, 'SELECT u.* FROM max_links l JOIN users u ON u.id = l.user_id WHERE l.max_user_id = ? AND u.active = 1 AND u.directory_enabled = 1', [$sender]);
    if (!$user) return null;
    $viewer = user_view($db, $user);
    $notification = row($db, 'SELECT * FROM notifications WHERE id = ? AND user_id = ?', [$payload['notificationId'], $viewer['id']]);
    if (!$notification) return null;
    $table = $payload['kind'] === 'approval' ? 'group_approvals' : 'invitations';
    $subject = row($db, 'SELECT * FROM ' . $table . ' WHERE id = ?', [$payload['id']]);
    if (!$subject || $notification['request_id'] !== $subject['request_id']) return null;
    $expectedEvents = $payload['kind'] === 'approval'
        ? ['approval:' . $subject['request_id'] . ':' . $subject['group_id']]
        : ['invitation:' . $subject['request_id'] . ':' . $viewer['id'],
            'reservation:' . $subject['id'], 'reservation-promoted:' . $subject['id']];
    if (!in_array($notification['event_key'], $expectedEvents, true)) return null;
    $service = new WorkspaceService($db, $viewer);
    if ($payload['kind'] === 'approval') {
        if (!array_intersect(['curator', 'leader'], $viewer['roles']) || $service->responsible($subject['group_id']) !== $viewer['id']) return null;
    } elseif ($subject['user_id'] !== $viewer['id'] || !in_array('student', $viewer['roles'], true)) return null;

    // Одной ссылки на notification недостаточно: это сообщение действительно
    // начинали отправлять именно этому MAX-получателю с тем же action context.
    $deliveries = rows($db, "SELECT attachments_json FROM max_outbox WHERE notification_id = ? AND user_id = ? AND max_user_id = ? AND state IN ('sent', 'sending', 'uncertain')", [$notification['id'], $viewer['id'], $sender]);
    $delivered = false;
    foreach ($deliveries as $delivery) {
        $envelope = json_decode($delivery['attachments_json'] ?? 'null', true);
        if (is_array($envelope) && ($envelope['version'] ?? null) === 1
            && ($envelope['action']['kind'] ?? null) === $payload['kind'] && ($envelope['action']['id'] ?? null) === $payload['id']) $delivered = true;
    }
    if (!$delivered) return null;
    return ['service' => $service, 'viewer' => $viewer, 'subject' => $subject, 'notification' => $notification, 'payload' => $payload];
}

/**
 * Объясняет актуальный результат нажатия человеческим текстом вместо возврата сырой API-ошибки.
 *
 * Читает: group_approvals, invitations.
 *
 * @param array $context Доверенный контекст действия: service, viewer и принадлежащая ему subject; получен после проверки MAX-привязки.
 * @return string Проверенная строка результата, описанного в назначении функции.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_action_current_text(array $context): string
{
    $service = $context['service'];
    $payload = $context['payload'];
    $request = $service->requestRow($context['subject']['request_id']);
    if ($request['lifecycle'] === 'cancelled') return 'Заявка отменена. Новые ответы не принимаются.';
    if ($request['lifecycle'] === 'completed') return 'Мероприятие завершено. Новые ответы не принимаются.';
    if ($service->eventEnded($request)) return 'Время мероприятия уже закончилось.';
    if ($payload['kind'] === 'approval') {
        $subject = row($service->db, 'SELECT decision FROM group_approvals WHERE id = ?', [$payload['id']]);
        return match ($subject['decision']) {
            'approved' => 'Рассылка в группу разрешена.',
            'rejected' => 'Рассылка в группу отклонена.',
            default => 'Согласование ожидает решения. Выберите действие под сообщением.',
        };
    }
    $subject = row($service->db, 'SELECT * FROM invitations WHERE id = ?', [$payload['id']]);
    $view = $service->invitationView($subject);
    if ($service->eventStarted($request)) return match ($subject['response']) {
        'accepted' => 'Мероприятие уже началось. Ваше участие подтверждено; отмена участия закрыта.',
        'reserved' => 'Мероприятие уже началось. Основное место не подтверждено. Перевод из резерва и выход из него закрыты.',
        'declined' => 'Мероприятие уже началось. Ваш отказ от участия сохранён.',
        'withdrawn' => 'Мероприятие уже началось. Ваше участие было отменено.',
        default => 'Мероприятие уже началось. Запись и резерв закрыты; можно сохранить только отказ от участия.',
    };
    if ($subject['response'] === 'pending' && isset($view['scheduleAvailability']) && $view['scheduleAvailability']['status'] !== 'free') return $view['scheduleAvailability']['reason'] . ' Запись пока недоступна; можно отказаться.';
    return match ($subject['response']) {
        'accepted' => 'Ваше участие подтверждено. До начала мероприятия его можно отменить.',
        'reserved' => 'Вы в резерве. Основное место пока не подтверждено.'
            . (is_int($view['reservationPosition'] ?? null) ? ' Ваша позиция в очереди: ' . $view['reservationPosition'] . '.' : ''),
        'declined' => 'Ваш отказ от участия сохранён. Повторно записаться на эту заявку нельзя.',
        'withdrawn' => 'Ваше участие отменено. Повторно записаться на эту заявку нельзя.',
        default => $view['state'] === 'full'
            ? 'Основных мест сейчас нет. Запись в резерв требует отдельного подтверждения.' : 'Ответ ещё не выбран. Используйте кнопки под сообщением.',
    };
}

/**
 * Атомарно ограничивает частоту кнопок одного MAX-пользователя без общего сброса чужих счётчиков.
 *
 * Читает: max_rate_limits. Изменяет: max_rate_limits.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $sender Десятичный внешний MAX user_id, проверенный max_numeric_id().
 * @return bool true означает успешную проверку/обработку; false — отсутствие разрешённого результата.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_callback_rate_allowed(PDO $db, string $sender): bool
{
    $bucket = hash('sha256', 'callback:' . $sender);
    $now = time();
    execute_sql($db, 'INSERT INTO max_rate_limits (bucket, attempts, window_started) VALUES (?, 0, ?) ON DUPLICATE KEY UPDATE bucket = VALUES(bucket)', [$bucket, $now]);
    $rate = row($db, 'SELECT attempts, window_started FROM max_rate_limits WHERE bucket = ?', [$bucket]);
    if ($now - (int)$rate['window_started'] >= 60) {
        execute_sql($db, 'UPDATE max_rate_limits SET attempts = 0, window_started = ? WHERE bucket = ?', [$now, $bucket]);
        $rate['attempts'] = 0;
    }
    if ((int)$rate['attempts'] >= 20) return false;
    execute_sql($db, 'UPDATE max_rate_limits SET attempts = attempts + 1 WHERE bucket = ?', [$bucket]);
    return true;
}
