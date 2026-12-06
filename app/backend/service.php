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
require_once __DIR__ . '/workspace/approval.php';
require_once __DIR__ . '/workspace/participation.php';
require_once __DIR__ . '/workspace/reserve.php';

/** Фасад бизнес-операций. Методы распределены по механикам, состояние db/viewer общее. */
final class WorkspaceService
{
    use WorkspaceTransaction;
    use WorkspaceCatalogue;
    use WorkspaceViews;
    use WorkspaceWorkspace;
    use WorkspaceAvailability;
    use WorkspaceCreation;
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
     * @return void Не возвращает значение; результат выражается указанными побочными эффектами.
     */
    public function __construct(public readonly PDO $db, public array $viewer) {}
}
