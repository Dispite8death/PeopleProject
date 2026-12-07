<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/modules/events/autoload.php';

use PeopleProject\Events\Contracts\EventsGateway;
use PeopleProject\Events\Contracts\SourceSettings;
use PeopleProject\Events\Http\ModuleProblem;
use PeopleProject\Events\Http\Request;
use PeopleProject\Events\Infrastructure\CallbackHostContext;
use PeopleProject\Events\ModuleFactory;

/** @param bool $condition Проверяемая граница. @param string $message Безопасное объяснение. @return void Учитывает проверку без БД/сети. */
function independent_check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}

/** Изолированный доменный порт, не загружающий глобальные функции прежнего приложения. */
final class IndependentEventsGateway implements EventsGateway
{
    public array $lastInput = [];
    public string $lastInvitation = '';

    /** @return array Единственное синтетическое личное приглашение. */
    public function invitations(): array
    {
        return [['id' => 'own-invite', 'requestId' => 'own-event', 'response' => 'pending', 'state' => 'pending',
            'allowedActions' => ['accept', 'decline'], 'userId' => 'forbidden-person-marker', 'groupId' => 'forbidden-group-marker',
            'request' => ['id' => 'own-event', 'title' => '<b>Личное мероприятие</b>', 'description' => 'Синтетический пример',
                'location' => 'Аудитория', 'startsAt' => '2026-12-10T10:00:00Z', 'endsAt' => '2026-12-10T11:00:00Z',
                'lifecycle' => 'active', 'participantCount' => 0, 'reservedCount' => 0, 'limit' => 2]]];
    }

    /** @param string $requestId Внутренний ID. @return array Личная карточка. @throws ModuleProblem Чужое/несуществующее событие не раскрывается. */
    public function invitation(string $requestId): array
    {
        if ($requestId !== 'own-event') ModuleProblem::raise(404, 'NOT_FOUND', 'Приглашение не найдено.');
        return $this->invitations()[0];
    }

    /** @param string $invitationId ID. @param array $input Только action. @param string $operationKey Ключ повтора. @return array Синтетический результат без записи. */
    public function respond(string $invitationId, array $input, string $operationKey): array
    {
        $this->lastInvitation = $invitationId;
        $this->lastInput = $input;
        return $this->invitations()[0];
    }
}

/** Порт настроек без чтения файлов/сети; подтверждает независимость composition root от старого ядра. */
final class IndependentSourceSettings implements SourceSettings
{
    /** @return array Безопасная пустая настройка стенда. */
    public function publicSettings(): array
    {
        return ['enabled' => false, 'host' => '', 'port' => 3306, 'database' => '', 'username' => '', 'hasPassword' => false, 'tls' => true];
    }

    /** @param array $input Кандидат. @return array Не сохраняет: этот стенд закрыт для admin. */
    public function save(array $input): array
    {
        throw new RuntimeException('Settings mutation must not be reached.');
    }

    /** @param array $input Кандидат. @return array Не подключается: этот стенд закрыт для admin. */
    public function test(array $input): array
    {
        throw new RuntimeException('Source network must not be reached.');
    }
}

/** @param IndependentEventsGateway $gateway Синтетический порт. @return void Проверяет отсутствие флага отдельно от явного null/неверного типа. */
function independent_directory_cases(IndependentEventsGateway $gateway): void
{
    $cases = [[[], 200], [['directoryEnabled' => true], 200], [['directoryEnabled' => null], 401],
        [['directoryEnabled' => false], 401], [['directoryEnabled' => 0], 401], [['directoryEnabled' => 'true'], 401]];
    foreach ($cases as [$extra, $expected]) {
        $host = new CallbackHostContext(fn(): array => $extra + ['id' => 'mapped-student', 'roles' => ['student'], 'active' => true],
            fn(): string => 'host-csrf', fn(): bool => true, fn(): bool => true);
        $module = ModuleFactory::compose($gateway, $host, new IndependentSourceSettings());
        independent_check($module->handle('/events', new Request('GET'))->status === $expected, 'Absent directory flag is allowed; explicit non-true flag is denied.');
    }
}

$checks = 0;
$_SESSION = ['host_private_marker' => 'preserved'];
$originalSession = $_SESSION;
$host = new CallbackHostContext(fn(): array => ['id' => 'mapped-student', 'roles' => ['student'], 'active' => true],
    fn(): string => 'host-csrf', fn(string $token): bool => $token === 'host-csrf', fn(string $permission): bool => $permission === 'events.view');
$gateway = new IndependentEventsGateway();
$module = ModuleFactory::compose($gateway, $host, new IndependentSourceSettings(), '/account/events');
$request = new Request('GET');
$list = $module->handle('/account/events', $request);
independent_check($list->status === 200 && str_contains($list->body, '/account/events/requests/own-event'), 'Composed module renders routes without old application bootstrap.');
independent_check(!str_contains($list->body, 'forbidden-person-marker') && !str_contains($list->body, 'forbidden-group-marker'), 'Model drops forbidden identity fields from gateway DTO.');
independent_check(str_contains($list->body, '&lt;b&gt;') && !str_contains($list->body, '<b>Личное'), 'Renderer escapes event title in independent module.');
$detail = $module->handle('/account/events/requests/own-event', new Request('GET', [], ['requestId' => 'forged-event']));
independent_check($detail->status === 200 && str_contains($detail->body, '/account/events/invitations/own-invite/respond'), 'Router overwrites forged params with matched IDs.');
independent_check($module->handle('/account/events/requests/foreign-event', $request)->status === 404, 'Independent ModuleProblem maps to safe personal 404.');
independent_check($module->handle('/account/events/admin/source', $request)->status === 403, 'Admin route checks host permission before reading source settings.');
$input = ['_csrf' => 'wrong', 'action' => 'accept', 'operationKey' => 'independent-response'];
$json = ['Accept' => 'application/json'];
$failure = $module->handle('/account/events/invitations/own-invite/respond', new Request('POST', $input, [], $json));
independent_check($failure->status === 403 && $gateway->lastInput === [], 'Own CSRF failure never enters domain port.');
$input['_csrf'] = 'host-csrf';
$response = $module->handle('/account/events/invitations/own-invite/respond', new Request('POST', $input, [], $json));
independent_check($response->status === 200 && json_decode($response->body, true)['redirect'] === '/account/events/requests/own-event', 'Own mutation returns safe custom-prefix navigation.');
independent_check($gateway->lastInput === ['action' => 'accept'] && $gateway->lastInvitation === 'own-invite', 'Domain port receives no CSRF/identity metadata.');
$method = $module->handle('/account/events/requests/own-event', new Request('DELETE', [], [], $json));
independent_check($method->status === 405 && $method->headers['Allow'] === 'GET', 'Known route with wrong method returns explicit Allow.');
independent_check($module->handle('/account/events/requests/..%2fadmin', $request)->status === 404, 'Encoded path separators cannot select another action.');
independent_check(count($module->routes()) === 6 && !function_exists('problem') && !class_exists('ApiProblem', false), 'Module stays independent of global application functions/classes.');
independent_check($_SESSION === $originalSession && session_status() === PHP_SESSION_NONE, 'Module preserves host state and never opens its own session.');
independent_directory_cases($gateway);
echo "PASS: $checks independent MVC composition checks (no legacy bootstrap, DB or network)\n";
