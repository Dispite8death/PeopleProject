<?php
declare(strict_types=1);

/** Привязки MAX, команды пользователя и ответы бота. Внутренний модуль «commands»; загружается фасадом ../max-link.php. */

/**
 * Маршрутизирует команды личного диалога: привязка, каналы, статус и подтверждение удаления.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $sender Десятичный внешний MAX user_id, проверенный max_numeric_id().
 * @param string $text Человеческий текст события/ответа; не пароль и не секрет авторизации.
 * @param ?array $link Текущая строка MAX-привязки либо null, если профиля по отправителю нет.
 * @param ?array $confirmation Одноразовое подтверждение удаления: user_id и expires_at либо null.
 * @return array{0:string,1:bool} Текст ответа и признак показать подтверждение удаления.
 */
function max_command_reply(PDO $db, string $sender, string $text, ?array $link, ?array $confirmation): array
{
    $command = mb_strtolower($text);
    if (preg_match('/^[0-9]{12}$/D', $text)) return [max_link_from_code($db, $sender, $text), false];
    if (in_array($command, ['/off', '/stop', 'отключить', 'отключить уведомления'], true)) return [max_command_off($db, $link), false];
    if ($command === '/unlink') return [max_command_unlink($db, $link), false];
    if ($command === 'удалить привязку') return max_command_unlink_prompt($db, $sender, $link);
    if ($command === 'да, удалить привязку') return [max_command_confirm_unlink($db, $link, $confirmation), false];
    if ($command === 'отмена') return ['Удаление привязки отменено.', false];
    if (in_array($command, ['/on', 'включить уведомления'], true)) {
        if ($link) max_update_preferences($db, $link['user_id'], ['enabled' => true]);
        return [$link ? 'Личные уведомления включены в MAX вместо электронной почты. Отключить их можно кнопкой под сообщением.' : 'Сначала получите код привязки в личном кабинете сайта и отправьте его сюда.', false];
    }
    if (in_array($command, ['/status', 'состояние'], true)) {
        $reply = !$link ? 'Профиль не привязан.' : (notification_channel($db, $link['user_id']) === 'max' && (bool)$link['enabled'] ? 'Профиль привязан, уведомления включены в MAX.' : (notification_channel($db, $link['user_id']) === 'email' ? 'Профиль привязан; уведомления направляются по email, выбранному на сайте.' : 'Профиль привязан, внешние уведомления отключены. История доступна на сайте.'));
        return [$reply, false];
    }
    return ['Делодруг помогает следить за приглашениями и мероприятиями. Для привязки войдите на сайт, откройте профиль и получите код. Отправьте сюда только этот код. На приглашения и согласования можно отвечать кнопками в уведомлениях. Пароль от сайта не присылайте.', false];
}

/**
 * Отключает MAX-уведомления и объясняет, сохранён ли отдельно выбранный email-канал.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param ?array $link Текущая строка MAX-привязки либо null, если профиля по отправителю нет.
 * @return string Проверенная строка результата, описанного в назначении функции.
 */
function max_command_off(PDO $db, ?array $link): string
{
    if (!$link) return 'Профиль не привязан, уведомления в MAX не отправляются.';
    max_update_preferences($db, $link['user_id'], ['enabled' => false]);
    return notification_channel($db, $link['user_id']) === 'email'
        ? 'Уведомления в MAX отключены. В профиле сайта выбран email; его можно отключить там же.'
        : 'Уведомления отключены. История остаётся на сайте. Включить MAX снова можно кнопкой под сообщением.';
}

/**
 * Удаляет привязку по явной команде, сохраняя независимо выбранный email, если он был включён.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param ?array $link Текущая строка MAX-привязки либо null, если профиля по отправителю нет.
 * @return string Проверенная строка результата, описанного в назначении функции.
 */
function max_command_unlink(PDO $db, ?array $link): string
{
    if ($link) max_unlink($db, $link['user_id']);
    return $link && notification_channel($db, $link['user_id']) === 'email'
        ? 'Привязка удалена. Выбранные уведомления по почте сохраняются; управлять ими можно в профиле сайта.'
        : 'Привязка удалена. Уведомления остаются на сайте. Почту или новую привязку MAX можно включить в профиле.';
}

/**
 * Создаёт двухминутное одноразовое подтверждение удаления привязки и объясняет последствия.
 *
 * Изменяет: max_bot_confirmations.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $sender Десятичный внешний MAX user_id, проверенный max_numeric_id().
 * @param ?array $link Текущая строка MAX-привязки либо null, если профиля по отправителю нет.
 * @return array{0:string,1:bool} Текст ответа и признак показать подтверждение удаления.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function max_command_unlink_prompt(PDO $db, string $sender, ?array $link): array
{
    if (!$link) return ['Профиль не привязан. Для подключения получите код в личном кабинете сайта.', false];
    execute_sql($db, 'INSERT INTO max_bot_confirmations (max_user_id, user_id, expires_at) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 MINUTE))', [$sender, $link['user_id']]);
    $delivery = notification_channel($db, $link['user_id']) === 'email' ? 'Выбранная доставка по почте сохранится. ' : 'Почта автоматически не включится. ';
    return ['Удалить привязку профиля к MAX? Доставка в мессенджер остановится. ' . $delivery . 'Подтвердите удаление в течение двух минут или нажмите «Отмена».', true];
}

/**
 * Проверяет владельца и срок подтверждения перед окончательным удалением MAX-привязки.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param ?array $link Текущая строка MAX-привязки либо null, если профиля по отправителю нет.
 * @param ?array $confirmation Одноразовое подтверждение удаления: user_id и expires_at либо null.
 * @return string Проверенная строка результата, описанного в назначении функции.
 */
function max_command_confirm_unlink(PDO $db, ?array $link, ?array $confirmation): string
{
    if (!$link || !$confirmation || $confirmation['user_id'] !== $link['user_id'] || strtotime($confirmation['expires_at'] . ' UTC') <= time()) return 'Подтверждение уже недействительно. Если хотите удалить привязку, нажмите «Удалить привязку» ещё раз.';
    max_unlink($db, $link['user_id']);
    return notification_channel($db, $link['user_id']) === 'email'
        ? 'Привязка удалена. Выбранные уведомления по почте сохраняются; управлять ими можно в профиле сайта.'
        : 'Привязка удалена. Уведомления остаются на сайте. Почту или новую привязку MAX можно включить в профиле.';
}
