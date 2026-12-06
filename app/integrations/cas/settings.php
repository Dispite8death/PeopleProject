<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/common/http.php';

/**
 * Проверяет настройки адаптера подтверждённого университетом CAS-входа.
 * Версия CAS, URL сервера, регистрация service и формат principal ещё согласуются.
 * @return bool Есть ли разрешённые serverUrl/serviceUrl/provider и enabled=true.
 * Пароли вуза не запрашиваются и не передаются нашему сайту.
 */
function cas_configured(): bool
{
    $settings = integration_settings('cas');
    $loopback = ($settings['allowLoopbackHttp'] ?? false) === true;
    if (($settings['enabled'] ?? false) !== true) return false;
    foreach (['serverUrl', 'serviceUrl', 'provider'] as $key) {
        if (!is_string($settings[$key] ?? null) || $settings[$key] === '' || preg_match('/[\r\n\x00]/', $settings[$key])) return false;
    }
    foreach (['serverUrl', 'serviceUrl'] as $key) {
        if (!integration_url_valid($settings[$key], $loopback) || parse_url($settings[$key], PHP_URL_QUERY) !== null) return false;
    }
    return parse_url($settings['serviceUrl'], PHP_URL_PATH) === '/api/v1/auth/institutional/callback';
}

/**
 * Начинает вход через CAS и связывает service-ticket с текущей браузерной сессией.
 * @return string Утверждённый URL /login CAS, который контроллер выдаёт как redirect.
 * @throws ApiProblem 503 при выключенном подключении или незаполненных настройках.
 * Сохраняет state и точный service в сессии на 120 секунд; не выполняет сетевых вызовов.
 */
function cas_begin_login(): string
{
    if (!cas_configured()) problem(503, 'INTEGRATION_NOT_CONFIGURED', 'Единый вход вуза ещё не настроен.');
    $settings = integration_settings('cas');
    $state = bin2hex(random_bytes(32));
    $service = $settings['serviceUrl'] . '?state=' . $state;
    $_SESSION['institutional_login'] = ['state' => $state, 'service' => $service, 'expires' => time() + 120];
    return rtrim($settings['serverUrl'], '/') . '/login?' . http_build_query(['service' => $service], '', '&', PHP_QUERY_RFC3986);
}
