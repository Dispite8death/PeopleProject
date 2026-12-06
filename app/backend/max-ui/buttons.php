<?php
declare(strict_types=1);

/** Карточки и кнопки MAX без доверия сохранённой клавиатуре. Внутренний модуль «buttons»; загружается фасадом ../max-action-ui.php. */

/**
 * Формулирует состояние ответа студента: принятие, резерв, отказ или выход, без обещания подтверждённого места запасному.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $context Доверенный контекст представления: kind, subject, service, view, request, rawRequest и текущие признаки состояния.
 * @return string Проверенная строка результата, описанного в назначении функции.
 */
function max_presentation_response(array $context): string
{
    ['subject' => $subject, 'view' => $view, 'request' => $request] = $context;
    return match ($subject['response']) {
        'accepted' => ($context['promoted'] ? 'Вы автоматически переведены из резерва в основной состав. ' : '') . 'Ваше участие подтверждено. При необходимости его можно отменить кнопкой ниже.',
        'reserved' => 'Основное место пока не подтверждено. Вы в резерве.' . (is_int($view['reservationPosition'] ?? null) ? ' Ваша позиция в очереди: ' . $view['reservationPosition'] . '.' : '') . ' При освобождении места система автоматически подтвердит участие. Из резерва можно выйти кнопкой ниже.',
        'declined' => 'Сохранён отказ от участия. Повторно записаться на эту заявку нельзя.',
        'withdrawn' => 'Ваше участие отменено. Повторно записаться на эту заявку нельзя.',
        default => $request['recruitment'] === 'full' ? 'Основных мест сейчас нет. Можно отдельно подтвердить запись в резерв или отказаться.' : 'Нажмите «Участвую», чтобы подтвердить своё участие, или «Отказаться».',
    };
}

/**
 * Показывает только действия, заново разрешённые сервисом; резерв требует отдельного подтверждения.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $context Доверенный контекст представления: kind, subject, service, view, request, rawRequest и текущие признаки состояния.
 * @param string $notificationId Идентификатор уведомления, принадлежащего проверенному получателю.
 * @return list<array> Callback-кнопки type/text/payload, только из разрешённых view.allowedActions.
 */
function max_presentation_buttons(array $context, string $notificationId): array
{
    ['kind' => $kind, 'subject' => $subject, 'view' => $view] = $context;
    $labels = $kind === 'approval' ? ['approve' => 'Разрешить', 'reject' => 'Отклонить'] : ['accept' => 'Участвую', 'reserve' => 'Встать в резерв', 'decline' => 'Отказаться', 'withdraw' => $subject['response'] === 'reserved' ? 'Выйти из резерва' : 'Отменить участие'];
    $buttons = [];
    if ($context['reserveConfirmation']) {
        foreach (['reserve' => 'Подтвердить резерв', 'reserve_back' => 'Назад'] as $action => $label) $buttons[] = ['type' => 'callback', 'text' => $label, 'payload' => 'pp1:invitation:' . $subject['id'] . ':' . $notificationId . ':' . $action];
    } else {
        foreach ($labels as $action => $label) {
            if (in_array($action, $view['allowedActions'], true)) $buttons[] = ['type' => 'callback', 'text' => $label, 'payload' => 'pp1:' . $kind . ':' . $subject['id'] . ':' . $notificationId . ':' . ($action === 'reserve' ? 'reserve_prompt' : $action)];
        }
    }
    return $buttons;
}
