<?php
declare(strict_types=1);
require_once __DIR__ . '/support.php';
require_once __DIR__ . '/mail-transport.php';

/** A rolling window avoids depending on the provider's midnight/timezone. */
function email_quota_policy(?array $settings = null): array
{
    $settings ??= mail_settings();
    $limit = array_key_exists('dailyLimit', $settings) ? $settings['dailyLimit'] : 300;
    if (!is_int($limit) || $limit < 1 || $limit > 300) {
        throw new InvalidArgumentException('Почтовый лимит должен быть целым числом от 1 до 300.');
    }
    return ['limit' => $limit, 'windowHours' => 24, 'windowSeconds' => 86400];
}

/** No password, port or From alias: those changes must not reset the allowance. */
function email_quota_account_key(array $settings): string
{
    $host = strtolower(rtrim(trim((string)($settings['host'] ?? '')), '.'));
    $login = mb_strtolower(trim((string)($settings['username'] ?? '')));
    return hash('sha256', $host . "\0" . $login);
}

function email_quota_iso(?string $value): ?string
{
    if ($value === null) return null;
    // Milliseconds are the browser Date ISO format, including Safari.
    return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
}

/** Caller owns the transaction; the row serializes all reservations for an account. */
function email_quota_lock_account(PDO $db, string $accountKey): void
{
    if (!$db->inTransaction()) throw new LogicException('Резерв квоты требует транзакцию.');
    execute_sql($db, 'INSERT INTO email_quota_accounts (account_key) VALUES (?) ON DUPLICATE KEY UPDATE account_key = VALUES(account_key)', [$accountKey]);
    row($db, 'SELECT account_key FROM email_quota_accounts WHERE account_key = ? FOR UPDATE', [$accountKey]);
}

/** Read-only status; reserved attempts remain counted until crash recovery resolves them. */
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
    if ($used >= $policy['limit'] && $reserved < $policy['limit']) {
        // A lowered limit or imported prior sends can require several expirations.
        $offset = $used - $policy['limit'];
        $expires = row($db, "SELECT DATE_ADD(counted_at, INTERVAL 86400 SECOND) AS expires
            FROM email_quota_usage WHERE account_key = ? AND state IN ('accepted','uncertain')
            AND counted_at > DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 86400 SECOND)
            ORDER BY counted_at, id LIMIT $offset, 1", [$account]);
        $next = email_quota_iso($expires['expires'] ?? null);
    }
    $pending = (int)row($db, "SELECT COUNT(*) AS n FROM email_outbox WHERE state = 'pending'")['n'];
    return $policy + [
        'used' => $used, 'remaining' => max(0, $policy['limit'] - $used),
        'reserved' => $reserved, 'accepted' => (int)$counts['accepted'],
        'uncertain' => (int)$counts['uncertain'], 'pending' => $pending,
        'deferred' => $used >= $policy['limit'] ? $pending : 0,
        'nextAvailableAt' => $next,
        'configured' => mail_settings_valid($settings),
    ];
}

/** Returns null without changing attempts/outbox when the account is full. */
function email_quota_reserve(PDO $db, array $settings, string $outboxId, int $attempt): ?string
{
    if ($attempt < 1) throw new InvalidArgumentException('Некорректная попытка доставки.');
    $account = email_quota_account_key($settings);
    email_quota_lock_account($db, $account);
    $key = 'outbox:' . $outboxId . ':' . $attempt;
    if (row($db, 'SELECT id FROM email_quota_usage WHERE account_key = ? AND attempt_key = ?', [$account, $key])) {
        throw new LogicException('Эта попытка доставки уже учтена; повтор требует проверки.');
    }
    if (email_quota_status($db, $settings)['remaining'] === 0) return null;
    $id = new_id();
    execute_sql($db, "INSERT INTO email_quota_usage (id, account_key, attempt_key, outbox_id, attempt_number, state, counted_at)
        VALUES (?, ?, ?, ?, ?, 'reserved', UTC_TIMESTAMP(6))", [$id, $account, $key, $outboxId, $attempt]);
    return $id;
}

/** Finalize alongside the outbox change; accepted/unknown sends start their 24h now. */
function email_quota_finish(PDO $db, string $id, string $state): void
{
    if (!$db->inTransaction()) throw new LogicException('Завершение квоты требует транзакцию.');
    if (!in_array($state, ['accepted', 'uncertain', 'released'], true)) throw new InvalidArgumentException('Некорректный итог доставки.');
    execute_sql($db, "UPDATE email_quota_usage SET state = ?,
        counted_at = CASE WHEN ? = 'released' THEN counted_at ELSE UTC_TIMESTAMP(6) END,
        finalized_at = UTC_TIMESTAMP(6) WHERE id = ? AND state = 'reserved'", [$state, $state, $id]);
}

/** A crashed attempt is never silently freed or resent. No FK to disposable outbox. */
function email_quota_recover(PDO $db): void
{
    if (!$db->inTransaction()) throw new LogicException('Восстановление квоты требует транзакцию.');
    execute_sql($db, "UPDATE email_quota_usage q LEFT JOIN email_outbox o ON o.id = q.outbox_id
        SET q.state = 'uncertain', q.counted_at = UTC_TIMESTAMP(6), q.finalized_at = UTC_TIMESTAMP(6)
        WHERE q.state = 'reserved' AND (o.id IS NULL OR o.state <> 'sending'
        OR o.lease_until IS NULL OR o.lease_until <= UTC_TIMESTAMP())");
}

/** Account for a known already-sent technical/manual message, without sending it. */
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
