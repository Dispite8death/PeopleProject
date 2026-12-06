<?php
declare(strict_types=1);

/** Карточки и кнопки MAX без доверия сохранённой клавиатуре. Внутренний модуль «presentation»; загружается фасадом ../max-action-ui.php. */

/**
 * Собирает полную актуальную карточку согласования либо приглашения после проверки владельца уведомления.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $kind Вид предмета кнопки: approval или invitation.
 * @param string $subjectId Идентификатор строки group_approvals либо invitations в зависимости от kind.
 * @param string $notificationId Идентификатор уведомления, принадлежащего проверенному получателю.
 * @param array $viewer Проверенная учётка: id, name, email, roles, groupId и active; роли не берутся из тела запроса.
 * @param bool $reserveConfirmation Показать отдельное подтверждение резерва, если это действие ещё разрешено.
 * @return array{text:string,attachments:array} Текст карточки и разрешённая клавиатура MAX.
 */
function max_action_presentation(PDO $db, string $kind, string $subjectId, string $notificationId, array $viewer, bool $reserveConfirmation = false): array
{
    $context = max_presentation_context($db, $kind, $subjectId, $notificationId, $viewer, $reserveConfirmation);
    if ($context === null) return max_ui_unavailable();
    $lines = max_presentation_header($db, $context);
    $description = max_ui_text($context['request']['description'], 900, false);
    if ($description !== '') $lines[] = "\nОписание: " . $description;
    $lines[] = '';
    $lines = array_merge($lines, max_presentation_status($context));
    $buttons = max_presentation_buttons($context, $notificationId);
    return ['text' => implode("\n", $lines), 'attachments' => max_ui_keyboard($buttons ? [$buttons] : [])];
}

/**
 * Дополняет уведомление разрешённой карточкой действия либо безопасной ссылкой на сайт без чужих данных.
 *
 * Читает: max_links, max_outbox, users.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $notification Запись личного уведомления: id, user_id, request_id, event_key, title и text.
 * @param string $maxUserId Канонический внешний MAX user_id; не внутренний идентификатор users.
 * @param ?array $actionContext Проверяемый конверт кнопки kind/id; null означает обычное уведомление без действия.
 * @return array{text:string,attachments:array} Сообщение с актуальной карточкой либо безопасным переходом на сайт.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_notification_message(PDO $db, array $notification, string $maxUserId, ?array $actionContext = null): array
{
    $user = row($db, 'SELECT u.id, u.name, u.email, u.active FROM users u JOIN max_links l ON l.user_id = u.id WHERE l.max_user_id = ? AND u.active = 1 AND u.directory_enabled = 1', [$maxUserId]);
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

/**
 * Проверяет сохранённый конверт кнопок, уведомление, роль и владельца; готовит доверенный контекст для представления.
 *
 * Читает: group_approvals, invitations, max_outbox, notifications.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $kind Вид предмета кнопки: approval или invitation.
 * @param string $subjectId Идентификатор строки group_approvals либо invitations в зависимости от kind.
 * @param string $notificationId Идентификатор уведомления, принадлежащего проверенному получателю.
 * @param array $viewer Проверенная учётка: id, name, email, roles, groupId и active; роли не берутся из тела запроса.
 * @param bool $reserveConfirmation Показать отдельное подтверждение резерва, если это действие ещё разрешено.
 * @return array|null kind/subject/service/view/request/rawRequest/active/started/reserveConfirmation/promoted либо null.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_presentation_context(PDO $db, string $kind, string $subjectId, string $notificationId, array $viewer, bool $reserveConfirmation): ?array
{
    $action = max_ui_action_context(['kind' => $kind, 'id' => $subjectId]);
    if ($action === null || !preg_match('/^[A-Za-z0-9_-]{1,36}$/D', $notificationId)
        || !is_string($viewer['id'] ?? null) || !($viewer['active'] ?? false)) return null;
    $notification = row($db, 'SELECT id, user_id, request_id, event_key FROM notifications WHERE id = ? AND user_id = ?', [$notificationId, $viewer['id']]);
    if (!$notification) return null;
    $stored = row($db, 'SELECT attachments_json FROM max_outbox WHERE notification_id = ?', [$notificationId]);
    if ($stored && $stored['attachments_json'] !== null) {
        $saved = json_decode($stored['attachments_json'], true);
        if (!is_array($saved) || max_ui_envelope_context($saved) !== $action) return null;
    }
    $subject = $kind === 'approval' ? row($db, 'SELECT * FROM group_approvals WHERE id = ?', [$subjectId])
        : row($db, 'SELECT * FROM invitations WHERE id = ? AND user_id = ?', [$subjectId, $viewer['id']]);
    if (!$subject || $notification['request_id'] !== $subject['request_id']) return null;
    require_once dirname(__DIR__) . '/service.php';
    $service = new WorkspaceService($db, $viewer);
    $roles = is_array($viewer['roles'] ?? null) ? $viewer['roles'] : [];
    if (($kind === 'approval' && (!array_intersect(['curator', 'leader'], $roles) || $service->responsible($subject['group_id']) !== $viewer['id']))
        || ($kind === 'invitation' && !in_array('student', $roles, true))) return null;
    $view = $kind === 'approval' ? $service->approvalView($subject) : $service->invitationView($subject);
    $request = $view['request'];
    $rawRequest = $service->requestRow($subject['request_id']);
    $active = $request['lifecycle'] === 'active' && !$service->eventEnded($rawRequest);
    $started = $active && $service->eventStarted($rawRequest);
    $reserveConfirmation = $reserveConfirmation && $kind === 'invitation' && in_array('reserve', $view['allowedActions'], true);
    $promoted = $kind === 'invitation' && $active && !$started && $subject['response'] === 'accepted' && $notification['event_key'] === 'reservation-promoted:' . $subjectId;
    return compact('kind', 'subject', 'service', 'view', 'request', 'rawRequest', 'active', 'started', 'reserveConfirmation', 'promoted');
}
