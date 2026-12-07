<?php
declare(strict_types=1);

use PeopleProject\Events\Http\Request;
use PeopleProject\Events\Http\Response;
use PeopleProject\Events\Infrastructure\CallbackHostContext;
use PeopleProject\Events\Infrastructure\WorkspaceGateway;
use PeopleProject\Events\Models\EventsModel;

/** @param PDO $db Изолированная БД. @return void Проверяет отсутствие чужих карточек и опасного смешения с сессией ЛК. */
function events_privacy_cases(PDO $db): void
{
    $state = events_state();
    $host = events_host($state);
    $controller = events_controller($db, $host);
    $response = $controller->index(new Request('GET', ['user_id' => 'outsider']));
    events_check($response->status === 200 && str_contains($response->body, 'event-one'), 'Personal index renders own invitation despite forged query identity.');
    events_check(!str_contains($response->body, 'event-private') && !str_contains($response->body, 'event-owned'), 'Index excludes all uninvited events server-side.');
    events_check(!str_contains($response->body, '<script>test-only-xss</script>') && str_contains($response->body, '&lt;script&gt;'), 'Personal HTML escapes untrusted event titles.');
    events_check(!str_contains(strtolower($response->body), '<html') && !str_contains($response->body, 'name="password"'), 'View contains no standalone shell/login.');
    $own = $controller->detail(new Request('GET', [], ['requestId' => 'event-one']));
    events_check($own->status === 200 && str_contains($own->body, '/events/invitations/invite-one/respond'), 'Invited student opens own detail with own response URL.');
    foreach (['event-private', 'unknown-event', 'event-owned'] as $id) {
        events_check($controller->detail(new Request('GET', [], ['requestId' => $id]))->status === 404, 'Direct uninvited detail does not reveal an event.');
    }
    $outsider = events_controller($db, events_host(events_state('outsider')));
    events_check($outsider->detail(new Request('GET', [], ['requestId' => 'event-owned']))->status === 404, 'Former event author without invitation has no student detail bypass.');
    events_check($outsider->detail(new Request('GET', [], ['requestId' => 'event-one']))->status === 404, 'Other student cannot open an invited student event.');
    events_check($controller->respond(events_post('invite-two', 'accept', 'foreign-invitation'))->status === 404, 'Other personal invitation cannot be answered.');
    events_check($controller->respond(events_post('invite-one', 'accept', 'forged-identity', ['userId' => 'student2']))->status === 422, 'Body identity injection is rejected before mutation.');
    events_check($controller->respond(events_post('invite-one', 'accept', 'csrf-rejected', ['_csrf' => 'invalid']))->status === 403, 'Wrong CSRF prevents participation mutation.');
    events_check($controller->index(new Request('POST'))->status === 405, 'Wrong action method is rejected.');
    $model = new EventsModel(new WorkspaceGateway($db, $host));
    $item = $model->detail('event-one');
    events_check(!isset($item['userId'], $item['groupId']) && !isset($item['request']['groupIds'], $item['request']['authorId']), 'Compact DTO drops identity and other group IDs.');
    events_check(!isset($item['request']['groupDecisionCounts']) && !str_contains(json_encode($item), '@example.test'), 'Compact DTO omits aggregate group decisions and emails.');
    $missing = new CallbackHostContext(fn() => throw new RuntimeException('private-host-contract-marker'), fn() => '', fn() => false, fn() => false);
    $failure = events_controller($db, $missing)->index(new Request('GET', [], [], ['Accept' => 'application/json']));
    events_check($failure->status === 503 && !str_contains($failure->body, 'private-host-contract-marker'), 'Unconfigured host fails closed without exposing server details.');
    $state->active = false;
    events_check($controller->index(new Request('GET'))->status === 401, 'Inactive host identity is rejected.');
    foreach (["//example.test", "/\\example.test", "/events\r\nX-Injected: true"] as $path) {
        try { Response::redirect($path); events_check(false, 'Unsafe redirect must fail.'); }
        catch (InvalidArgumentException) { events_check(true, 'Unsafe redirect rejected.'); }
    }
}
