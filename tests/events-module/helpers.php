<?php
declare(strict_types=1);

use PeopleProject\Events\Contracts\HostContext;
use PeopleProject\Events\Controllers\EventsController;
use PeopleProject\Events\Http\Request;
use PeopleProject\Events\Infrastructure\CallbackHostContext;
use PeopleProject\Events\Infrastructure\PhpRenderer;
use PeopleProject\Events\Infrastructure\WorkspaceGateway;
use PeopleProject\Events\Models\EventsModel;

/** @param bool $condition Проверяемый факт. @param string $message Безопасная причина сбоя. @return void Учитывает успешную проверку. */
function events_check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}

/** @param PDO $db Только *_test с fixture users/groups. @return void Добавляет синтетические события без реальных уведомлений. */
function events_seed(PDO $db): void
{
    foreach ([['event-one', 'teacher', 1], ['event-owned', 'outsider', null], ['event-private', 'teacher', null]] as [$id, $author, $limit]) {
        execute_sql($db, "INSERT INTO requests(id,author_id,title,description,type,location,starts_at,ends_at,audience,participant_limit,lifecycle) VALUES(?,?,?,?,'event',?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 2 DAY),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 3 DAY),'selected',?,'active')",
            [$id, $author, $id === 'event-one' ? '<script>test-only-xss</script>' : $id, 'Synthetic description', 'Synthetic room', $limit]);
        execute_sql($db, "INSERT INTO group_approvals(id,request_id,group_id,decision,decided_by)VALUES(?,?,'g1','approved','teacher')", ['approval-' . $id, $id]);
    }
    foreach ([['invite-one', 'student'], ['invite-two', 'student2']] as [$id, $user]) {
        execute_sql($db, "INSERT INTO invitations(id,request_id,user_id,group_id,response)VALUES(?,'event-one',?,'g1','pending')", [$id, $user]);
    }
}

/** @param string $id Синтетический ID пользователя модуля. @param array $roles Проверенные тестовые роли. @return object Изменяемый стенд доверенного контекста. */
function events_state(string $id = 'student', array $roles = ['student']): object
{
    return (object)['id' => $id, 'roles' => $roles, 'active' => true, 'directoryEnabled' => true, 'allowed' => true, 'admin' => false,
        'reads' => 0, 'permissionChecks' => 0, 'revokeAt' => null, 'onRead' => null];
}

/** @param object $state Только собственный тестовый серверный state. @return HostContext Callback, не читающий браузер/сессию/внешнюю сеть. */
function events_host(object $state): HostContext
{
    return new CallbackHostContext(function () use ($state): array {
        $state->reads++;
        if ($state->onRead) ($state->onRead)($state);
        $viewer = ['id' => $state->id, 'roles' => $state->roles, 'active' => $state->active];
        if (property_exists($state, 'directoryEnabled')) $viewer['directoryEnabled'] = $state->directoryEnabled;
        return $viewer;
    }, fn(): string => 'synthetic-csrf-token', fn(string $token): bool => hash_equals('synthetic-csrf-token', $token),
    function (string $permission) use ($state): bool {
        $state->permissionChecks++;
        if ($state->revokeAt !== null && $state->permissionChecks >= $state->revokeAt) $state->allowed = false;
        return $permission === 'events.view' ? $state->allowed : ($permission === 'events.manageSettings' && $state->admin);
    });
}

/** @param PDO $db Изолированная доменная БД. @param HostContext $host Тестовый контекст. @return EventsController Контроллер с настоящими моделями/представлениями. */
function events_controller(PDO $db, HostContext $host): EventsController
{
    return new EventsController(new EventsModel(new WorkspaceGateway($db, $host)), $host, new PhpRenderer());
}

/** @param string $id ID приглашения. @param string $action Действие участия. @param string $key Устойчивый ключ теста. @param array $extra Дополнительные поля для негативных проверок. @return Request POST собственной формы в JSON-режиме. */
function events_post(string $id, string $action, string $key, array $extra = []): Request
{
    return new Request('POST', $extra + ['_csrf' => 'synthetic-csrf-token', 'operationKey' => $key, 'action' => $action],
        ['invitationId' => $id], ['Accept' => 'application/json']);
}
