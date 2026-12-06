<?php
declare(strict_types=1);

/** Совместимый фасад команд заявок, пользователей и групп. Транзакцией управляет WorkspaceService. */
require_once dirname(__DIR__, 2) . '/app/backend/handlers/request-commands.php';
require_once dirname(__DIR__, 2) . '/app/backend/handlers/request-fields.php';
require_once dirname(__DIR__, 2) . '/app/backend/handlers/user-fields.php';
require_once dirname(__DIR__, 2) . '/app/backend/handlers/user-constraints.php';
require_once dirname(__DIR__, 2) . '/app/backend/handlers/user-commands.php';
require_once dirname(__DIR__, 2) . '/app/backend/handlers/group-commands.php';
