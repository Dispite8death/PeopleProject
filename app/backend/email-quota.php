<?php
declare(strict_types=1);
require_once __DIR__ . '/support.php';
require_once __DIR__ . '/mail-transport.php';

/**
 * Читает явную политику: отсутствующий dailyLimit сохраняет300, null отключает ограничение.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param ?array $settings SMTP-настройки; null читает закрытый серверный конфиг. dailyLimit
 * отсутствует=300, явно null=unlimited, иначе строго int1…300; false/0/строка не отключают квоту.
 * @return array{limit:?int,unlimited:bool,windowHours:int,windowSeconds:int} Окно статистики24ч;
 * limit=null означает отсутствие квоты, а не ноль или скрытый предел300.
 * @throws InvalidArgumentException Операция не может быть выполнена по проверенному внутреннему контракту.
 */
function email_quota_policy(?array $settings = null): array
{
    $settings ??= mail_settings();
    $limit = array_key_exists('dailyLimit', $settings) ? $settings['dailyLimit'] : 300;
    if ($limit !== null && (!is_int($limit) || $limit < 1 || $limit > 300)) {
        throw new InvalidArgumentException('Почтовый лимит: null без ограничения либо целое от 1 до 300.');
    }
    return ['limit' => $limit, 'unlimited' => $limit === null, 'windowHours' => 24, 'windowSeconds' => 86400];
}

/**
 * Получает непубличный идентификатор SMTP-аккаунта из хоста и логина без включения пароля в журнал квоты.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param array $settings Проверенные настройки соответствующей подсистемы, загруженные на сервере.
 * @return string Проверенная строка результата, описанного в назначении функции.
 */
function email_quota_account_key(array $settings): string
{
    $host = strtolower(rtrim(trim((string)($settings['host'] ?? '')), '.'));
    $login = mb_strtolower(trim((string)($settings['username'] ?? '')));
    return hash('sha256', $host . "\0" . $login);
}

/**
 * Преобразует nullable UTC-время из MariaDB в ISO 8601 для административного интерфейса.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param ?string $value Значение до проверки; не приводится молча к требуемому типу.
 * @return ?string Строка результата либо null, если применимого значения нет.
 */
function email_quota_iso(?string $value): ?string
{
    if ($value === null) return null;
    // Миллисекунды нужны для совместимого браузерного ISO-формата, включая Safari.
    return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
}

/**
 * Создаёт при необходимости строку почтового аккаунта и блокирует её для атомарного расхода квоты.
 *
 * Читает: email_quota_accounts. Изменяет: email_quota_accounts.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $accountKey Хеш SMTP-хоста и логина; не содержит пароль аккаунта.
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 * @throws PDOException Не удалось прочитать или изменить БД.
 * @throws LogicException Операция не может быть выполнена по проверенному внутреннему контракту.
 */
function email_quota_lock_account(PDO $db, string $accountKey): void
{
    if (!$db->inTransaction()) throw new LogicException('Резерв квоты требует транзакцию.');
    execute_sql($db, 'INSERT INTO email_quota_accounts (account_key) VALUES (?) ON DUPLICATE KEY UPDATE account_key = VALUES(account_key)', [$accountKey]);
    row($db, 'SELECT account_key FROM email_quota_accounts WHERE account_key = ? FOR UPDATE', [$accountKey]);
}

/**
 * Считает историю последних24часов и резервы даже без ограничения; unlimited не очищает ledger/lease.
 *
 * Читает: email_outbox, email_quota_usage.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param ?array $settings Проверенные настройки соответствующей подсистемы, загруженные на сервере.
 * @return array{limit:?int,unlimited:bool,windowHours:int,windowSeconds:int,used:int,remaining:?int,reserved:int,accepted:int,uncertain:int,pending:int,deferred:int,nextAvailableAt:?string,configured:bool}
 * В unlimited limit/remaining/nextAvailableAt=null, deferred=0; used и состояния остаются честной статистикой.
 * @throws PDOException Не удалось прочитать или изменить БД.
 */
function email_quota_status(PDO $db, ?array $settings = null): array
{
    $settings ??= mail_settings();
    $policy = email_quota_policy($settings);
    $account = email_quota_account_key($settings);
    $counts = row($db, "SELECT
        COALESCE(SUM(state = 'reserved'), 0) AS reserved,
        COALESCE(SUM(state = 'accepted' AND counted_at > DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 86400 SECOND)), 0) AS accepted,
        COALESCE(SUM(state = 'uncertain' AND counted_at > DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 86400 SECOND)), 0) AS uncertain
        FROM email_quota_usage WHERE account_key = ? AND
        (state = 'reserved' OR (state IN ('accepted','uncertain') AND counted_at > DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 86400 SECOND)))", [$account]);
    $reserved = (int)$counts['reserved'];
    $used = $reserved + (int)$counts['accepted'] + (int)$counts['uncertain'];
    $next = null;
    if (!$policy['unlimited'] && $used >= $policy['limit'] && $reserved < $policy['limit']) {
        // После снижения лимита или учёта прежних отправок может понадобиться освобождение нескольких слотов.
        $offset = $used - $policy['limit'];
        $expires = row($db, "SELECT DATE_ADD(counted_at, INTERVAL 86400 SECOND) AS expires
            FROM email_quota_usage WHERE account_key = ? AND state IN ('accepted','uncertain')
            AND counted_at > DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 86400 SECOND)
            ORDER BY counted_at, id LIMIT $offset, 1", [$account]);
        $next = email_quota_iso($expires['expires'] ?? null);
    }
    $pending = (int)row($db, "SELECT COUNT(*) AS n FROM email_outbox WHERE state = 'pending'")['n'];
    return $policy + [
        'used' => $used, 'remaining' => $policy['unlimited'] ? null : max(0, $policy['limit'] - $used),
        'reserved' => $reserved, 'accepted' => (int)$counts['accepted'],
        'uncertain' => (int)$counts['uncertain'], 'pending' => $pending,
        'deferred' => !$policy['unlimited'] && $used >= $policy['limit'] ? $pending : 0,
        'nextAvailableAt' => $next,
        'configured' => mail_settings_valid($settings),
    ];
}

/**
 * Атомарно регистрирует попытку; конечная квота может вернуть null до SMTP. В unlimited
 * ограничение пропускается, но уникальная попытка/резерв/учёт uncertain сохраняются.
 *
 * Читает: email_quota_usage. Изменяет: email_quota_usage.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $settings Проверенные настройки соответствующей подсистемы, загруженные на сервере.
 * @param string $outboxId Идентификатор конкретного задания доставки.
 * @param int $attempt Номер попытки отправки, начиная с единицы.
 * @return ?string ID резерва ledger; null только при исчерпании конечной квоты. Unlimited не возвращает null из-за счётчика.
 * @throws PDOException Не удалось прочитать или изменить БД.
 * @throws InvalidArgumentException Операция не может быть выполнена по проверенному внутреннему контракту.
 * @throws LogicException Операция не может быть выполнена по проверенному внутреннему контракту.
 */
function email_quota_reserve(PDO $db, array $settings, string $outboxId, int $attempt): ?string
{
    if ($attempt < 1) throw new InvalidArgumentException('Некорректная попытка доставки.');
    $account = email_quota_account_key($settings);
    email_quota_lock_account($db, $account);
    $key = 'outbox:' . $outboxId . ':' . $attempt;
    if (row($db, 'SELECT id FROM email_quota_usage WHERE account_key = ? AND attempt_key = ?', [$account, $key])) {
        throw new LogicException('Эта попытка доставки уже учтена; повтор требует проверки.');
    }
    $policy = email_quota_policy($settings);
    if (!$policy['unlimited'] && email_quota_status($db, $settings)['remaining'] === 0) return null;
    $id = new_id();
    execute_sql($db, "INSERT INTO email_quota_usage (id, account_key, attempt_key, outbox_id, attempt_number, state, counted_at)
        VALUES (?, ?, ?, ?, ?, 'reserved', UTC_TIMESTAMP(6))", [$id, $account, $key, $outboxId, $attempt]);
    return $id;
}

/**
 * Завершает резерв слота как accepted, uncertain либо released, не освобождая уже принятые письма.
 *
 * Изменяет: email_quota_usage.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param string $id Идентификатор заявки или предмета операции, выбранный маршрутом API.
 * @param string $state Новое разрешённое состояние записи; значение выбирает обработчик, а не произвольный клиент.
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 * @throws PDOException Не удалось прочитать или изменить БД.
 * @throws InvalidArgumentException Операция не может быть выполнена по проверенному внутреннему контракту.
 * @throws LogicException Операция не может быть выполнена по проверенному внутреннему контракту.
 */
function email_quota_finish(PDO $db, string $id, string $state): void
{
    if (!$db->inTransaction()) throw new LogicException('Завершение квоты требует транзакцию.');
    if (!in_array($state, ['accepted', 'uncertain', 'released'], true)) throw new InvalidArgumentException('Некорректный итог доставки.');
    execute_sql($db, "UPDATE email_quota_usage SET state = ?,
        counted_at = CASE WHEN ? = 'released' THEN counted_at ELSE UTC_TIMESTAMP(6) END,
        finalized_at = UTC_TIMESTAMP(6) WHERE id = ? AND state = 'reserved'", [$state, $state, $id]);
}

/**
 * Помечает незавершённые просроченные попытки неопределёнными: письмо могло быть принято внешним сервером.
 *
 * Читает: email_outbox. Изменяет: email_quota_usage.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
 * @throws PDOException Не удалось прочитать или изменить БД.
 * @throws LogicException Операция не может быть выполнена по проверенному внутреннему контракту.
 */
function email_quota_recover(PDO $db): void
{
    if (!$db->inTransaction()) throw new LogicException('Восстановление квоты требует транзакцию.');
    execute_sql($db, "UPDATE email_quota_usage q LEFT JOIN email_outbox o ON o.id = q.outbox_id
        SET q.state = 'uncertain', q.counted_at = UTC_TIMESTAMP(6), q.finalized_at = UTC_TIMESTAMP(6)
        WHERE q.state = 'reserved' AND (o.id IS NULL OR o.state <> 'sending'
        OR o.lease_until IS NULL OR o.lease_until <= UTC_TIMESTAMP())");
}

/**
 * Идемпотентно учитывает отдельную техническую отправку в общей почтовой квоте, не создавая письмо повторно.
 *
 * Изменяет: email_quota_usage.
 *
 * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
 * @param array $settings Проверенные настройки соответствующей подсистемы, загруженные на сервере.
 * @param string $externalKey Устойчивый идентификатор отдельной технической отправки для дедупликации учёта.
 * @param string $sentAtUtc Время подтверждённой технической отправки в UTC.
 * @param string $state Новое разрешённое состояние записи; значение выбирает обработчик, а не произвольный клиент.
 * @return array Актуальный email_quota_status() после однократного учёта внешней технической отправки.
 * @throws PDOException Не удалось прочитать или изменить БД.
 * @throws InvalidArgumentException Операция не может быть выполнена по проверенному внутреннему контракту.
 */
function email_quota_record_external(PDO $db, array $settings, string $externalKey, string $sentAtUtc, string $state = 'accepted'): array
{
    if ($externalKey === '' || strlen($externalKey) > 512 || preg_match('/[\x00-\x1f\x7f]/', $externalKey)
        || !in_array($state, ['accepted', 'uncertain'], true)) throw new InvalidArgumentException('Некорректная внешняя отправка.');
    try {
        $date = new DateTimeImmutable($sentAtUtc, new DateTimeZone('UTC'));
    } catch (Throwable) {
        throw new InvalidArgumentException('Некорректная дата внешней отправки.');
    }
    if ($date > new DateTimeImmutable('+1 minute', new DateTimeZone('UTC'))) throw new InvalidArgumentException('Дата отправки находится в будущем.');
    $date = $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    $owned = !$db->inTransaction();
    if ($owned) $db->beginTransaction();
    try {
        $account = email_quota_account_key($settings);
        email_quota_lock_account($db, $account);
        execute_sql($db, "INSERT INTO email_quota_usage (id, account_key, attempt_key, state, counted_at, finalized_at)
            VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = id", [new_id(), $account, 'external:' . hash('sha256', $externalKey), $state, $date, $date]);
        if ($owned) $db->commit();
    } catch (Throwable $error) {
        if ($owned && $db->inTransaction()) $db->rollBack();
        throw $error;
    }
    return email_quota_status($db, $settings);
}
