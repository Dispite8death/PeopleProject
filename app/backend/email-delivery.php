<?php
declare(strict_types=1);
require_once __DIR__ . '/notification-preferences.php';
require_once __DIR__ . '/mail-template.php';
require_once __DIR__ . '/email-quota.php';
require_once __DIR__ . '/notification-policy.php';

/** Письма отправляет отдельный CLI-процесс, после фиксации бизнес-транзакции. */
function email_atomic(PDO $db, callable $operation): mixed
{
    if ($db->inTransaction()) return $operation();
    $db->beginTransaction();
    try {
        row($db, 'SELECT id FROM command_mutex WHERE id = 1 FOR UPDATE');
        $result = $operation();
        $db->commit();
        return $result;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

/** Не отправляем приглашение, утратившее смысл до очереди доставки. */
function email_notification_current(PDO $db, array $item): bool
{
    if (!notification_external_allowed($db, $item['user_id'], $item['request_id'], $item['notification_event'], 'email')) return false;
    if ($item['request_id'] === null) return true;
    $request = row($db, 'SELECT id, lifecycle, author_id, participant_limit, starts_at FROM requests WHERE id = ?', [$item['request_id']]);
    if (!$request) return false;
    $event = $item['notification_event'];
    if ($request['lifecycle'] !== 'active' && !str_starts_with($event, 'lifecycle:' . $request['id'] . ':')) return false;
    if ((str_starts_with($event, 'approval:') || str_starts_with($event, 'invitation:'))
        && new DateTimeImmutable($request['starts_at'], new DateTimeZone('UTC')) <= new DateTimeImmutable('now', new DateTimeZone('UTC'))) return false;
    if (str_starts_with($event, 'full:')) {
        $accepted = (int)row($db, "SELECT COUNT(*) AS n FROM invitations WHERE request_id = ? AND response = 'accepted'", [$request['id']])['n'];
        if ($request['participant_limit'] === null || $accepted < (int)$request['participant_limit']) return false;
    }
    if (str_starts_with($event, 'approval:')) {
        return row($db, "SELECT a.id FROM group_approvals a JOIN study_groups g ON g.id = a.group_id WHERE a.request_id = ? AND a.decision = 'pending' AND COALESCE(g.curator_id, g.leader_id) = ? AND CONCAT('approval:', a.request_id, ':', a.group_id) = ?", [$request['id'], $item['user_id'], $event]) !== null;
    }
    if (str_starts_with($event, 'invitation:')) {
        return row($db, "SELECT i.id FROM invitations i JOIN group_approvals a ON a.request_id = i.request_id AND a.group_id = i.group_id JOIN user_roles ur ON ur.user_id = i.user_id AND ur.role = 'student' WHERE i.request_id = ? AND i.user_id = ? AND i.response = 'pending' AND a.decision = 'approved'", [$request['id'], $item['user_id']]) !== null;
    }
    // These personal confirmations become misleading after promotion/withdrawal.
    // Match exact prefixes and invitation identity before the generic author path.
    foreach (['reservation:' => 'reserved', 'reservation-promoted:' => 'accepted'] as $prefix => $response) {
        if (str_starts_with($event, $prefix)) {
            return row($db, 'SELECT id FROM invitations WHERE id = ? AND request_id = ? AND user_id = ? AND response = ?',
                [substr($event, strlen($prefix)), $request['id'], $item['user_id'], $response]) !== null;
        }
    }
    if ($request['author_id'] === $item['user_id']) return true;
    return row($db, 'SELECT id FROM invitations WHERE request_id = ? AND user_id = ?', [$request['id'], $item['user_id']]) !== null
        || row($db, 'SELECT a.id FROM group_approvals a JOIN study_groups g ON g.id = a.group_id WHERE a.request_id = ? AND COALESCE(g.curator_id, g.leader_id) = ?', [$request['id'], $item['user_id']]) !== null;
}

/**
 * Повторяем лишь явно не принятую SMTP-сервером отправку. Потеря ответа на DATA
 * оставляет uncertain: повтор мог бы доставить второе письмо. Message-ID не
 * даёт гарантии дедупликации получателем, поэтому uncertain не повторяем.
 */
function email_deliver(PDO $db, MailTransport $transport, int $limit = 20): array
{
    $stats = ['sent' => 0, 'failed' => 0, 'cancelled' => 0, 'uncertain' => 0, 'retried' => 0, 'quotaDeferred' => 0];
    if ($limit < 1 || $limit > 100) throw new InvalidArgumentException('Размер партии: от 1 до 100.');
    if ($db->inTransaction()) throw new LogicException('Отправка писем не допускается внутри бизнес-транзакции.');
    if (!mail_configured()) return $stats;
    $settings = mail_settings();
    $lock = 'pokemon_email_delivery_' . substr(hash('sha256', (string)$db->query('SELECT DATABASE()')->fetchColumn()), 0, 16);
    if ((int)row($db, 'SELECT GET_LOCK(?, 0) AS acquired', [$lock])['acquired'] !== 1) return $stats;
    try {
        $stats['uncertain'] += email_atomic($db, function () use ($db): int {
            $interrupted = $db->prepare("UPDATE email_outbox SET state = 'uncertain', lease_until = NULL, last_error = 'WORKER_INTERRUPTED' WHERE state = 'sending' AND (lease_until IS NULL OR lease_until <= UTC_TIMESTAMP())");
            $interrupted->execute();
            email_quota_recover($db);
            return $interrupted->rowCount();
        });
        for ($index = 0; $index < $limit; $index++) {
            $item = email_atomic($db, function () use ($db, $settings): ?array {
                $item = row($db, "SELECT o.*, n.title, n.text, n.request_id, n.event_key AS notification_event FROM email_outbox o JOIN notifications n ON n.id = o.notification_id WHERE o.state = 'pending' AND o.available_at <= UTC_TIMESTAMP() ORDER BY o.dispatch_order LIMIT 1 FOR UPDATE");
                if (!$item) return null;
                $user = row($db, 'SELECT name, email, active FROM users WHERE id = ?', [$item['user_id']]);
                $reason = !$user || !(bool)$user['active'] ? 'USER_INACTIVE'
                    : ($user['email'] !== $item['recipient_email'] ? 'EMAIL_CHANGED'
                    : (notification_channel($db, $item['user_id']) !== 'email' ? 'CHANNEL_CHANGED'
                    : (!email_notification_current($db, $item) ? 'NOTIFICATION_OBSOLETE' : null)));
                if ($reason !== null) {
                    execute_sql($db, "UPDATE email_outbox SET state = 'cancelled', last_error = ? WHERE id = ?", [$reason, $item['id']]);
                    $item['skip'] = true;
                    return $item;
                }
                $item['recipient_name'] = $user['name'];
                $item['attempts'] = (int)$item['attempts'] + 1;
                $item['quota_id'] = email_quota_reserve($db, $settings, $item['id'], $item['attempts']);
                if ($item['quota_id'] === null) return ['quotaDeferred' => true];
                execute_sql($db, "UPDATE email_outbox SET state = 'sending', attempts = attempts + 1, lease_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 MINUTE) WHERE id = ?", [$item['id']]);
                return $item;
            });
            if ($item === null) break;
            if ($item['quotaDeferred'] ?? false) {
                $stats['quotaDeferred'] = email_quota_status($db, $settings)['pending'];
                break;
            }
            if ($item['skip'] ?? false) {
                $stats['cancelled']++;
                continue;
            }
            try {
                $rendered = mail_render_notification($item, ['name' => $item['recipient_name'], 'email' => $item['recipient_email']], $settings);
                $message = $rendered + [
                    'toEmail' => $item['recipient_email'], 'toName' => $item['recipient_name'],
                    'messageId' => '<notification-' . $item['id'] . '@peopleproject.invalid>',
                ];
            } catch (Throwable) {
                email_atomic($db, function () use ($db, $item): void {
                    email_quota_finish($db, $item['quota_id'], 'released');
                    execute_sql($db, "UPDATE email_outbox SET state = 'failed', lease_until = NULL, last_error = 'TEMPLATE_ERROR' WHERE id = ?", [$item['id']]);
                });
                $stats['failed']++;
                continue;
            }
            try {
                $transport->send($message);
                email_atomic($db, function () use ($db, $item): void {
                    email_quota_finish($db, $item['quota_id'], 'accepted');
                    execute_sql($db, "UPDATE email_outbox SET state = 'sent', sent_at = UTC_TIMESTAMP(), lease_until = NULL, last_error = NULL WHERE id = ?", [$item['id']]);
                });
                $stats['sent']++;
            } catch (MailDeliveryException $error) {
                $code = preg_match('/^[A-Z0-9_]{1,80}$/D', $error->codeKey) ? $error->codeKey : 'SMTP_DELIVERY_ERROR';
                if ($error->uncertain) {
                    email_atomic($db, function () use ($db, $item, $code): void {
                        email_quota_finish($db, $item['quota_id'], 'uncertain');
                        execute_sql($db, "UPDATE email_outbox SET state = 'uncertain', lease_until = NULL, last_error = ? WHERE id = ?", [$code, $item['id']]);
                    });
                    $stats['uncertain']++;
                } elseif ($error->retryable && $item['attempts'] < 5 && $item['last_error'] !== 'MANUAL_RETRY_REQUESTED') {
                    $delay = [60, 300, 900, 3600][$item['attempts'] - 1];
                    email_atomic($db, function () use ($db, $item, $code, $delay): void {
                        email_quota_finish($db, $item['quota_id'], 'released');
                        execute_sql($db, "UPDATE email_outbox SET state = 'pending', available_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL $delay SECOND), lease_until = NULL, last_error = ? WHERE id = ?", [$code, $item['id']]);
                    });
                    $stats['retried']++;
                    // Сбой соединения не должен сразу вызвать такую же ошибку для всей партии.
                    break;
                } else {
                    email_atomic($db, function () use ($db, $item, $code): void {
                        email_quota_finish($db, $item['quota_id'], 'released');
                        execute_sql($db, "UPDATE email_outbox SET state = 'failed', lease_until = NULL, last_error = ? WHERE id = ?", [$code, $item['id']]);
                    });
                    $stats['failed']++;
                    if (in_array($code, ['SMTP_AUTH_FAILED', 'MAIL_CONFIG_INVALID', 'SMTP_CONNECT_FAILED', 'SMTP_CONNECTION_FAILED'], true)) break;
                }
            } catch (Throwable) {
                email_atomic($db, function () use ($db, $item): void {
                    email_quota_finish($db, $item['quota_id'], 'uncertain');
                    execute_sql($db, "UPDATE email_outbox SET state = 'uncertain', lease_until = NULL, last_error = 'UNEXPECTED_DELIVERY_ERROR' WHERE id = ?", [$item['id']]);
                });
                $stats['uncertain']++;
            }
        }
    } finally {
        row($db, 'SELECT RELEASE_LOCK(?) AS released', [$lock]);
    }
    return $stats;
}
