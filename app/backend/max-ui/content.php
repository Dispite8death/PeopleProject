<?php
declare(strict_types=1);

/** Карточки и кнопки MAX без доверия сохранённой клавиатуре. Внутренний модуль «content»; загружается фасадом ../max-action-ui.php. */

/**
 * Формирует заголовок карточки, группу, место, локальное время и текущую ёмкость набора.
 *
 * Читает: study_groups.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $context Доверенный контекст представления: kind, subject, service, view, request, rawRequest и текущие признаки состояния.
 * @return list<string> Строки шапки сообщения: тип, название, группа, время, место и число мест.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_presentation_header(PDO $db, array $context): array
{
    ['kind' => $kind, 'subject' => $subject, 'request' => $request, 'started' => $started] = $context;
    $heading = $kind === 'approval' ? 'Согласование рассылки' : 'Приглашение к участию';
    if ($kind === 'invitation' && $started) $heading = 'Мероприятие началось';
    elseif ($context['promoted']) $heading = 'Место освободилось, участие подтверждено';
    elseif ($kind === 'invitation' && $context['active'] && $subject['response'] === 'reserved') $heading = 'Вы в резерве';
    $group = row($db, 'SELECT name FROM study_groups WHERE id = ?', [$subject['group_id']]);
    $zone = new DateTimeZone(schedule_settings($db)['timezone']);
    $start = (new DateTimeImmutable($request['startsAt']))->setTimezone($zone);
    $end = (new DateTimeImmutable($request['endsAt']))->setTimezone($zone);
    $when = $start->format('d.m.Y H:i') . ' — ' . $end->format($start->format('Y-m-d') === $end->format('Y-m-d') ? 'H:i' : 'd.m.Y H:i');
    $lines = [$heading, '', max_ui_text($request['title'], 160),
        'Группа: ' . (max_ui_text($group['name'] ?? '', 120) ?: 'группа не найдена'),
        'Когда: ' . $when . ' (' . $zone->getName() . ', UTC' . $start->format('P') . ')',
        'Место: ' . (max_ui_text($request['location'], 255) ?: 'уточняется')];
    if ($kind === 'invitation') {
        $lines[] = $started ? 'Подтверждено участников: ' . $request['participantCount'] . '.' : ($request['limit'] === null ? 'Лимит участников: без ограничения.' : 'Свободно мест: ' . max(0, $request['limit'] - $request['participantCount']) . ' из ' . $request['limit'] . '.');
        if (($request['reservedCount'] ?? 0) > 0) $lines[] = 'В резерве: ' . (int)$request['reservedCount'] . '.';
    }
    return $lines;
}

/**
 * Объясняет закрытие, начало, решение группы и доступность участия перед выводом кнопок.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $context Доверенный контекст представления: kind, subject, service, view, request, rawRequest и текущие признаки состояния.
 * @return list<string> Человеческие строки актуального состояния и ограничений действия.
 */
function max_presentation_status(array $context): array
{
    ['kind' => $kind, 'subject' => $subject, 'request' => $request, 'view' => $view, 'started' => $started] = $context;
    if ($request['lifecycle'] === 'cancelled') return ['Мероприятие отменено. Действия недоступны.'];
    if ($request['lifecycle'] === 'completed') return ['Мероприятие завершено. Действия недоступны.'];
    if ($context['service']->eventEnded($context['rawRequest'])) return ['Время мероприятия уже истекло. Действия недоступны.'];
    if ($kind === 'invitation' && $started) return ['Мероприятие уже началось. Запись, резерв и отмена участия закрыты.', match ($subject['response']) {
        'accepted' => 'Ваше участие подтверждено.',
        'reserved' => 'Вы остались в резерве, основное место не подтверждено. Автоматический перевод в основной состав больше не выполняется.',
        'declined' => 'Сохранён отказ от участия.', 'withdrawn' => 'Ваше участие было отменено.',
        default => 'Вы не подтвердили участие. Можно сохранить отказ кнопкой ниже.',
    }];
    if ($kind === 'approval') {
        $lines = [];
        if ($subject['decision'] === 'pending' && isset($view['scheduleAvailability']) && $view['scheduleAvailability']['status'] !== 'free') $lines[] = max_ui_text($view['scheduleAvailability']['reason'], 400) . ' Согласие пока недоступно.';
        if ($subject['decision'] === 'pending' && $started) $lines[] = 'Мероприятие уже началось; разрешить приглашения нельзя.';
        $lines[] = match ($subject['decision']) {
            'approved' => 'Рассылка группе разрешена.', 'rejected' => 'Рассылка группе отклонена.',
            default => 'Разрешение отправит приглашение группе. Каждый студент решит об участии самостоятельно.',
        };
        return $lines;
    }
    if ($subject['response'] === 'pending' && isset($view['scheduleAvailability']) && $view['scheduleAvailability']['status'] !== 'free') return [max_ui_text($view['scheduleAvailability']['reason'], 400) . ' Запись пока недоступна; можно отказаться.'];
    if ($context['reserveConfirmation']) return ['Основных мест сейчас нет. Вы запишетесь в резерв, а не в основной состав. Когда место освободится, система автоматически подтвердит ваше участие, если оно по-прежнему доступно, и пришлёт уведомление. Если к моменту подтверждения место уже свободно, участие может подтвердиться сразу. Записаться в резерв?'];
    return [max_presentation_response($context)];
}
