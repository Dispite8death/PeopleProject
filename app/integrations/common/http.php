<?php
declare(strict_types=1);
require_once __DIR__ . '/settings.php';

/**
 * Получает ограниченный ответ утверждённого HTTPS-источника без SDK и редиректов.
 * @param string $url Адрес из конфига; не пользовательский URL из HTTP-запроса.
 * @param array<string,string> $headers Служебные заголовки, в том числе Bearer при необходимости.
 * @param array<string,mixed> $settings timeout/maxBytes/allowLoopbackHttp.
 * @return string Сырое тело успешного HTTP 200 ответа.
 * @throws ApiProblem 503 при некорректной конфигурации, TLS/сети, редиректе или большом ответе.
 */
function integration_http_get(string $url, array $headers, array $settings): string
{
    if (!integration_url_valid($url, ($settings['allowLoopbackHttp'] ?? false) === true)) {
        problem(503, 'INTEGRATION_NOT_CONFIGURED', 'Источник интеграции не настроен.');
    }
    $timeout = max(1, min(30, (int)($settings['timeout'] ?? 15)));
    $maxBytes = max(1024, min(8388608, (int)($settings['maxBytes'] ?? 2097152)));
    $header = integration_http_headers($headers);
    $context = stream_context_create(['http' => ['timeout' => $timeout, 'follow_location' => 0,
        'ignore_errors' => true, 'method' => 'GET', 'header' => $header],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false]]);
    $stream = @fopen($url, 'rb', false, $context);
    if (!$stream) problem(503, 'INTEGRATION_UNAVAILABLE', 'Источник временно недоступен.');
    try {
        $meta = stream_get_meta_data($stream);
        $status = integration_http_status($meta['wrapper_data'] ?? []);
        $body = stream_get_contents($stream, $maxBytes + 1);
        $timedOut = stream_get_meta_data($stream)['timed_out'] ?? false;
        if ($status !== 200 || $body === false || strlen($body) > $maxBytes || $timedOut) {
            problem(503, 'INTEGRATION_UNAVAILABLE', 'Источник вернул недопустимый ответ.');
        }
        return $body;
    } finally { fclose($stream); }
}

/**
 * Превращает служебные заголовки в строки без возможности CRLF-инъекции.
 * @param array<string,string> $headers Заголовки доверенного адаптера.
 * @return string Готовый HTTP header block.
 * @throws RuntimeException При некорректном имени/значении заголовка.
 */
function integration_http_headers(array $headers): string
{
    $lines = ['Accept: application/json, application/xml;q=0.9'];
    foreach ($headers as $key => $value) {
        if (!preg_match('/^[A-Za-z0-9-]+$/D', $key) || preg_match('/[\r\n\x00]/', $value)) {
            throw new RuntimeException('Invalid integration header.');
        }
        $lines[] = $key . ': ' . $value;
    }
    return implode("\r\n", $lines);
}

/**
 * Извлекает последний HTTP статус из метаданных стандартного stream wrapper.
 * @param array<int,string> $lines Метаданные HTTP, не включаемые в журнал приложения.
 * @return int Числовой статус либо 0 при повреждённом ответе.
 */
function integration_http_status(array $lines): int
{
    $status = 0;
    foreach ($lines as $line) {
        if (preg_match('~^HTTP/\S+ (\d{3})(?:\s|$)~', $line, $match)) $status = (int)$match[1];
    }
    return $status;
}
