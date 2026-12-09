<?php
declare(strict_types=1);
// Только маршрутизатор встроенного PHP-сервера для локальной разработки.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (is_string($path) && (str_starts_with($path, '/api/') || str_starts_with($path, '/events/service/onec/v1'))) {
    require dirname(__DIR__) . '/API/engine.php';
    return true;
}
if (is_string($path) && preg_match('~^/assets/[A-Za-z0-9_./-]+\.(?:css|js|svg|png|jpg|woff2?)$~D', $path)) {
    $root = realpath(dirname(__DIR__) . '/public/assets');
    $file = realpath(dirname(__DIR__) . '/public' . $path);
    if ($file && str_starts_with($file, $root . DIRECTORY_SEPARATOR) && is_file($file)) return false;
}
if ($path === '/' || $path === '/index.php') {
    require dirname(__DIR__) . '/public/index.php';
    return true;
}
http_response_code(404);
echo 'Not found';
