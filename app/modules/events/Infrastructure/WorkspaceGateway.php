<?php
declare(strict_types=1);

namespace PeopleProject\Events\Infrastructure;

use PeopleProject\Events\Contracts\HostContext;
use PeopleProject\Events\Contracts\EventsGateway;
use PDO;
use WorkspaceService;

require_once dirname(__DIR__, 3) . '/backend/service.php';

/**
 * Адаптирует проверенное ядро к личности ЛК без собственной авторизации и новых копий ПДн.
 * Текущая доменная проекция users/user_roles ещё необходима; политика ID-only отдельно не внедряется.
 */
final class WorkspaceGateway implements EventsGateway
{
    /**
     * Связывает отдельную БД модуля с серверным адаптером движка.
     * @param PDO $db БД мероприятий; не внешняя lkstudent и не БД 1С.
     * @param HostContext $host Проверенная личность и полномочия движка; session-поля не угадываются.
     * @return void Соединение/сессия не создаются; начальных SQL/сетевых запросов нет.
     */
    public function __construct(private readonly PDO $db, private readonly HostContext $host) {}

    /**
     * Находит только собственные приглашения уже проверенного пользователя.
     * @return list<array<string,mixed>> DTO существующего invitationView(); наружу сокращает EventsModel.
     * @throws \ApiProblem При отсутствии текущего разрешённого пользователя.
     */
    public function invitations(): array
    {
        $service = $this->service();
        $items = \rows($this->db, 'SELECT * FROM invitations WHERE user_id=? ORDER BY id', [$service->viewer['id']]);
        return array_map(fn(array $item): array => $this->withAuthorName($service->invitationView($item)), $items);
    }

    /**
     * Разрешает карточку только через персональное приглашение, независимо от авторства/представительства.
     * @param string $requestId Внутренний ID мероприятия из маршрута; не внешний guid студента.
     * @return array<string,mixed> Только собственное приглашение, без отчёта автора и списка других студентов.
     * @throws \ApiProblem 404 при отсутствии личного приглашения, в том числе у автора события.
     */
    public function invitation(string $requestId): array
    {
        $service = $this->service();
        $item = \row($this->db, 'SELECT * FROM invitations WHERE request_id=? AND user_id=?', [$requestId, $service->viewer['id']]);
        if (!$item) \problem(404, 'NOT_FOUND', 'Приглашение не найдено.');
        return $this->withAuthorName($service->invitationView($item));
    }

    /**
     * Выполняет прежнюю команду ответа с повторной проверкой хоста внутри общей блокировки.
     * @param string $invitationId Внутренний ID собственного invitations из маршрута.
     * @param array{action:string} $input Только action; метаданные CSRF/ключа удалены контроллером.
     * @param string $operationKey Устойчивый Idempotency-Key; не токен авторизации.
     * @return array<string,mixed> Итог прежнего respond() с резервом/лимитами и очередью уведомлений.
     * @throws \ApiProblem При чужом приглашении, отзыве доступа, конфликте ключа/состояния/времени.
     */
    public function respond(string $invitationId, array $input, string $operationKey): array
    {
        $service = $this->service();
        $signature = hash('sha256', 'portal-events/respond ' . $invitationId . ' ' . json_encode($input, JSON_THROW_ON_ERROR));
        $result = $service->command($operationKey, $signature, 200, fn(): array => $service->respond($invitationId, $input));
        return $this->withAuthorName($result['data']);
    }

    /**
     * Добавляет только отображаемое ФИО автора после проверки персонального приглашения.
     * @param array $view Доверенный invitationView с request.authorId; ID не берётся из формы.
     * @return array То же приглашение с request.authorName [ПДн]; UUID 1С и контакты не читаются.
     * @throws \PDOException При ошибке собственной БД; внешняя БД/сеть не открываются.
     */
    private function withAuthorName(array $view): array
    {
        $author = \row($this->db, 'SELECT name FROM users WHERE id=?', [$view['request']['authorId']]);
        $view['request']['authorName'] = $author['name'] ?? '';
        return $view;
    }

    /**
     * Сверяет явное сопоставление хоста с текущей локальной проекцией доступа.
     * @return array{id:string,roles:list<string>,active:bool,directoryEnabled:bool} Минимальный viewer без ФИО/email.
     * У хоста directoryEnabled может отсутствовать; явный null/false/иной тип отклоняется.
     * @throws \ApiProblem 401 при неактивной/отозванной личности; 403 при отсутствии разрешённых ролей.
     * Читает только users(id/флаги) и user_roles. Email/guid не используются для автоматической привязки.
     */
    public function verifiedViewer(): array
    {
        $claimed = $this->host->viewer();
        if (!$this->host->hasPermission('events.view')) \problem(403, 'FORBIDDEN', 'Доступ к мероприятиям отозван.');
        if (!is_string($claimed['id'] ?? null) || $claimed['id'] === '' || strlen($claimed['id']) > 36
            || !is_array($claimed['roles'] ?? null) || !array_is_list($claimed['roles'])
            || ($claimed['active'] ?? false) !== true
            || (array_key_exists('directoryEnabled', $claimed) && $claimed['directoryEnabled'] !== true)) {
            \problem(401, 'UNAUTHORIZED', 'Необходимо подтвердить доступ в личном кабинете.');
        }
        foreach ($claimed['roles'] as $role) {
            if (!is_string($role)) \problem(403, 'FORBIDDEN', 'Полномочия пользователя не согласованы.');
        }
        $user = \row($this->db, 'SELECT id,active,directory_enabled FROM users WHERE id=?', [$claimed['id']]);
        if (!$user || !(bool)$user['active'] || !(bool)$user['directory_enabled']) {
            \problem(401, 'UNAUTHORIZED', 'Учётная запись модуля неактивна или отключена.');
        }
        $local = array_column(\rows($this->db, 'SELECT role FROM user_roles WHERE user_id=? ORDER BY role', [$user['id']]), 'role');
        $roles = array_values(array_intersect($claimed['roles'], $local));
        if (!$roles) \problem(403, 'FORBIDDEN', 'Недостаточно согласованных полномочий.');
        return ['id' => $user['id'], 'roles' => $roles, 'active' => true, 'directoryEnabled' => true];
    }

    /**
     * Создаёт сервис с повторяемым серверным resolver, сохраняя прежние транзакционные проверки.
     * @return WorkspaceService Сервис без открытия/очистки сессии и без обращения к CAS.
     * @throws \ApiProblem При недействующей личности хоста или локальной проекции.
     */
    private function service(): WorkspaceService
    {
        return new WorkspaceService($this->db, $this->verifiedViewer(), fn(PDO $db): array => $this->verifiedViewer());
    }
}
