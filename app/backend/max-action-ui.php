<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';

/** Internal context is stored with the outbox, never inferred from Russian text. */
function max_ui_action_context(?array $context): ?array
{
    if ($context === null || !in_array($context['kind'] ?? null, ['approval', 'invitation'], true)
        || !is_string($context['id'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{1,36}$/D', $context['id'])) return null;
    return ['kind' => $context['kind'], 'id' => $context['id']];
}

function max_ui_text(mixed $value, int $limit, bool $singleLine = true): string
{
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) return '';
    $value = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', '', $value) ?? '';
    if ($singleLine) $value = preg_replace('/\s+/u', ' ', $value) ?? '';
    $value = trim($value);
    return mb_strlen($value) > $limit ? mb_substr($value, 0, $limit - 1) . '…' : $value;
}

/** Only a configured HTTPS address: no Host header, credentials, query or tokens. */
function max_ui_site_url(): ?string
{
    $config = app_config();
    foreach ([$config['publicUrl'] ?? null, $config['appUrl'] ?? null] as $value) {
        if (!is_string($value) || strlen($value) > 2048 || preg_match('/[\x00-\x20\x7f]/', $value) || filter_var($value, FILTER_VALIDATE_URL) === false) continue;
        $parts = parse_url($value);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) continue;
        return $value;
    }
    return null;
}

function max_ui_keyboard(array $buttons = []): array
{
    $url = max_ui_site_url();
    if ($url !== null) $buttons[] = [['type' => 'link', 'text' => 'Открыть сайт', 'url' => $url]];
    return $buttons ? [['type' => 'inline_keyboard', 'payload' => ['buttons' => $buttons]]] : [];
}

function max_ui_unavailable(): array
{
    return ['text' => 'Это уведомление больше не требует вашего ответа. Актуальная информация доступна в личном кабинете.', 'attachments' => max_ui_keyboard()];
}

/** Returns null for old attachment arrays or an invalid/unrecognised envelope. */
function max_ui_envelope_context(mixed $value): ?array
{
    return is_array($value) && !array_is_list($value) && ($value['version'] ?? null) === 1
        && is_array($value['action'] ?? null) ? max_ui_action_context($value['action']) : null;
}

/** Caller holds command_mutex. No session: viewer belongs to the current MAX binding. */
function max_action_presentation(PDO $db, string $kind, string $subjectId, string $notificationId, array $viewer, bool $reserveConfirmation = false): array
{
    $context = max_ui_action_context(['kind' => $kind, 'id' => $subjectId]);
    if ($context === null || !preg_match('/^[A-Za-z0-9_-]{1,36}$/D', $notificationId)
        || !is_string($viewer['id'] ?? null) || !($viewer['active'] ?? false)) return max_ui_unavailable();
    $notification = row($db, 'SELECT id, user_id, request_id, event_key FROM notifications WHERE id = ? AND user_id = ?', [$notificationId, $viewer['id']]);
    if (!$notification) return max_ui_unavailable();
    $stored = row($db, 'SELECT attachments_json FROM max_outbox WHERE notification_id = ?', [$notificationId]);
    if ($stored && $stored['attachments_json'] !== null) {
        $saved = json_decode($stored['attachments_json'], true);
        if (!is_array($saved) || max_ui_envelope_context($saved) !== $context) return max_ui_unavailable();
    }
    $subject = $kind === 'approval'
        ? row($db, 'SELECT * FROM group_approvals WHERE id = ?', [$subjectId])
        : row($db, 'SELECT * FROM invitations WHERE id = ? AND user_id = ?', [$subjectId, $viewer['id']]);
    if (!$subject || $notification['request_id'] !== $subject['request_id']) return max_ui_unavailable();
    require_once __DIR__ . '/service.php';
    $service = new WorkspaceService($db, $viewer);
    $roles = is_array($viewer['roles'] ?? null) ? $viewer['roles'] : [];
    if (($kind === 'approval' && (!array_intersect(['curator', 'leader'], $roles) || $service->responsible($subject['group_id']) !== $viewer['id']))
        || ($kind === 'invitation' && !in_array('student', $roles, true))) return max_ui_unavailable();
    $view = $kind === 'approval' ? $service->approvalView($subject) : $service->invitationView($subject);
    $request = $view['request'];
    $rawRequest = $service->requestRow($subject['request_id']);
    $active = $request['lifecycle'] === 'active' && !$service->eventEnded($rawRequest);
    $started = $active && $service->eventStarted($rawRequest);
    $reserveConfirmation = $reserveConfirmation && $kind === 'invitation'
        && in_array('reserve', $view['allowedActions'], true);
    $promoted = $kind === 'invitation' && $active && !$started && $subject['response'] === 'accepted'
        && $notification['event_key'] === 'reservation-promoted:' . $subjectId;
    $heading = $kind === 'approval' ? 'Согласование рассылки' : 'Приглашение к участию';
    if ($kind === 'invitation' && $started) $heading = 'Мероприятие началось';
    elseif ($promoted) $heading = 'Место освободилось, участие подтверждено';
    elseif ($kind === 'invitation' && $active && $subject['response'] === 'reserved') $heading = 'Вы в резерве';
    $group = row($db, 'SELECT name FROM study_groups WHERE id = ?', [$subject['group_id']]);
    $zone = new DateTimeZone(schedule_settings($db)['timezone']);
    $start = (new DateTimeImmutable($request['startsAt']))->setTimezone($zone);
    $end = (new DateTimeImmutable($request['endsAt']))->setTimezone($zone);
    $when = $start->format('d.m.Y H:i') . ' — ' . $end->format($start->format('Y-m-d') === $end->format('Y-m-d') ? 'H:i' : 'd.m.Y H:i');
    $lines = [
        $heading, '',
        max_ui_text($request['title'], 160),
        'Группа: ' . (max_ui_text($group['name'] ?? '', 120) ?: 'группа не найдена'),
        'Когда: ' . $when . ' (' . $zone->getName() . ', UTC' . $start->format('P') . ')',
        'Место: ' . (max_ui_text($request['location'], 255) ?: 'уточняется'),
    ];
    if ($kind === 'invitation') {
        $lines[] = $started ? 'Подтверждено участников: ' . $request['participantCount'] . '.'
            : ($request['limit'] === null ? 'Лимит участников: без ограничения.'
                : 'Свободно мест: ' . max(0, $request['limit'] - $request['participantCount']) . ' из ' . $request['limit'] . '.');
        if (($request['reservedCount'] ?? 0) > 0) $lines[] = 'В резерве: ' . (int)$request['reservedCount'] . '.';
    }
    $description = max_ui_text($request['description'], 900, false);
    if ($description !== '') $lines[] = "\nОписание: " . $description;
    $lines[] = '';
    if ($request['lifecycle'] === 'cancelled') $lines[] = 'Мероприятие отменено. Действия недоступны.';
    elseif ($request['lifecycle'] === 'completed') $lines[] = 'Мероприятие завершено. Действия недоступны.';
    elseif ($service->eventEnded($rawRequest)) $lines[] = 'Время мероприятия уже истекло. Действия недоступны.';
    elseif ($kind === 'invitation' && $started) {
        $lines[] = 'Мероприятие уже началось. Запись, резерв и отмена участия закрыты.';
        $lines[] = match ($subject['response']) {
            'accepted' => 'Ваше участие подтверждено.',
            'reserved' => 'Вы остались в резерве, основное место не подтверждено. Автоматический перевод в основной состав больше не выполняется.',
            'declined' => 'Сохранён отказ от участия.',
            'withdrawn' => 'Ваше участие было отменено.',
            default => 'Вы не подтвердили участие. Можно сохранить отказ кнопкой ниже.',
        };
    }
    elseif ($kind === 'approval') {
        if ($subject['decision'] === 'pending' && isset($view['scheduleAvailability']) && $view['scheduleAvailability']['status'] !== 'free') $lines[] = max_ui_text($view['scheduleAvailability']['reason'], 400) . ' Согласие пока недоступно.';
        if ($subject['decision'] === 'pending' && $started) $lines[] = 'Мероприятие уже началось; разрешить приглашения нельзя.';
        $lines[] = match ($subject['decision']) {
            'approved' => 'Рассылка группе разрешена.',
            'rejected' => 'Рассылка группе отклонена.',
            default => 'Разрешение отправит приглашение группе. Каждый студент решит об участии самостоятельно.',
        };
    } elseif ($kind === 'invitation' && $subject['response'] === 'pending'
        && isset($view['scheduleAvailability']) && $view['scheduleAvailability']['status'] !== 'free') {
        $lines[] = max_ui_text($view['scheduleAvailability']['reason'], 400) . ' Запись пока недоступна; можно отказаться.';
    } elseif ($reserveConfirmation) {
        $lines[] = 'Основных мест сейчас нет. Вы запишетесь в резерв, а не в основной состав. '
            . 'Когда место освободится, система автоматически подтвердит ваше участие, если оно по-прежнему доступно, и пришлёт уведомление. '
            . 'Если к моменту подтверждения место уже свободно, участие может подтвердиться сразу. Записаться в резерв?';
    } else {
        $lines[] = match ($subject['response']) {
            'accepted' => ($promoted ? 'Вы автоматически переведены из резерва в основной состав. ' : '')
                . 'Ваше участие подтверждено. При необходимости его можно отменить кнопкой ниже.',
            'reserved' => 'Основное место пока не подтверждено. Вы в резерве.'
                . (is_int($view['reservationPosition'] ?? null) ? ' Ваша позиция в очереди: ' . $view['reservationPosition'] . '.' : '')
                . ' При освобождении места система автоматически подтвердит участие. Из резерва можно выйти кнопкой ниже.',
            'declined' => 'Сохранён отказ от участия. Повторно записаться на эту заявку нельзя.',
            'withdrawn' => 'Ваше участие отменено. Повторно записаться на эту заявку нельзя.',
            default => $request['recruitment'] === 'full' ? 'Основных мест сейчас нет. Можно отдельно подтвердить запись в резерв или отказаться.'
                : 'Нажмите «Участвую», чтобы подтвердить своё участие, или «Отказаться».',
        };
    }
    $labels = $kind === 'approval' ? ['approve' => 'Разрешить', 'reject' => 'Отклонить']
        : ['accept' => 'Участвую', 'reserve' => 'Встать в резерв', 'decline' => 'Отказаться',
            'withdraw' => $subject['response'] === 'reserved' ? 'Выйти из резерва' : 'Отменить участие'];
    $buttons = [];
    if ($reserveConfirmation) {
        foreach (['reserve' => 'Подтвердить резерв', 'reserve_back' => 'Назад'] as $action => $label) {
            $buttons[] = ['type' => 'callback', 'text' => $label, 'payload' => 'pp1:invitation:' . $subjectId . ':' . $notificationId . ':' . $action];
        }
    } else {
        foreach ($labels as $action => $label) {
            if (in_array($action, $view['allowedActions'], true)) {
                $payloadAction = $action === 'reserve' ? 'reserve_prompt' : $action;
                $buttons[] = ['type' => 'callback', 'text' => $label, 'payload' => 'pp1:' . $kind . ':' . $subjectId . ':' . $notificationId . ':' . $payloadAction];
            }
        }
    }
    return ['text' => implode("\n", $lines), 'attachments' => max_ui_keyboard($buttons ? [$buttons] : [])];
}

/** Current message for callback ACK or delivery. Optional context is used before the initial outbox INSERT. */
function max_notification_message(PDO $db, array $notification, string $maxUserId, ?array $actionContext = null): array
{
    $user = row($db, 'SELECT u.id, u.name, u.email, u.active FROM users u JOIN max_links l ON l.user_id = u.id WHERE l.max_user_id = ? AND u.active = 1', [$maxUserId]);
    if (!$user || $user['id'] !== ($notification['user_id'] ?? null)) return max_ui_unavailable();
    if ($actionContext === null) {
        $outbox = row($db, 'SELECT attachments_json FROM max_outbox WHERE notification_id = ?', [$notification['id']]);
        if ($outbox && $outbox['attachments_json'] !== null) {
            $actionContext = max_ui_envelope_context(json_decode($outbox['attachments_json'], true));
        }
    }
    $context = max_ui_action_context($actionContext);
    if ($context !== null) return max_action_presentation($db, $context['kind'], $context['id'], $notification['id'], user_view($db, $user));
    return ['text' => max_ui_text($notification['title'] ?? '', 160) . "\n" . max_ui_text($notification['text'] ?? '', 3000, false),
        'attachments' => function_exists('max_reply_keyboard') ? max_reply_keyboard($db, $maxUserId) : max_ui_keyboard()];
}
