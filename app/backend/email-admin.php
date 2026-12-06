<?php
declare(strict_types=1);
require_once __DIR__ . '/analytics.php';
require_once __DIR__ . '/email-delivery.php';

/** Административное чтение и управление почтовой очередью. Совместимый фасад для существующих вызовов. */
require_once __DIR__ . '/email-admin/records.php';
require_once __DIR__ . '/email-admin/eligibility.php';
require_once __DIR__ . '/email-admin/views.php';
require_once __DIR__ . '/email-admin/commands.php';
