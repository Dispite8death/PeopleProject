<?php
declare(strict_types=1);
require_once __DIR__ . '/max-link.php';
require_once __DIR__ . '/max-action-ui.php';
require_once __DIR__ . '/notification-policy.php';

/** Доставщик сообщений MAX и классификация результатов API. Совместимый фасад для существующих вызовов. */
require_once __DIR__ . '/max-delivery/worker.php';
require_once __DIR__ . '/max-delivery/messages.php';
