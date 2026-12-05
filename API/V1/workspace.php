<?php
declare(strict_types=1);

// Твой исходный набросок сохранён в docs/learning/original/workspace.php.txt.
// session_start() и проверка пользователя теперь выполняются в общей точке входа.
function getWorkspace(WorkspaceService $service): array
{
    return $service->workspace();
}
