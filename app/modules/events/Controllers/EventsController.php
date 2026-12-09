<?php
declare(strict_types=1);

namespace PeopleProject\Events\Controllers;

use PeopleProject\Events\Contracts\HostContext;
use PeopleProject\Events\Contracts\Renderer;
use PeopleProject\Events\Http\Request;
use PeopleProject\Events\Http\Response;
use PeopleProject\Events\Http\ModuleProblem;
use PeopleProject\Events\Models\EventsModel;

/** MVC-контроллер личных приглашений; собственного входа/меню/общей сессии не создаёт. */
final class EventsController extends ModuleController
{
    /**
     * Получает модель, адаптер движка и renderer содержимого.
     * @param EventsModel $events Модель персональных приглашений поверх прежнего бизнес-сервиса.
     * @param HostContext $host Проверенная личность/CSRF/права ЛК.
     * @param Renderer $renderer Собственные partial views модуля.
     * @param string $basePath Проверенный локальный префикс, по умолчанию /events.
     * @return void Начальных запросов к БД/сети и изменений сессии нет.
     */
    public function __construct(EventsModel $events, HostContext $host, Renderer $renderer, string $basePath = '/events')
    {
        parent::__construct($host, $renderer, $basePath);
        $this->events = $events;
    }

    private readonly EventsModel $events;

    /**
     * Показывает только персонально приглашённые мероприятия.
     * @param Request $request GET; пользовательские фильтры/ID личности не поддерживаются.
     * @return Response HTML-fragment list с invitations и собственными detailUrl.
     */
    public function index(Request $request): Response
    {
        return $this->execute($request, function () use ($request): Response {
            $this->authorize($request, 'GET', 'events.view');
            $invitations = array_map(function (array $item): array {
                $item['detailUrl'] = $this->basePath . '/requests/' . rawurlencode($item['requestId']);
                return $item;
            }, $this->events->index());
            return $this->page('list', ['invitations' => $invitations]);
        });
    }

    /**
     * Показывает карточку только по собственному приглашению, включая прямую ссылку.
     * @param Request $request GET с params.requestId; владение мероприятием не даёт обхода этого условия.
     * @return Response detail либо безопасный 404/401/403; ФИО автора разрешено, общие отчёты и чужие контакты/ID не передаются.
     */
    public function detail(Request $request): Response
    {
        return $this->execute($request, function () use ($request): Response {
            $this->authorize($request, 'GET', 'events.view');
            $invitation = $this->events->detail($this->routeId($request, 'requestId'));
            return $this->page('detail', ['invitation' => $invitation,
                'responseUrl' => $this->basePath . '/invitations/' . rawurlencode($invitation['id']) . '/respond',
                'operationKey' => bin2hex(random_bytes(16))]);
        });
    }

    /**
     * Принимает согласие, резерв, отказ либо выход через общие доменные проверки.
     * @param Request $request POST params.invitationId; input.action и метаданные _csrf/operationKey.
     * @return Response JSON {ok:true,redirect} либо 303; ошибки не раскрывают чужую карточку.
     */
    public function respond(Request $request): Response
    {
        return $this->execute($request, function () use ($request): Response {
            $this->authorize($request, 'POST', 'events.view');
            $this->rejectUnknownFields($request->input, ['action', '_csrf', 'operationKey']);
            $input = ['action' => $request->input['action'] ?? null];
            if (!is_string($input['action'])) ModuleProblem::raise(422, 'VALIDATION_ERROR', 'Выберите действие участия.');
            $item = $this->events->respond($this->routeId($request, 'invitationId'), $input, $request->operationKey());
            return $this->success($request, $this->basePath . '/requests/' . rawurlencode($item['requestId']));
        });
    }
}
