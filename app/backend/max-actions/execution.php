<?php
declare(strict_types=1);

/** Проверка и выполнение действий по callback MAX. Внутренний модуль «execution»; загружается фасадом ../max-actions.php. */

/**
 * Различает навигацию по резерву и изменение ответа, затем строит актуальную карточку с результатом.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $payload Версионированные данные кнопки; идентификаторы не заменяют проверку полномочий.
 * @param array $context Доверенный контекст действия: service, viewer и принадлежащая ему subject; получен после проверки MAX-привязки.
 * @param bool $duplicate Событие уже учтено: бизнес-действие не выполняется повторно.
 * @param string $text Человеческий текст события/ответа; не пароль и не секрет авторизации.
 * @return array{0:string,1:array} Текст ACK и обновлённая карточка сообщения.
 */
function max_callback_context_outcome(PDO $db, array $payload, array $context, bool $duplicate, string $text): array
{
    $preview = $payload['kind'] === 'invitation' && $payload['action'] === 'reserve_prompt' && in_array('reserve', $context['service']->invitationView($context['subject'])['allowedActions'], true);
    $navigation = $payload['kind'] === 'invitation' && in_array($payload['action'], ['reserve_prompt', 'reserve_back'], true);
    if ($preview) $text = 'Основных мест сейчас нет. Вы войдёте в резерв с автоматическим переводом при освобождении места. Подтвердите выбор под сообщением.';
    elseif ($navigation && $payload['action'] === 'reserve_back' && $context['subject']['response'] === 'pending' && !$context['service']->eventStarted($context['service']->requestRow($context['subject']['request_id']))) $text = 'Запись в резерв не выполнена. Выберите действие под сообщением.';
    if (!$duplicate && !$navigation) {
        $errorText = max_callback_execute($db, $payload, $context);
        if ($errorText !== null) $text = $errorText;
    }
    if ($text === 'Действие недоступно. Проверьте привязку и откройте личный кабинет сайта.') $text = max_action_current_text($context);
    $message = max_action_presentation($db, $payload['kind'], $payload['id'], $payload['notificationId'], $context['viewer'], $preview);
    $message['text'] = mb_substr($text . "\n\n" . $message['text'], 0, 4000);
    return [$text, $message];
}

/**
 * Выполняет решение по кнопке внутри SAVEPOINT; прикладная ошибка откатывает только действие, а не обработку callback.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $payload Версионированные данные кнопки; идентификаторы не заменяют проверку полномочий.
 * @param array $context Доверенный контекст действия: service, viewer и принадлежащая ему subject; получен после проверки MAX-привязки.
 * @return ?string Строка результата либо null, если применимого значения нет.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_callback_execute(PDO $db, array $payload, array $context): ?string
{
    execute_sql($db, 'SAVEPOINT max_callback_action');
    try {
        if ($payload['kind'] === 'approval') $context['service']->decide($payload['id'], ['decision' => $payload['action'] === 'approve' ? 'approved' : 'rejected']);
        else $context['service']->respond($payload['id'], ['action' => $payload['action']]);
        execute_sql($db, 'RELEASE SAVEPOINT max_callback_action');
        return null;
    } catch (ApiProblem $error) {
        execute_sql($db, 'ROLLBACK TO SAVEPOINT max_callback_action');
        execute_sql($db, 'RELEASE SAVEPOINT max_callback_action');
        return match ($error->errorCode) {
            'CAPACITY_FULL' => 'Основных мест сейчас нет. Можно отдельно подтвердить запись в резерв.',
            'SCHEDULE_CONFLICT', 'SCHEDULE_UNAVAILABLE' => $error->getMessage(),
            'TIME_CONFLICT' => 'У вас уже есть участие в это время.',
            'EVENT_STARTED' => 'Мероприятие уже началось. Запись, резерв и отмена участия доступны только до начала.',
            'EVENT_ENDED' => 'Время мероприятия уже закончилось.',
            default => max_action_current_text($context),
        };
    }
}

/**
 * Отправляет ACK MAX вне транзакции и отменяет fallback только после подтверждённого ответа API.
 *
 * Изменяет: max_outbox. Может выполнить внешний сетевой запрос с ограничением времени.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param MaxTransport $client Транспорт API MAX; null оставляет ACK обычному доставщику очереди.
 * @param string $callbackId Проверенный идентификатор нажатия для отдельного ACK API MAX.
 * @param array $outcome Результат обработки callback: processed, text, message и replyId.
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 * @throws PDOException Не удалось прочитать или изменить БД.
 * @throws MaxApiException Операция не может быть выполнена по проверенному внутреннему контракту.
 */
function max_callback_answer(PDO $db, MaxTransport $client, string $callbackId, array $outcome): void
{
    try {
        $body = ['notification' => $outcome['text']];
        if ($outcome['message'] !== null) $body['message'] = $outcome['message'];
        $answer = $client->request('POST', '/answers', ['callback_id' => $callbackId], $body, 10);
        if (($answer['success'] ?? null) === false) throw new MaxApiException(200, 'CALLBACK_REJECTED');
        if ($outcome['replyId'] !== null) execute_sql($db, "UPDATE max_outbox SET state = 'cancelled' WHERE id = ? AND state = 'pending'", [$outcome['replyId']]);
    } catch (Throwable) {
        // ACK не отменяет уже принятое решение. Ожидающий fallback остаётся worker-у.
    }
}
