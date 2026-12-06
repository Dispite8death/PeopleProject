<?php
declare(strict_types=1);
// Единственная точка входа API. Весь разбор маршрутов - app/http/; бизнес-правила - app/backend/.
require_once dirname(__DIR__) . '/app/http/kernel.php';
api_run();
