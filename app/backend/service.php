<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/max-link.php';
require_once __DIR__ . '/analytics.php';
require_once __DIR__ . '/schedule.php';


require_once __DIR__ . '/workspace/transaction.php';
require_once __DIR__ . '/workspace/catalogue.php';
require_once __DIR__ . '/workspace/views.php';
require_once __DIR__ . '/workspace/workspace.php';
require_once __DIR__ . '/workspace/availability.php';
require_once __DIR__ . '/workspace/creation.php';
require_once __DIR__ . '/workspace/direct-creation.php';
require_once __DIR__ . '/workspace/direct-availability.php';
require_once __DIR__ . '/workspace/approval.php';
require_once __DIR__ . '/workspace/participation.php';
require_once __DIR__ . '/workspace/reserve.php';

/** Фасад бизнес-операций. Методы распределены по механикам, состояние db/viewer общее. */
final class WorkspaceService
{
    /** @var ?Closure(PDO):array Серверный адаптер повторной авторизации; null сохраняет прежнюю сессию приложения. */
    private readonly ?Closure $identityResolver;

    use WorkspaceTransaction;
    use WorkspaceCatalogue;
    use WorkspaceViews;
    use WorkspaceWorkspace;
    use WorkspaceAvailability;
    use WorkspaceCreation;
    use WorkspaceDirectCreation;
    use WorkspaceDirectAvailability;
    use WorkspaceApproval;
    use WorkspaceParticipation;
    use WorkspaceReserve;

    /**
     * Связывает сервис с PDO и доверенным текущим пользователем; сама инициализация не изменяет БД.
     *
     * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
     *
     * @param PDO $db Соединение PDO с отдельной БД платформы; пароли внешних систем здесь не хранятся.
     * @param array $viewer Проверенная учётка: id, name, email, roles, groupId и active; роли не берутся из тела запроса.
     * @param ?callable(PDO):array $identityResolver Необязательная повторная проверка доверенной личности хоста под блокировкой. null использует current_user().
     * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
     */
    public function __construct(public readonly PDO $db, public array $viewer, ?callable $identityResolver = null)
    {
        $this->identityResolver = $identityResolver === null ? null : Closure::fromCallable($identityResolver);
    }

    /**
     * Повторно проверяет личность непосредственно перед доменной командой.
     * @return array Доверенная активная учётка; роли актуализирует серверный адаптер либо current_user().
     * Необязательный directoryEnabled при отсутствии разрешён; явный null/false/иной тип отклоняется.
     * @throws ApiProblem 401 при отсутствии активности/разрешения; ошибки адаптера не раскрываются клиенту.
     * Вызывается command() после SELECT FOR UPDATE; модуль не читает и не меняет сессию хоста.
     */
    public function refreshViewer(): array
    {
        $viewer = $this->identityResolver === null ? current_user($this->db) : ($this->identityResolver)($this->db);
        if (!is_array($viewer) || !is_string($viewer['id'] ?? null) || $viewer['id'] === ''
            || !is_array($viewer['roles'] ?? null) || ($viewer['active'] ?? false) !== true
            || (array_key_exists('directoryEnabled', $viewer) && $viewer['directoryEnabled'] !== true)) {
            problem(401, 'UNAUTHORIZED', 'Необходимо повторно подтвердить доступ.');
        }
        return $viewer;
    }
}
