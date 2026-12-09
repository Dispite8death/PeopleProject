<?php
declare(strict_types=1);
// Фасады сохраняют имена публичных функций, детали находятся в подкаталогах механик.
require_once dirname(__DIR__) . '/database.php';
require_once dirname(__DIR__) . '/backend/service.php';
require_once dirname(__DIR__, 2) . '/API/V1/workspace.php';
require_once dirname(__DIR__, 2) . '/API/V1/student-tasks.php';
require_once dirname(__DIR__) . '/backend/feedback.php';
require_once dirname(__DIR__) . '/backend/account-access.php';
require_once dirname(__DIR__) . '/backend/notification-preferences.php';
require_once dirname(__DIR__) . '/backend/email-quota.php';
require_once dirname(__DIR__) . '/backend/email-admin.php';
require_once dirname(__DIR__) . '/backend/participation-profiles.php';
require_once dirname(__DIR__) . '/integrations/onec/requests.php';
require_once dirname(__DIR__) . '/integrations/onec/teacher.php';
require_once dirname(__DIR__) . '/integrations/directory/source.php';
require_once dirname(__DIR__) . '/integrations/directory/bind.php';
require_once dirname(__DIR__) . '/integrations/cas/login.php';
require_once __DIR__ . '/path.php';
require_once __DIR__ . '/routes/public.php';
require_once __DIR__ . '/routes/read.php';
require_once __DIR__ . '/routes/commands.php';
require_once __DIR__ . '/inputs.php';
