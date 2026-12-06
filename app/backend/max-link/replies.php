<?php
declare(strict_types=1);

/** Привязки MAX, команды пользователя и ответы бота. Внутренний модуль «replies»; загружается фасадом ../max-link.php. */

/**
 * Строит меню личного диалога по актуальной привязке; отдельно показывает подтверждение удаления.
 *
 * Читает: max_links, users.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $recipient Получатель письма: name и email; перед отправкой принадлежность сверяется с БД.
 * @param bool $confirmUnlink Показать отдельные кнопки подтверждения удаления привязки.
 * @return array Вложения inline_keyboard с разрешёнными кнопками меню и отдельным подтверждением отвязки.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_reply_keyboard(PDO $db, string $recipient, bool $confirmUnlink = false): array
{
    if ($confirmUnlink) {
        $labels = ['Да, удалить привязку', 'Отмена'];
    } else {
        $link = row($db, 'SELECT l.enabled FROM max_links l JOIN users u ON u.id = l.user_id WHERE l.max_user_id = ? AND u.active = 1 AND u.directory_enabled = 1', [$recipient]);
        $labels = ['Состояние'];
        if ($link) {
            $labels[] = (bool)$link['enabled'] ? 'Отключить уведомления' : 'Включить уведомления';
            $labels[] = 'Удалить привязку';
        }
    }
    return [[
        'type' => 'inline_keyboard',
        'payload' => ['buttons' => array_map(fn(string $label) => [['type' => 'message', 'text' => $label]], $labels)],
    ]];
}

/**
 * Идемпотентно ставит служебный ответ бота в очередь без создания подписного доменного уведомления.
 *
 * Читает: max_rate_limits. Изменяет: max_outbox, max_rate_limits.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $recipient Получатель письма: name и email; перед отправкой принадлежность сверяется с БД.
 * @param string $text Человеческий текст события/ответа; не пароль и не секрет авторизации.
 * @param string $eventKey Устойчивый ключ доменного события для дедупликации и проверки политики.
 * @param bool $confirmUnlink Показать отдельные кнопки подтверждения удаления привязки.
 * @param int $delaySeconds Задержка служебного fallback-ответа в секундах.
 * @param bool $guaranteed Сохранить резервный ответ для реально принятого бизнес-действия.
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_queue_reply(PDO $db, string $recipient, string $text, string $eventKey, bool $confirmUnlink = false, int $delaySeconds = 0, bool $guaranteed = false): void
{
    // Обработка /off и /unlink выполняется раньше: лимит подавляет только ответ,
    // но никогда не мешает отзыву согласия. Отдельный bucket не сбрасывает лимит кодов.
    $bucket = hash('sha256', 'reply:' . $recipient);
    execute_sql($db, 'INSERT IGNORE INTO max_rate_limits (bucket, attempts, window_started) VALUES (?, 0, ?)', [$bucket, time()]);
    $rate = row($db, 'SELECT attempts, window_started FROM max_rate_limits WHERE bucket = ?', [$bucket]);
    if (time() - (int)$rate['window_started'] >= 60) {
        execute_sql($db, 'UPDATE max_rate_limits SET attempts = 0, window_started = ? WHERE bucket = ?', [time(), $bucket]);
        $rate['attempts'] = 0;
    }
    if ((int)$rate['attempts'] >= 10 && !$guaranteed) return;
    execute_sql($db, 'UPDATE max_rate_limits SET attempts = attempts + 1 WHERE bucket = ?', [$bucket]);
    $attachments = json_encode(max_reply_keyboard($db, $recipient, $confirmUnlink), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    execute_sql($db, 'INSERT INTO max_outbox (id, event_key, max_user_id, text, attachments_json, available_at) VALUES (?, ?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND))', [new_id(), 'reply:' . $eventKey, $recipient, $text, $attachments, max(0, min(60, $delaySeconds))]);
}
