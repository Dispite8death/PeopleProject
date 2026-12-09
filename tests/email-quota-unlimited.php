<?php
declare(strict_types=1);
require __DIR__ . '/email-quota-unlimited-fixture.php';

unlimited_verify(mail_configured() && $settings['dailyLimit'] === null, 'Явный null сохраняется в полной SMTP-конфигурации');
$limited = array_replace($settings, ['dailyLimit' => 300]);
for ($index = 0; $index < 300; $index++) {
    email_quota_record_external($db, $limited, 'prior-limited-' . $index, 'now');
}
$pending = unlimited_notice($db, 'quota-disabled-existing-pending');
$before = email_quota_status($db, $limited);
unlimited_verify($before['remaining'] === 0 && $before['deferred'] === 1, 'Прежний конечный лимит действительно исчерпан');
$status = email_quota_status($db);
unlimited_verify($status['unlimited'] && $status['limit'] === null && $status['remaining'] === null, 'Unlimited DTO не маскируется под ноль/300');
unlimited_verify($status['used'] === 300 && $status['deferred'] === 0 && $status['nextAvailableAt'] === null, 'История честно сохранена, ожидания quota больше нет');
$fake = new UnlimitedFakeTransport();
unlimited_verify(email_deliver($db, $fake)['sent'] === 1, 'Старое pending продолжает отправку после отключения квоты');
for ($index = 0; $index < 304; $index++) unlimited_notice($db, 'unlimited-more-' . $index);
for ($batch = 0; $batch < 3; $batch++) {
    unlimited_verify(email_deliver($db, $fake, 100)['sent'] === 100, 'Очередная сотня не упирается в скрытый лимит300');
}
unlimited_verify(email_deliver($db, $fake, 100)['sent'] === 4 && count($fake->calls) === 305, 'За сутки реально прошли305 fake-отправок сверх прежней истории');
$status = email_quota_status(database());
unlimited_verify($status['used'] === 605 && $status['accepted'] === 605 && $status['pending'] === 0, 'Ledger сохраняет все605 принятых, включая прежние300');
unlimited_verify($status['remaining'] === null && $status['deferred'] === 0, 'Новый worker не возвращает ограничение');
unlimited_notice($db, 'quota-disabled-existing-pending');
email_deliver(database(), $fake, 100);
unlimited_verify(count($fake->calls) === 305, 'Повтор доменного события/worker не создаёт дубликат без квоты');
$limitedAgain = email_quota_status($db, $limited);
unlimited_verify($limitedAgain['used'] === 605 && $limitedAgain['remaining'] === 0, 'Повторное включение конечной квоты учитывает историю unlimited');

unlimited_reset($db);
$expired = unlimited_notice($db, 'transition-expired-lease');
$live = unlimited_notice($db, 'transition-live-lease');
$expiredId = unlimited_hold($db, $limited, $expired, true);
$liveId = unlimited_hold($db, $limited, $live, false);
$next = unlimited_notice($db, 'transition-pending');
$fake = new UnlimitedFakeTransport();
$result = email_deliver($db, $fake);
unlimited_verify($result['uncertain'] === 1 && $result['sent'] === 1 && count($fake->calls) === 1, 'Expired lease становится uncertain, pending идёт отдельно');
unlimited_verify(row($db, 'SELECT state FROM email_outbox WHERE id=?', [$expired['id']])['state'] === 'uncertain', 'Переключение не повторяет неизвестную попытку');
unlimited_verify(row($db, 'SELECT state FROM email_outbox WHERE id=?', [$live['id']])['state'] === 'sending', 'Живой lease не сбрасывается при unlimited');
unlimited_verify(row($db, 'SELECT state FROM email_quota_usage WHERE id=?', [$expiredId])['state'] === 'uncertain', 'История неизвестного резерва сохранена');
unlimited_verify(row($db, 'SELECT state FROM email_quota_usage WHERE id=?', [$liveId])['state'] === 'reserved', 'Живой резерв остаётся reserved');
$status = email_quota_status($db);
unlimited_verify($status['reserved'] === 1 && $status['uncertain'] === 1 && $status['accepted'] === 1 && $status['used'] === 3, 'Unlimited counters показывают все текущие состояния');
$admin = ['id' => 'admin', 'roles' => ['admin']];
$view = email_admin_item($db, $admin, $expired['id']);
unlimited_verify($view['allowedActions'] === [] && $view['blockedReason'] !== null, 'Admin не может повторить uncertain после снятия квоты');
email_deliver(database(), $fake);
unlimited_verify(count($fake->calls) === 1, 'Повторный worker не пересылает live/uncertain');
try {
    email_atomic($db, fn() => email_quota_reserve($db, $settings, $live['id'], 1));
    throw new RuntimeException('Дублирующий резерв принят');
} catch (LogicException) {
    $checks++;
}
unlimited_verify(email_quota_status($db)['used'] === 3, 'Уникальность attempt-key сохраняется без ограничений');
echo "PASS: $checks unlimited quota/transition checks (fake transport, dedicated test DB, no network)\n";
