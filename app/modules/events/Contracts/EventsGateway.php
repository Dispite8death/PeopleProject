<?php
declare(strict_types=1);

namespace PeopleProject\Events\Contracts;

/** Контракт доменных операций; позволяет заменить legacy-адаптер без изменения MVC-контроллера/представления. */
interface EventsGateway
{
    /**
     * Выбирает приглашения только текущего проверенного пользователя хоста.
     * @return list<array<string,mixed>> Приглашения с request; общий каталог/чужие записи недопустимы.
     * @throws \PeopleProject\Events\Http\ModuleProblem При недействующей личности или запрете доступа.
     * @throws \ApiProblem Эквивалентная ошибка только при использовании прежнего WorkspaceGateway.
     */
    public function invitations(): array;

    /**
     * Разрешает карточку только по персональному приглашению.
     * @param string $requestId Внутренний ID мероприятия, не ID студента/внешний guid.
     * @return array<string,mixed> Собственное приглашение; авторство/роль представителя не заменяет его.
     * @throws \PeopleProject\Events\Http\ModuleProblem 404, если текущий пользователь не приглашён.
     * @throws \ApiProblem Эквивалентная ошибка только прежнего адаптера.
     */
    public function invitation(string $requestId): array;

    /**
     * Сохраняет ответ с общей транзакцией, перепроверкой прав и защитой повтора.
     * @param string $invitationId ID персонального приглашения.
     * @param array{action:string} $input accept/reserve/decline/withdraw; другие поля отклоняются контроллером.
     * @param string $operationKey Ключ идемпотентности команды, не секрет.
     * @return array<string,mixed> Собственное приглашение после согласованной бизнес-операции.
     * @throws \PeopleProject\Events\Http\ModuleProblem При чужом приглашении, отзыве доступа или конфликте доменных правил.
     * @throws \ApiProblem Эквивалентная ошибка только прежнего адаптера.
     */
    public function respond(string $invitationId, array $input, string $operationKey): array;
}
