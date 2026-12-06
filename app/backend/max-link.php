<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/max-client.php';
require_once __DIR__ . '/notification-preferences.php';

/** Привязки MAX, команды пользователя и ответы бота. Совместимый фасад для существующих вызовов. */
require_once __DIR__ . '/max-link/profile.php';
require_once __DIR__ . '/max-link/links.php';
require_once __DIR__ . '/max-link/replies.php';
require_once __DIR__ . '/max-link/updates.php';
require_once __DIR__ . '/max-link/commands.php';
