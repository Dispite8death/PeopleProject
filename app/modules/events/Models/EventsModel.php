<?php
declare(strict_types=1);

namespace PeopleProject\Events\Models;

use PeopleProject\Events\Contracts\EventsGateway;

/** Модель студенческого представления: сохраняет только разрешённые поля своего приглашения. */
final class EventsModel
{
    /**
     * Принимает адаптер проверенного бизнес-сервиса.
     * @param EventsGateway $gateway Доменный адаптер личности/приглашений; источник lkstudent подключается отдельно.
     * @return void БД/сеть и глобальная сессия не изменяются.
     */
    public function __construct(private readonly EventsGateway $gateway) {}

    /**
     * Возвращает собственный список, не общий каталог мероприятий с клиентской фильтрацией.
     * @return list<array<string,mixed>> Компактные invitation DTO без groupIds/отчёта автора/контактов.
     * @throws \PeopleProject\Events\Http\ModuleProblem|\ApiProblem При недействующей личности или отсутствии прав проекции.
     */
    public function index(): array
    {
        return array_map($this->compact(...), $this->gateway->invitations());
    }

    /**
     * Возвращает карточку исключительно по персональному приглашению.
     * @param string $requestId Внутренний ID мероприятия из маршрутизатора.
     * @return array<string,mixed> Компактное собственное приглашение; существование чужого события не раскрывается.
     * @throws \PeopleProject\Events\Http\ModuleProblem|\ApiProblem 404, если текущий студент не приглашён.
     */
    public function detail(string $requestId): array
    {
        return $this->compact($this->gateway->invitation($requestId));
    }

    /**
     * Изменяет участие через существующую транзакционную механику.
     * @param string $invitationId ID приглашения, не ID пользователя/мероприятия.
     * @param array{action:string} $input accept/reserve/decline/withdraw; неизвестные поля отклонены контроллером.
     * @param string $operationKey Стабильный ключ повторной отправки этой команды.
     * @return array<string,mixed> Обновлённое компактное приглашение.
     * @throws \PeopleProject\Events\Http\ModuleProblem|\ApiProblem При отказе доменных правил или повторной проверки личности.
     */
    public function respond(string $invitationId, array $input, string $operationKey): array
    {
        return $this->compact($this->gateway->respond($invitationId, $input, $operationKey));
    }

    /**
     * Выбирает явный allowlist полей для студенческого браузера.
     * @param array<string,mixed> $item DTO invitationView() только после проверки владельца на сервере.
     * @return array<string,mixed> Содержание/счётчики и ФИО автора [ПДн]; без его ID/UUID 1С/контактов и чужих групп.
     */
    private function compact(array $item): array
    {
        $keys = ['id', 'requestId', 'response', 'state', 'reservationPosition', 'reservedAt', 'allowedActions'];
        $requestKeys = ['id', 'title', 'description', 'type', 'location', 'authorName', 'startsAt', 'endsAt', 'limit',
            'lifecycle', 'recruitment', 'status', 'participantCount', 'reservedCount', 'needsRefill'];
        $result = array_intersect_key($item, array_fill_keys($keys, true));
        $result['request'] = array_intersect_key($item['request'], array_fill_keys($requestKeys, true));
        return $result;
    }
}
