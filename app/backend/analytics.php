<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';

/** Отчёты заявок и административная аналитика. Совместимый фасад для существующих вызовов. */
require_once __DIR__ . '/analytics/reports.php';
require_once __DIR__ . '/analytics/filters.php';
require_once __DIR__ . '/analytics/insights.php';
require_once __DIR__ . '/analytics/overview.php';
