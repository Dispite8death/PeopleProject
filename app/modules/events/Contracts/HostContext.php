<?php
declare(strict_types=1);

namespace PeopleProject\Events\Contracts;

/**
 * Граница доверия к движку ЛК: личность, полномочия и CSRF устанавливает сервер хоста.
 * Реализация не принимает user_id/роли из формы и не заменяет общую PHP-сессию.
 */
interface HostContext
{
    /**
     * Повторно получает разрешённого пользователя по явному серверному сопоставлению.
     * @return array{id:string,roles:list<string>,active:bool,directoryEnabled?:bool} id — users.id модуля, не неподтверждённый guid/email.
     * Отсутствие directoryEnabled означает true; явные null/false/иные типы не разрешают доступ.
     * @throws \PeopleProject\Events\Http\ModuleProblem 401/403/503 при отзыве доступа или отсутствии настроенного адаптера.
     * Вызывается также внутри общей транзакционной блокировки; результат должен быть актуальным.
     */
    public function viewer(): array;

    /**
     * Возвращает CSRF движка для собственной формы модуля.
     * @return string Непустой токен текущего разрешённого пользователя; не сохраняется модулем.
     * @throws \PeopleProject\Events\Http\ModuleProblem При отсутствии действующей личности/настроенного адаптера.
     */
    public function csrfToken(): string;

    /**
     * Проверяет токен по серверному контракту движка.
     * @param string $token Значение заголовка X-CSRF-Token либо скрытого поля _csrf.
     * @return void Успех не изменяет сессию; неверный токен прекращает команду.
     * @throws \PeopleProject\Events\Http\ModuleProblem 403 при неподтверждённом запросе.
     */
    public function assertCsrf(string $token): void;

    /**
     * Проверяет явно сопоставленное полномочие модуля.
     * @param string $permission events.view либо events.manageSettings; не имя роли из браузера.
     * @return bool true только при действующем разрешении движка; неизвестное право запрещено.
     */
    public function hasPermission(string $permission): bool;
}
