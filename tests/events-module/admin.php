<?php
declare(strict_types=1);

use PeopleProject\Events\Contracts\SourceSettings;
use PeopleProject\Events\Controllers\AdminController;
use PeopleProject\Events\Http\Request;
use PeopleProject\Events\Http\ModuleProblem;
use PeopleProject\Events\Infrastructure\PhpRenderer;

/** Тестовый сервис без сети/диска; позволяет заметить вызов до проверки прав. */
final class EventsTestSettings implements SourceSettings
{
    public int $reads = 0;
    public int $writes = 0;
    public int $tests = 0;
    public array $lastInput = [];
    public ?ModuleProblem $failure = null;

    /** @return array Синтетические публичные настройки; секретный маркер не выводится. */
    public function publicSettings(): array
    {
        $this->reads++;
        return ['enabled' => false, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'synthetic_source', 'username' => 'reader', 'hasPassword' => true, 'tls' => true];
    }

    /** @param array $input Проверяемые поля. @return array Публичный результат без секрета. */
    public function save(array $input): array
    {
        if ($this->failure) throw $this->failure;
        $this->writes++;
        $this->lastInput = $input;
        return $this->publicSettings();
    }

    /** @param array $input Кандидат, не сохраняемый стендом. @return array Безопасные metadata с публичным кандидатом. */
    public function test(array $input): array
    {
        if ($this->failure) throw $this->failure;
        $this->tests++;
        $this->lastInput = $input;
        return ['ok' => true, 'settings' => ['host' => 'candidate.example.test'] + $this->publicSettings(), 'table' => 'lkstudent'];
    }
}

/** @return void Проверяет серверный доступ к административной форме и безопасную обработку кандидата. */
function events_admin_cases(): void
{
    $state = events_state('admin', ['admin']);
    $settings = new EventsTestSettings();
    $controller = new AdminController($settings, events_host($state), new PhpRenderer());
    events_check($controller->index(new Request('GET'))->status === 403 && $settings->reads === 0, 'No settings read occurs before administrative permission.');
    $state->admin = true;
    $form = $controller->index(new Request('GET'));
    events_check($form->status === 200 && str_contains($form->body, 'synthetic_source'), 'Authorized admin sees external source settings.');
    $request = new Request('POST', ['_csrf' => 'bad', 'password' => 'private-candidate-marker'], [], ['Accept' => 'application/json']);
    events_check($controller->save($request)->status === 403 && $settings->writes === 0, 'CSRF stops settings mutation before the storage service.');
    $input = ['_csrf' => 'synthetic-csrf-token', 'operationKey' => 'source-config-save', 'host' => 'candidate.example.test', 'password' => 'private-candidate-marker'];
    $saved = $controller->save(new Request('POST', $input, [], ['Accept' => 'application/json']));
    events_check($saved->status === 200 && $settings->writes === 1, 'Authorized administrative save reaches its service once.');
    events_check(!isset($settings->lastInput['_csrf'], $settings->lastInput['operationKey']) && $settings->lastInput['password'] === 'private-candidate-marker', 'Metadata is removed before strict source validation.');
    events_check(!str_contains($saved->body, 'private-candidate-marker'), 'Settings response never echoes candidate password.');
    $tested = $controller->test(new Request('POST', $input, [], ['Accept' => 'application/json']));
    $data = json_decode($tested->body, true);
    events_check($tested->status === 200 && !isset($data['redirect']) && isset($data['message']), 'JSON connection test preserves the unsaved form and shows a message.');
    events_check($settings->writes === 1 && $settings->tests === 1, 'Connection test does not save settings.');
    $plain = $controller->test(new Request('POST', $input));
    events_check($plain->status === 200 && str_contains($plain->body, 'candidate.example.test'), 'Plain connection test retains safe candidate fields.');
    events_check(!str_contains($plain->body, 'private-candidate-marker'), 'Plain connection test never repopulates password.');
    events_admin_input_cases($controller, $settings);
}

/** @param AdminController $controller Проверенный тестовый контроллер. @param EventsTestSettings $settings Безопасный spy без сети. @return void Проверяет границу формы/JSON и собственные доменные ошибки. */
function events_admin_input_cases(AdminController $controller, EventsTestSettings $settings): void
{
    $meta = ['_csrf' => 'synthetic-csrf-token'];
    $form = ['port' => '3306', 'enabled' => '1'] + $meta;
    $headers = ['Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8'];
    $controller->save(new Request('POST', $form, [], $headers));
    events_check($settings->lastInput === ['port' => 3306, 'enabled' => true, 'tls' => false, 'clearPassword' => false], 'HTML form casts port and includes unchecked flags as false.');
    $jsonHeaders = ['Accept' => 'application/json', 'Content-Type' => 'application/json'];
    $controller->save(new Request('POST', $form, [], $jsonHeaders));
    events_check($settings->lastInput === ['port' => '3306', 'enabled' => '1'], 'JSON types remain unchanged for strict service validation.');
    $settings->failure = new ModuleProblem(422, 'VALIDATION_ERROR', 'Проверьте поля.', ['port' => 'Ожидается целый порт.']);
    $failed = $controller->save(new Request('POST', $meta, [], $jsonHeaders));
    $data = json_decode($failed->body, true);
    events_check($failed->status === 422 && ($data['error']['fields']['port'] ?? '') === 'Ожидается целый порт.', 'Own module field failures preserve status and safe details.');
    $settings->failure = new ModuleProblem(403, 'FORBIDDEN', 'Адрес не разрешён сервером.');
    events_check($controller->test(new Request('POST', $meta, [], $jsonHeaders))->status === 403, 'Source network policy rejection is not misreported as service outage.');
    $settings->failure = null;
}
