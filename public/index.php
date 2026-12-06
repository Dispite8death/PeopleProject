<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/integrations/cas/settings.php';
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
$config = app_config();
// В браузер уходят только публичные возможности, без БД, endpoint и секретов.
$client = ['mode' => $config['mode'], 'apiBase' => $config['apiBase'], 'timezone' => $config['timezone'],
    'portal' => ['mode' => $config['portal']['mode'] ?? 'legacy', 'institutionalLogin' => cas_configured()]];
require dirname(__DIR__) . '/templates/layout.php';
