<?php
declare(strict_types=1);
require_once __DIR__ . '/max-link.php';
require_once __DIR__ . '/max-action-ui.php';
require_once __DIR__ . '/notification-policy.php';

/** Отдельный доставщик: сетевой сбой не откатывает сохранённую заявку.
 * Exactly-once отправку MAX не обещаем: при потерянном подтверждении помечаем
 * uncertain и не дублируем сообщение автоматическим повтором.
 */
function max_deliver(PDO $db, MaxTransport $client, int $limit = 20): array
{
    $stats = ['sent' => 0, 'failed' => 0, 'cancelled' => 0, 'uncertain' => 0, 'retried' => 0];
    $lock = 'pokemon_max_delivery_' . substr(hash('sha256', (string)$db->query('SELECT DATABASE()')->fetchColumn()), 0, 16);
    if ((int)row($db, 'SELECT GET_LOCK(?, 0) AS acquired', [$lock])['acquired'] !== 1) return $stats;
    try {
        // После прерывания процесса нельзя знать, успел ли MAX принять отправку.
        execute_sql($db, "UPDATE max_outbox SET state = 'uncertain', last_error = 'WORKER_INTERRUPTED' WHERE state = 'sending' AND lease_until < UTC_TIMESTAMP()");
        for ($index = 0; $index < $limit; $index++) {
            $item = max_atomic($db, function () use ($db) {
                $item = row($db, "SELECT * FROM max_outbox WHERE state = 'pending' AND available_at <= UTC_TIMESTAMP() ORDER BY dispatch_order LIMIT 1 FOR UPDATE");
                if (!$item) return null;
                if ($item['user_id'] !== null) {
                    $link = row($db, 'SELECT l.max_user_id FROM max_links l JOIN users u ON u.id = l.user_id WHERE l.user_id = ? AND l.enabled = 1 AND u.active = 1', [$item['user_id']]);
                    if (!$link || $link['max_user_id'] !== $item['max_user_id'] || ($item['notification_id'] !== null && notification_channel($db, $item['user_id']) !== 'max')) {
                        execute_sql($db, "UPDATE max_outbox SET state = 'cancelled' WHERE id = ?", [$item['id']]);
                        $item['skip'] = true;
                        return $item;
                    }
                }
                if ($item['notification_id'] !== null) {
                    $notification = row($db, 'SELECT * FROM notifications WHERE id = ?', [$item['notification_id']]);
                    if (!$notification || $item['user_id'] !== $notification['user_id'] || !notification_external_allowed($db, $notification['user_id'], $notification['request_id'], $notification['event_key'], 'max')) {
                        execute_sql($db, "UPDATE max_outbox SET state='cancelled',last_error='POLICY_SUPPRESSED' WHERE id=?", [$item['id']]);
                        $item['skip'] = true;
                        return $item;
                    }
                }
                // Versioned action messages are rendered under the same mutex
                // from current permissions/state. A stored keyboard is not authority.
                try {
                    $decoded = $item['attachments_json'] !== null ? json_decode($item['attachments_json'], true, 512, JSON_THROW_ON_ERROR) : null;
                } catch (JsonException) {
                    execute_sql($db, "UPDATE max_outbox SET state = 'failed', lease_until = NULL, last_error = 'INVALID_ATTACHMENTS' WHERE id = ?", [$item['id']]);
                    $item['skip'] = true;
                    $item['skipState'] = 'failed';
                    return $item;
                }
                $objectEnvelope = $item['attachments_json'] !== null && str_starts_with(ltrim($item['attachments_json']), '{');
                if ($objectEnvelope) {
                    $context = max_ui_envelope_context($decoded);
                    $notification = $item['notification_id'] !== null ? row($db, 'SELECT * FROM notifications WHERE id = ?', [$item['notification_id']]) : null;
                    $item['message'] = $context !== null && $notification
                        ? max_notification_message($db, $notification, $item['max_user_id'], $context)
                        : max_ui_unavailable();
                } else {
                    // Old attachment arrays and the bot's menu/confirmation replies
                    // keep their wire format; no domain actions are invented for them.
                    $item['message'] = ['text' => $item['text'], 'attachments' => is_array($decoded)
                        ? $decoded : max_reply_keyboard($db, $item['max_user_id'])];
                }
                execute_sql($db, "UPDATE max_outbox SET state = 'sending', attempts = attempts + 1, lease_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 MINUTE) WHERE id = ?", [$item['id']]);
                return $item;
            });
            if (!$item) break;
            if ($item['skip'] ?? false) {
                $stats[$item['skipState'] ?? 'cancelled']++;
                continue;
            }
            try {
                $client->request('POST', '/messages', ['user_id' => $item['max_user_id']], $item['message'] + ['notify' => true], 15);
                execute_sql($db, "UPDATE max_outbox SET state = 'sent', sent_at = UTC_TIMESTAMP(), lease_until = NULL, last_error = NULL WHERE id = ?", [$item['id']]);
                $stats['sent']++;
            } catch (MaxApiException $error) {
                if ($error->httpStatus === 429 && (int)$item['attempts'] + 1 < 5) {
                    execute_sql($db, "UPDATE max_outbox SET state = 'pending', available_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 60 SECOND), lease_until = NULL, last_error = ? WHERE id = ?", [$error->apiCode, $item['id']]);
                    $stats['retried']++;
                    break;
                }
                // Нечитаемый ответ после HTTP 2xx не доказывает, что сообщение не ушло.
                // Явный success=false с кодом API остаётся окончательным отказом.
                $unreadableSuccess = $error->httpStatus >= 200 && $error->httpStatus < 300 && $error->apiCode === 'INVALID_RESPONSE';
                $state = $error->httpStatus === 0 || $error->httpStatus >= 500 || $unreadableSuccess ? 'uncertain' : 'failed';
                execute_sql($db, 'UPDATE max_outbox SET state = ?, lease_until = NULL, last_error = ? WHERE id = ?', [$state, $error->apiCode, $item['id']]);
                $stats[$state]++;
                if ($error->httpStatus === 401) break;
            } catch (Throwable) {
                execute_sql($db, "UPDATE max_outbox SET state = 'uncertain', lease_until = NULL, last_error = 'UNEXPECTED_DELIVERY_ERROR' WHERE id = ?", [$item['id']]);
                $stats['uncertain']++;
            }
            // Держим большой запас до 30 rps API и 2 сообщений/сек на диалог.
            usleep(600000);
        }
    } finally {
        row($db, 'SELECT RELEASE_LOCK(?) AS released', [$lock]);
    }
    return $stats;
}
