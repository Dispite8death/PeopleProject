<?php
declare(strict_types=1);

/** @param PDO $db Изолированная БД. @return void Проверяет повторную авторизацию под блокировкой и прежнюю механику резерва. */
function events_business_cases(PDO $db): void
{
    $revoked = events_state();
    $revoked->revokeAt = 3;
    $controller = events_controller($db, events_host($revoked));
    events_check($controller->respond(events_post('invite-one', 'accept', 'revoked-permission'))->status === 403, 'Permission revoked after controller guard is rechecked inside command.');
    events_check(row($db, "SELECT response FROM invitations WHERE id='invite-one'")['response'] === 'pending', 'Revoked permission never changes participation.');
    $changedRoles = events_state();
    $changedRoles->onRead = function (object $state): void { if ($state->reads >= 3) $state->roles = []; };
    events_check(events_controller($db, events_host($changedRoles))->respond(events_post('invite-one', 'accept', 'revoked-role'))->status === 403, 'Host role revocation is rechecked under the common lock.');
    $changedDirectory = events_state();
    $changedDirectory->onRead = function (object $state): void { if ($state->reads >= 3) $state->directoryEnabled = null; };
    events_check(events_controller($db, events_host($changedDirectory))->respond(events_post('invite-one', 'accept', 'null-directory-lock'))->status === 401, 'Explicit null directory flag is rejected on the fresh locked identity check.');
    events_check(row($db, "SELECT response FROM invitations WHERE id='invite-one'")['response'] === 'pending', 'Malformed directory flag under lock never changes participation.');
    execute_sql($db, "UPDATE users SET directory_enabled=0 WHERE id='student'");
    events_check(events_controller($db, events_host(events_state()))->index(new \PeopleProject\Events\Http\Request('GET'))->status === 401, 'Directory-disabled local projection is not bypassed by host identity.');
    execute_sql($db, "UPDATE users SET directory_enabled=1 WHERE id='student'");
    $state = events_state();
    $controller = events_controller($db, events_host($state));
    $accepted = $controller->respond(events_post('invite-one', 'accept', 'accepted-once'));
    events_check($accepted->status === 200 && json_decode($accepted->body, true)['redirect'] === '/events/requests/event-one', 'Accepted response returns only local module navigation.');
    events_check($state->reads >= 3, 'Trusted viewer is read again during command, not only in controller.');
    $repeat = $controller->respond(events_post('invite-one', 'accept', 'accepted-once'));
    events_check($repeat->status === 200 && row($db, "SELECT response FROM invitations WHERE id='invite-one'")['response'] === 'accepted', 'Exact duplicate command is safe.');
    events_check($controller->respond(events_post('invite-one', 'withdraw', 'accepted-once'))->status === 409, 'Same key with another action conflicts.');
    $student2 = events_controller($db, events_host(events_state('student2', ['student', 'leader'])));
    events_check($student2->respond(events_post('invite-two', 'accept', 'full-capacity'))->status === 409, 'Existing capacity limit remains enforced.');
    events_check($student2->respond(events_post('invite-two', 'reserve', 'reserve-once'))->status === 200, 'Second student explicitly joins reserve.');
    events_check(row($db, "SELECT response FROM invitations WHERE id='invite-two'")['response'] === 'reserved', 'Reserve is separate from accepted participation.');
    events_check($controller->respond(events_post('invite-one', 'withdraw', 'withdraw-once'))->status === 200, 'Accepted participant can withdraw before event start.');
    events_check(row($db, "SELECT response FROM invitations WHERE id='invite-two'")['response'] === 'accepted', 'Existing FIFO reserve auto-promotion remains active.');
    events_check($controller->respond(events_post('invite-one', 'accept', 'no-return-after-withdraw'))->status === 409, 'Withdrawn student cannot enroll again.');
    $plain = new \PeopleProject\Events\Http\Request('POST', ['_csrf' => 'synthetic-csrf-token', 'operationKey' => 'plain-form-withdraw', 'action' => 'withdraw'], ['invitationId' => 'invite-two']);
    $redirect = $student2->respond($plain);
    events_check($redirect->status === 303 && $redirect->headers['Location'] === '/events/requests/event-one', 'Form without JavaScript uses local POST/redirect/GET.');
}

/** @param PDO $db Только выделенная *_test БД. @return void Проверяет собственную границу WorkspaceService независимо от gateway. */
function events_core_identity_cases(PDO $db): void
{
    $viewer = ['id' => 'student', 'roles' => ['student'], 'active' => true];
    $ran = 0;
    $operation = function () use (&$ran): array { $ran++; return ['ok' => true]; };
    $service = new WorkspaceService($db, $viewer, fn(): array => $viewer);
    $service->command('directory-absent-default', hash('sha256', 'directory absent'), 200, $operation);
    events_check($ran === 1, 'Missing directory flag preserves legacy-compatible default access.');
    foreach ([null, false, 0, 'true'] as $index => $value) {
        $candidate = ['directoryEnabled' => $value] + $viewer;
        $service = new WorkspaceService($db, $viewer, fn(): array => $candidate);
        try {
            $service->command('directory-malformed-' . $index, hash('sha256', 'directory malformed ' . $index), 200, $operation);
            events_check(false, 'Explicit malformed directory flag must fail.');
        } catch (ApiProblem $error) {
            events_check($error->status === 401 && $ran === 1 && !$db->inTransaction(), 'Core locked identity check rejects malformed directory flag and rolls back before operation.');
        }
    }
}
