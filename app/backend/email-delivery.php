<?php
declare(strict_types=1);
require_once __DIR__ . '/notification-preferences.php';
require_once __DIR__ . '/mail-template.php';
require_once __DIR__ . '/email-quota.php';
require_once __DIR__ . '/notification-policy.php';
require_once __DIR__ . '/notification-recipient.php';

/** Обработка очереди email с повторной проверкой политики и квоты. Совместимый фасад для существующих вызовов. */
require_once __DIR__ . '/email-delivery/policy.php';
require_once __DIR__ . '/email-delivery/worker.php';
require_once __DIR__ . '/email-delivery/claims.php';
require_once __DIR__ . '/email-delivery/failures.php';
