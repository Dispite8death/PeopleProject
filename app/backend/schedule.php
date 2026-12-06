<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';

/** Документы расписаний, импорт и вычисление свободного времени. Совместимый фасад для существующих вызовов. */
require_once __DIR__ . '/schedule/primitives.php';
require_once __DIR__ . '/schedule/settings.php';
require_once __DIR__ . '/schedule/documents.php';
require_once __DIR__ . '/schedule/validation-week.php';
require_once __DIR__ . '/schedule/validation-dates.php';
require_once __DIR__ . '/schedule/storage.php';
require_once __DIR__ . '/schedule/catalogue.php';
require_once __DIR__ . '/schedule/availability.php';
require_once __DIR__ . '/schedule/availability-intervals.php';
require_once __DIR__ . '/schedule/import-formats.php';
require_once __DIR__ . '/schedule/import-source-groups.php';
require_once __DIR__ . '/schedule/import-source-lessons.php';
require_once __DIR__ . '/schedule/import-planning.php';
require_once __DIR__ . '/schedule/import-targets.php';
require_once __DIR__ . '/schedule/import-items.php';
