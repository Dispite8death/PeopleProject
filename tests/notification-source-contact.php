<?php
declare(strict_types=1);
require __DIR__ . '/notification-source-contact-fixture.php';

$adminRow = row($db, 'SELECT * FROM users WHERE id=?', ['admin']);
$_SESSION = ['user_id' => 'admin', 'session_version' => (int)$adminRow['session_version']];
$admin = new WorkspaceService($db, user_view($db, $adminRow));
contact_verify(mail_configured(), 'Фиктивный SMTP проходит локальную проверку без сети');
execute_sql($db, 'INSERT INTO directory_sources (id,label) VALUES (?,?)', ['contact-test', 'Синтетический источник']);
execute_sql($db, 'UPDATE users SET email=NULL WHERE id=?', ['student']);
execute_sql($db, 'INSERT INTO source_student_identities
    (source,student_number,source_row_id,user_id,notification_email,source_hash)
    VALUES (?,?,?,?,?,?)', ['contact-test', 'SYNTH-1', 1, 'student', 'source@example.test', str_repeat('a', 64)]);
contact_verify((int)$db->query('SELECT COUNT(*) FROM notifications')->fetchColumn() === 0, 'Создание проекции само не рассылает уведомления');
contact_verify(notification_recipient_email($db, 'student', null) === 'source@example.test', 'NULL допускает собственный контакт источника');
contact_verify(notification_recipient_email($db, 'student', '') === 'source@example.test', 'Пустой профильный адрес допускает контакт');
contact_verify(notification_recipient_email($db, 'student', 'profile@example.test') === 'profile@example.test', 'Профильный email имеет приоритет');
contact_verify(notification_recipient_email($db, 'student', 'not-an-email') === null, 'Непустой невалидный профиль не подменяется контактом');
contact_verify(notification_recipient_email($db, 'outsider', null) === null, 'Чужой контакт не используется для человека без mapping');

$item = contact_notice($db, 'source-worker');
contact_verify($item['recipient_email'] === 'source@example.test', 'Постановка сохраняет снимок source-контакта');
$view = contact_view($db, $admin, $item['id']);
contact_verify($view['blockedReason'] === null, 'Администратор не блокирует подходящий контакт при users.email=NULL');
$transport = new ContactFakeTransport();
$result = email_deliver($db, $transport);
contact_verify($result['sent'] === 1 && count($transport->calls) === 1, 'Настоящий worker доставляет через fake transport');
contact_verify($transport->calls[0]['toEmail'] === 'source@example.test', 'Worker использует тот же снимок, что admin');
contact_verify(row($db, 'SELECT email FROM users WHERE id=?', ['student'])['email'] === null, 'Доставка не превращает контакт в локальный логин');
contact_verify((int)$db->query('SELECT COUNT(*) FROM max_outbox')->fetchColumn() === 0, 'Дублирования в MAX нет');

$item = contact_notice($db, 'source-admin-retry');
$transport = new ContactFakeTransport(new MailDeliveryException('SMTP_RECIPIENT_REJECTED'));
contact_verify(email_deliver($db, $transport)['failed'] === 1, 'Доказанный отрицательный ответ завершает попытку');
$view = contact_view($db, $admin, $item['id']);
contact_verify(in_array('retry', $view['allowedActions'], true), 'Admin разрешает безопасный повтор с source-контактом');
$retry = contact_retry($admin, $view);
contact_verify($retry['state'] === 'pending' && $retry['attempts'] === 1, 'Ручной повтор сохраняет историю попыток');
$transport = new ContactFakeTransport();
contact_verify(email_deliver($db, $transport)['sent'] === 1, 'Ручной повтор реально проходит worker');
contact_verify($transport->calls[0]['toEmail'] === 'source@example.test', 'Повтор не меняет адрес снимка');
contact_verify(contact_view($db, $admin, $item['id'])['attempts'] === 2, 'Идентичность второй попытки монотонна');

$item = contact_notice($db, 'source-changed-after-failure');
email_deliver($db, new ContactFakeTransport(new MailDeliveryException('SMTP_RECIPIENT_REJECTED')));
contact_address($db, 'changed@example.test');
$view = contact_view($db, $admin, $item['id']);
contact_verify(!in_array('retry', $view['allowedActions'], true) && $view['blockedReason'] !== null, 'Смена source-контакта блокирует admin retry');
contact_problem(fn() => contact_retry($admin, $view), 409, 'STATE_CHANGED');
contact_verify(row($db, 'SELECT recipient_email FROM email_outbox WHERE id=?', [$item['id']])['recipient_email'] === 'source@example.test', 'Отказ не перенаправляет старое письмо на новый адрес');

$item = contact_notice($db, 'source-changed-before-worker');
contact_address($db, null);
$usedBeforeCancellation = email_quota_status($db)['used'];
$transport = new ContactFakeTransport();
contact_verify(email_deliver($db, $transport)['cancelled'] === 1 && $transport->calls === [], 'Удаление контакта отменяет pending до передачи транспорту');
$stored = row($db, 'SELECT state,last_error,attempts FROM email_outbox WHERE id=?', [$item['id']]);
contact_verify($stored['state'] === 'cancelled' && $stored['last_error'] === 'EMAIL_CHANGED' && (int)$stored['attempts'] === 0, 'Отмена не расходует попытку/SMTP-слот');
contact_verify(email_quota_status($db)['used'] === $usedBeforeCancellation, 'Отмена до SMTP действительно не занимает квоту');

foreach ([null, '', 'bad-address'] as $index => $address) {
    contact_address($db, $address);
    $key = 'source-no-contact-' . $index;
    contact_verify(contact_notice($db, $key) === null, 'Невалидный или отсутствующий контакт не создаёт очередь');
    contact_verify(row($db, 'SELECT id FROM notifications WHERE event_key=?', [$key]) !== null, 'Личная история остаётся без внешней доставки');
}
$transport = new ContactFakeTransport();
contact_verify(array_sum(email_deliver($db, $transport)) === 0 && $transport->calls === [], 'Нет email — нет сети и нет TypeError worker');

contact_address($db, 'source@example.test');
execute_sql($db, 'UPDATE users SET active=0 WHERE id=?', ['student']);
$hash = row($db, 'SELECT password_hash FROM users WHERE id=?', ['student'])['password_hash'];
contact_problem(fn() => account_access_issue($db, 'student', []), 409, 'EMAIL_REQUIRED');
contact_verify(row($db, 'SELECT user_id FROM account_access_tokens WHERE user_id=?', ['student']) === null, 'Контакт уведомлений не разрешает локальную активацию');
$user = row($db, 'SELECT active,email,password_hash FROM users WHERE id=?', ['student']);
contact_verify(!(bool)$user['active'] && $user['email'] === null && $user['password_hash'] === $hash, 'Отказ активации не меняет доступ/логин/хеш');
contact_verify(contact_notice($db, 'source-inactive') === null, 'Неактивному профилю очередь не создаётся даже с контактом');

execute_sql($db, 'UPDATE users SET active=1,directory_enabled=0 WHERE id=?', ['student']);
contact_verify(contact_notice($db, 'source-revoked-at-enqueue') === null, 'Отозванный источник запрещает постановку');
execute_sql($db, 'UPDATE users SET directory_enabled=1 WHERE id=?', ['student']);
$item = contact_notice($db, 'source-revoked-before-worker');
execute_sql($db, 'UPDATE users SET directory_enabled=0 WHERE id=?', ['student']);
$transport = new ContactFakeTransport();
contact_verify(email_deliver($db, $transport)['cancelled'] === 1 && $transport->calls === [], 'Отзыв доступа повторно проверяется worker');
contact_verify(contact_view($db, $admin, $item['id'])['allowedActions'] === [], 'Отозванное отправление не возобновляется администратором');
echo "PASS: $checks source-contact/nullable-email checks (fake transport, dedicated test DB, no network)\n";
