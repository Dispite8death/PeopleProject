<?php
declare(strict_types=1);
/** Значимые direct/legacy сценарии только в собственной rollback-транзакции loopback *_test; сеть не отправляется. */
if (PHP_SAPI !== 'cli' || !getenv('POKEMON_CONFIG')) exit(1);
require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/backend/service.php';
require_once dirname(__DIR__) . '/API/V1/student-tasks.php';
require_once __DIR__ . '/direct-group-invitations-fixture.php';
$config = app_config();
if ($config['database']['host'] !== '127.0.0.1' || (int)$config['database']['port'] !== 13327 || !str_ends_with($config['database']['name'], '_test')
    || $config['mail']['enabled'] || $config['max']['enabled']) throw new RuntimeException('Use isolated loopback:13327 *_test with mail/MAX disabled.');
$db = database();
$checks = 0;
/** @return void Считает проверенный результат, не выводя данные/секреты подключения. */
function direct_check(bool $ok, string $message): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    ++$checks;
}
/** @return void Проверяет отказ с заданным статусом, не маскирует неожиданные исключения. */
function direct_error(callable $operation, int $status): void
{
    try { $operation(); }
    catch (ApiProblem $error) { direct_check($error->status === $status, 'Unexpected status ' . $error->status); return; }
    throw new RuntimeException('Expected rejection');
}
/** @return string Собственное ID приглашения; ID чужих/настоящих пользователей не используются. */
function direct_invitation(PDO $db, string $request, string $student): string
{
    return row($db, 'SELECT id FROM invitations WHERE request_id=? AND user_id=?', [$request, $student])['id'];
}

$db->beginTransaction();
try {
    row($db, 'SELECT id FROM command_mutex WHERE id=1 FOR UPDATE');
    $ids = direct_test_fixture($db);
    $author = direct_test_service($db, $ids['author']);
    $students = [];
    foreach (['a', 'b', 'c', 'outsider', 'leader'] as $name) $students[$name] = direct_test_service($db, $ids[$name]);
    $input = direct_test_input($ids['group']);
    direct_check($author->directGroupIds([$ids['empty'], $ids['group']]) === [$ids['group']], 'Readiness must use real active student composition, not responsible/status');
    direct_error(fn() => $author->createDirect($input + ['workflow' => 'approval'], [$ids['group']]), 422);
    direct_error(fn() => $author->createDirect(array_replace($input, ['groupIds' => [$ids['outside']]]), [$ids['group']]), 422);
    direct_error(fn() => $students['a']->createDirect($input, [$ids['group']]), 403);
    direct_error(fn() => $author->createDirect(array_replace($input, ['startsAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 60)]), [$ids['group']]), 422);
    $created = $author->createDirect($input, [$ids['group'], $ids['empty']]);
    $id = $created['id'];
    direct_check($created['workflow'] === 'direct' && $created['recruitment'] === 'open', 'Direct mode must open recruitment immediately');
    direct_check((int)row($db, 'SELECT COUNT(*) n FROM invitations WHERE request_id=?', [$id])['n'] === 3, 'Only three active directory-enabled student members are invited, duplicate group ignored');
    $registry = row($db, 'SELECT * FROM group_approvals WHERE request_id=?', [$id]);
    direct_check($registry['decision'] === 'approved' && $registry['decided_by'] === null && $registry['decided_role'] === null && $registry['decided_at'] === null, 'Technical registry must not invent a responsible decision');
    direct_check((int)row($db, "SELECT COUNT(*) n FROM notifications WHERE request_id=? AND event_key LIKE 'approval:%'", [$id])['n'] === 0, 'Direct workflow emitted an approval notification');
    direct_check((int)row($db, 'SELECT COUNT(*) n FROM notifications WHERE request_id=?', [$id])['n'] === 3, 'Each invited student must get exactly one initial notice');
    direct_error(fn() => $author->decide($registry['id'], ['decision' => 'approved']), 404);
    direct_check($author->approvalView($registry)['allowedActions'] === [], 'Direct technical registry exposes approval buttons');
    execute_sql($db, 'UPDATE study_groups SET curator_id=? WHERE id=?', [$ids['outsider'], $ids['group']]);
    direct_error(fn() => $students['outsider']->detail($id), 404);
    direct_check($students['outsider']->workspace()['approvals'] === [], 'Accidental later responsible must not see technical approvals');
    direct_error(fn() => $students['outsider']->respond(direct_invitation($db, $id, $ids['a']), ['action' => 'accept']), 404);
    $accepted = $students['a']->respond(direct_invitation($db, $id, $ids['a']), ['action' => 'accept']);
    direct_check($accepted['response'] === 'accepted', 'Direct personal accept failed without group decision');
    direct_error(fn() => $students['b']->respond(direct_invitation($db, $id, $ids['b']), ['action' => 'accept']), 409);
    $reserved = $students['b']->respond(direct_invitation($db, $id, $ids['b']), ['action' => 'reserve']);
    direct_check($reserved['response'] === 'reserved' && $reserved['reservationPosition'] === 1, 'Direct reserve position missing');
    $reserved = $students['c']->respond(direct_invitation($db, $id, $ids['c']), ['action' => 'reserve']);
    direct_check($reserved['reservationPosition'] === 2, 'Direct reserve must preserve FIFO');
    $students['b']->respond(direct_invitation($db, $id, $ids['b']), ['action' => 'withdraw']);
    direct_error(fn() => $students['b']->respond(direct_invitation($db, $id, $ids['b']), ['action' => 'accept']), 409);
    $students['a']->respond(direct_invitation($db, $id, $ids['a']), ['action' => 'withdraw']);
    direct_check(row($db, 'SELECT response FROM invitations WHERE request_id=? AND user_id=?', [$id, $ids['c']])['response'] === 'accepted', 'FIFO did not skip withdrawn reserve and auto-promote next student');
    direct_error(fn() => $students['a']->respond(direct_invitation($db, $id, $ids['a']), ['action' => 'accept']), 409);
    updateRequest($author, $id, ['location' => 'Другая тестовая аудитория']);
    $cancelled = changeRequestLifecycle($author, $id, 'cancel');
    direct_check($cancelled['lifecycle'] === 'cancelled', 'Direct cancellation failed');
    direct_check((int)row($db, 'SELECT COUNT(*) n FROM notifications WHERE request_id=? AND user_id=?', [$id, $ids['outsider']])['n'] === 0, 'Direct full/update/cancel notified an uninvited accidental representative');
    direct_error(fn() => $students['c']->respond(direct_invitation($db, $id, $ids['c']), ['action' => 'withdraw']), 409);
    $all = $author->createDirect(array_replace($input, ['audience' => 'all']), [$ids['group'], $ids['empty']]);
    direct_check($all['groupIds'] === [$ids['group']], 'All audience escaped source catalogue or included an empty group');
    $freeInput = array_replace($input, ['audience' => 'free', 'startsAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 4 * 86400), 'endsAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 4 * 86400 + 3600)]);
    direct_error(fn() => $author->createDirect($freeInput, [$ids['group']]), 503);
    direct_test_calendar($db, $ids);
    direct_check(schedule_availability($db, $ids['group'], $freeInput['startsAt'], $freeInput['endsAt'])['status'] === 'unknown', 'Legacy draft rule changed');
    $availability = $author->availabilityDirect(array_intersect_key($freeInput, array_flip(['startsAt', 'endsAt'])), [$ids['group']]);
    direct_check($availability['hasKnownSchedule'] && $availability['eligibleGroupIds'] === [$ids['group']], 'Direct draft group with a published calendar not available');
    $free = $author->createDirect($freeInput, [$ids['group']]);
    direct_check(count($students['a']->invitationView(row($db, 'SELECT * FROM invitations WHERE request_id=? AND user_id=?', [$free['id'], $ids['a']]))['allowedActions']) > 0, 'Direct free invitation view still requires active group status');
    $students['a']->respond(direct_invitation($db, $free['id'], $ids['a']), ['action' => 'accept']);
    $students['c']->respond(direct_invitation($db, $free['id'], $ids['c']), ['action' => 'reserve']);
    $students['a']->respond(direct_invitation($db, $free['id'], $ids['a']), ['action' => 'withdraw']);
    direct_check(row($db, 'SELECT response FROM invitations WHERE request_id=? AND user_id=?', [$free['id'], $ids['c']])['response'] === 'accepted', 'Direct free promotion still requires active group status');
    $legacy = $author->create(array_replace($input, ['groupIds' => [$ids['legacy']]]));
    direct_check($legacy['workflow'] === 'approval' && (int)row($db, 'SELECT COUNT(*) n FROM invitations WHERE request_id=?', [$legacy['id']])['n'] === 0, 'Legacy create no longer waits for representative');
    $approval = row($db, 'SELECT id FROM group_approvals WHERE request_id=?', [$legacy['id']]);
    $students['leader']->decide($approval['id'], ['decision' => 'approved']);
    direct_check((int)row($db, 'SELECT COUNT(*) n FROM invitations WHERE request_id=?', [$legacy['id']])['n'] === 1, 'Legacy responsible approval stopped inviting students');
    echo "PASS: $checks direct group workflow checks (synthetic rollback *_test only)\n";
} finally {
    if ($db->inTransaction()) $db->rollBack();
}
