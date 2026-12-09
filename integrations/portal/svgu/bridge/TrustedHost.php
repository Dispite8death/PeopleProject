<?php
declare(strict_types=1);

namespace PeopleProject\Svgu\Bridge;

use PeopleProject\Events\Contracts\HostContext;
use PeopleProject\Events\Http\ModuleProblem;

/** Никакие session.authorized/zachetka/user сами по себе не превращаются в доверенную личность. */
final class TrustedHost implements HostContext
{
    /**
     * Сохраняет callbacks оператора; null оставляет соответствующую границу закрытой.
     * @param array<string,mixed> $config Проверенный серверный конфиг, не тело запроса.
     * @param SessionCsrf $csrf Изолированное хранилище собственных CSRF-токенов.
     * @return void Не вызывает callbacks, не открывает сессию/БД.
     */
    public function __construct(private readonly array $config, private readonly SessionCsrf $csrf) {}

    /**
     * Снова вызывает явно установленный владельцем resolver, в том числе под доменной блокировкой.
     * @return array{id:string,roles:list<string>,active:bool,directoryEnabled?:bool} Явная локальная проекция.
     * @throws ModuleProblem 401 при null/неподтверждённом субъекте; внешние guid/email не связывает автоматически.
     */
    public function viewer(): array
    {
        $resolver = $this->config['trustedIdentityResolver'] ?? null;
        $viewer = is_callable($resolver) ? $resolver() : null;
        if (!is_array($viewer) || !is_string($viewer['id'] ?? null)
            || !preg_match('/^[A-Za-z0-9_-]{1,36}$/D', $viewer['id']) || ($viewer['active'] ?? null) !== true
            || !is_array($viewer['roles'] ?? null) || !array_is_list($viewer['roles']) || !$viewer['roles']
            || (array_key_exists('directoryEnabled', $viewer) && $viewer['directoryEnabled'] !== true)) {
            ModuleProblem::raise(401, 'UNAUTHORIZED', 'Необходимо подтвердить доступ в личном кабинете.');
        }
        foreach ($viewer['roles'] as $role) {
            if (!is_string($role) || $role === '') ModuleProblem::raise(401, 'UNAUTHORIZED', 'Полномочия личного кабинета не подтверждены.');
        }
        return array_intersect_key($viewer, array_flip(['id', 'roles', 'active', 'directoryEnabled']));
    }

    /** @return string Собственный CSRF текущего субъекта; меняет только session.peopleproject_events. @throws ModuleProblem Нет доверенной личности/сессии. */
    public function csrfToken(): string
    {
        return $this->csrf->token($this->viewer()['id']);
    }

    /** @param string $token Токен собственной формы. @return void Проверяет текущую личность повторно. @throws ModuleProblem 401/403/503. */
    public function assertCsrf(string $token): void
    {
        $this->csrf->verify($token, $this->viewer()['id']);
    }

    /**
     * Разрешает только персональный раздел через точный true callback; административные веб-действия не подключены.
     * @param string $permission events.view; неизвестные/административные разрешения всегда false.
     * @return bool Разрешение не зависит от полей формы, имени пользователя или простого auth-флага.
     */
    public function hasPermission(string $permission): bool
    {
        if ($permission !== 'events.view') return false;
        $resolver = $this->config['permissionResolver'] ?? null;
        return is_callable($resolver) && $resolver($permission, $this->viewer()) === true;
    }
}
