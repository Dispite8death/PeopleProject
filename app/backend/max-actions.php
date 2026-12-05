<?php
declare(strict_types=1);
require_once __DIR__ . '/max-link.php';
require_once __DIR__ . '/service.php';
require_once __DIR__ . '/max-action-ui.php';

/** Payload задаёт только предмет действия. Учётка и права всегда читаются из БД. */
function max_action_payload(mixed $payload): ?array
{
    if (!is_string($payload) || !preg_match('/^pp1:(approval|invitation):([A-Za-z0-9_-]{1,36}):([A-Za-z0-9_-]{1,36}):(approve|reject|accept|reserve_prompt|reserve_back|reserve|decline|withdraw)$/D', $payload, $parts)) return null;
    $allowed = $parts[1] === 'approval' ? ['approve', 'reject'] : ['accept', 'reserve_prompt', 'reserve_back', 'reserve', 'decline', 'withdraw'];
    if (!in_array($parts[4], $allowed, true)) return null;
    return ['kind' => $parts[1], 'id' => $parts[2], 'notificationId' => $parts[3], 'action' => $parts[4]];
}

/** Вызывается под command_mutex. Выключенная доставка не отзывает привязку. */
function max_action_context(PDO $db, string $sender, array $payload): ?array
{
    $user = row($db, 'SELECT u.* FROM max_links l JOIN users u ON u.id = l.user_id WHERE l.max_user_id = ? AND u.active = 1', [$sender]);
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

/** Общий результат без чужих ответов, причин отказов и текста исключений. */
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

/** Отдельный лимит не затрагивает /off и /unlink из обычного меню. */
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

/** Транзакция завершается до обращения к MAX. Без PHP-сессии и nested command(). */
function max_process_callback(PDO $db, #[SensitiveParameter] array $update, ?MaxTransport $client = null): bool
{
    $callback = $update['callback'] ?? null;
    if (!is_array($callback) || !is_array($callback['user'] ?? null) || ($callback['user']['is_bot'] ?? false) !== false) return false;
    $sender = max_numeric_id($callback['user']['user_id'] ?? null);
    $callbackId = $callback['callback_id'] ?? null;
    $timestamp = $callback['timestamp'] ?? null;
    if (!$sender || !is_string($callbackId) || trim($callbackId) === '' || strlen($callbackId) > 256
        || preg_match('/[\x00-\x1F\x7F]/', $callbackId) || !is_int($timestamp) || $timestamp < 0) return false;
    $message = $update['message'] ?? null;
    if ($message !== null) {
        if (!is_array($message) || ($message['recipient']['chat_type'] ?? null) !== 'dialog' || ($message['sender']['is_bot'] ?? null) !== true) return false;
        $recipient = $message['recipient']['user_id'] ?? null;
        if ($recipient !== null && max_numeric_id($recipient) !== $sender) return false;
    }
    $originalExists = is_array($message) && is_array($message['body'] ?? null)
        && is_string($message['body']['mid'] ?? null) && $message['body']['mid'] !== '';
    $rawPayload = $callback['payload'] ?? null;
    $eventKey = hash('sha256', json_encode(['message_callback', $callbackId, $sender, $rawPayload, $timestamp], JSON_THROW_ON_ERROR));
    $replyKey = 'reply:callback:' . $eventKey;
    $outcome = max_atomic($db, function () use ($db, $sender, $rawPayload, $eventKey, $replyKey, $originalExists) {
        $duplicate = row($db, 'SELECT event_key FROM max_processed_updates WHERE event_key = ?', [$eventKey]) !== null;
        if (!$duplicate) execute_sql($db, 'INSERT INTO max_processed_updates (event_key) VALUES (?)', [$eventKey]);
        $rateAllowed = $duplicate || max_callback_rate_allowed($db, $sender);
        $payload = max_action_payload($rawPayload);
        $context = $originalExists && $payload && $rateAllowed ? max_action_context($db, $sender, $payload) : null;
        $text = !$rateAllowed ? 'Слишком много нажатий. Попробуйте позже.' : 'Действие недоступно. Проверьте привязку и откройте личный кабинет сайта.';
        $updatedMessage = null;
        if ($context) {
            $preview = $payload['kind'] === 'invitation' && $payload['action'] === 'reserve_prompt'
                && in_array('reserve', $context['service']->invitationView($context['subject'])['allowedActions'], true);
            $navigation = $payload['kind'] === 'invitation' && in_array($payload['action'], ['reserve_prompt', 'reserve_back'], true);
            if ($preview) $text = 'Основных мест сейчас нет. Вы войдёте в резерв с автоматическим переводом при освобождении места. Подтвердите выбор под сообщением.';
            elseif ($navigation && $payload['action'] === 'reserve_back' && $context['subject']['response'] === 'pending'
                && !$context['service']->eventStarted($context['service']->requestRow($context['subject']['request_id']))) $text = 'Запись в резерв не выполнена. Выберите действие под сообщением.';
            if (!$duplicate && !$navigation) {
                execute_sql($db, 'SAVEPOINT max_callback_action');
                try {
                    if ($payload['kind'] === 'approval') $context['service']->decide($payload['id'], ['decision' => $payload['action'] === 'approve' ? 'approved' : 'rejected']);
                    else $context['service']->respond($payload['id'], ['action' => $payload['action']]);
                    execute_sql($db, 'RELEASE SAVEPOINT max_callback_action');
                } catch (ApiProblem $error) {
                    execute_sql($db, 'ROLLBACK TO SAVEPOINT max_callback_action');
                    execute_sql($db, 'RELEASE SAVEPOINT max_callback_action');
                    $text = match ($error->errorCode) {
                        'CAPACITY_FULL' => 'Основных мест сейчас нет. Можно отдельно подтвердить запись в резерв.',
                        'SCHEDULE_CONFLICT', 'SCHEDULE_UNAVAILABLE' => $error->getMessage(),
                        'TIME_CONFLICT' => 'У вас уже есть участие в это время.',
                        'EVENT_STARTED' => 'Мероприятие уже началось. Запись, резерв и отмена участия доступны только до начала.',
                        'EVENT_ENDED' => 'Время мероприятия уже закончилось.',
                        default => max_action_current_text($context),
                    };
                }
            }
            if ($text === 'Действие недоступно. Проверьте привязку и откройте личный кабинет сайта.') $text = max_action_current_text($context);
            $updatedMessage = max_action_presentation($db, $payload['kind'], $payload['id'], $payload['notificationId'], $context['viewer'], $preview);
            $updatedMessage['text'] = mb_substr($text . "\n\n" . $updatedMessage['text'], 0, 4000);
        }
        // За время отложенной доставки ответ мог измениться. Fallback подтверждает
        // только получение нажатия; актуальный результат показывается в ACK.
        $fallbackText = $context !== null
            ? 'Нажатие получено. Если карточка не обновилась, нажмите кнопку ещё раз — бот проверит актуальное состояние.'
            : $text;
        $reply = row($db, 'SELECT id, state FROM max_outbox WHERE event_key = ?', [$replyKey]);
        if (!$reply) {
            max_queue_reply($db, $sender, $fallbackText, 'callback:' . $eventKey, false, 30, $context !== null && !$duplicate);
            $reply = row($db, 'SELECT id, state FROM max_outbox WHERE event_key = ?', [$replyKey]);
        } elseif ($reply['state'] === 'pending') {
            execute_sql($db, "UPDATE max_outbox SET state = 'pending', text = ?, available_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 SECOND) WHERE id = ?", [$fallbackText, $reply['id']]);
        }
        return ['processed' => !$duplicate, 'text' => $text, 'message' => $updatedMessage, 'replyId' => $reply['id'] ?? null];
    });
    if ($client !== null && !$db->inTransaction()) {
        try {
            $body = ['notification' => $outcome['text']];
            if ($outcome['message'] !== null) $body['message'] = $outcome['message'];
            $answer = $client->request('POST', '/answers', ['callback_id' => $callbackId], $body, 10);
            if (($answer['success'] ?? null) === false) throw new MaxApiException(200, 'CALLBACK_REJECTED');
            if ($outcome['replyId'] !== null) execute_sql($db, "UPDATE max_outbox SET state = 'cancelled' WHERE id = ? AND state = 'pending'", [$outcome['replyId']]);
        } catch (Throwable) {
            // ACK не откатывает принятое решение и не запускает его повторно.
            // Pending fallback доставит обычный worker, без сырых ошибок API.
        }
    }
    return $outcome['processed'];
}
