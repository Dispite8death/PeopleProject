<?php
declare(strict_types=1);

// Твой исходный набросок сохранён в docs/learning/original/workspace.php.txt.
// session_start() и проверка пользователя теперь выполняются в общей точке входа.
/**
 * Сохраняет прежнюю точку вызова API и передаёт сборку кабинета в WorkspaceService::workspace.
 *
 * Прямой записи в БД и сетевой отправки не выполняет; учитывайте вызываемые помощники.
 *
 * @param WorkspaceService $service Сервис с текущим доверенным viewer и общим PDO; для изменений нужна внешняя транзакция.
 * @return array Формат WorkspaceService::workspace(): учётка, справочники и разрешённые рабочие данные.
 */
function getWorkspace(WorkspaceService $service): array
{
    return $service->workspace();
}
