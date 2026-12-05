<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/bootstrap.php';

final class MaxApiException extends RuntimeException
{
    public function __construct(public readonly int $httpStatus, public readonly string $apiCode)
    {
        // Не включаем заголовки, токен или сырое тело ответа в исключения/логи.
        parent::__construct('MAX API: ' . $apiCode . ' (HTTP ' . $httpStatus . ')');
    }
}

interface MaxTransport
{
    public function request(string $method, string $path, array $query = [], ?array $body = null, int $timeout = 40): array;
}

function max_settings(): array
{
    $config = app_config()['max'] ?? [];
    $config += [
        'enabled' => false, 'botToken' => '', 'botUsername' => '',
        'apiBase' => 'https://platform-api2.max.ru',
        'caFile' => 'config/certs/russian-trusted-root.pem',
        'webhookSecret' => '',
    ];
    return $config;
}

function max_configured(): bool
{
    $settings = max_settings();
    return $settings['enabled'] === true && is_string($settings['botToken']) && $settings['botToken'] !== ''
        && is_string($settings['botUsername']) && preg_match('/^[a-zA-Z0-9_]+$/D', $settings['botUsername']);
}

final class MaxApiClient implements MaxTransport
{
    public function __construct(private readonly array $settings) {}

    public function request(string $method, string $path, array $query = [], ?array $body = null, int $timeout = 40): array
    {
        // Единственный разрешённый origin. Не перенаправляем секрет на другой host.
        if (rtrim($this->settings['apiBase'] ?? '', '/') !== 'https://platform-api2.max.ru') {
            throw new MaxApiException(0, 'INVALID_API_ORIGIN');
        }
        if (!in_array($path, ['/me', '/updates', '/messages', '/subscriptions', '/answers'], true)) {
            throw new MaxApiException(0, 'INVALID_API_PATH');
        }
        $token = $this->settings['botToken'] ?? '';
        if (!is_string($token) || $token === '' || preg_match('/[\r\n]/', $token)) throw new MaxApiException(0, 'TOKEN_MISSING');
        $ca = $this->settings['caFile'] ?? 'config/certs/russian-trusted-root.pem';
        if (!is_string($ca)) throw new MaxApiException(0, 'CA_MISSING');
        if (!str_starts_with($ca, '/') && !preg_match('~^[A-Za-z]:~', $ca)) $ca = dirname(__DIR__, 2) . '/' . $ca;
        if (!is_file($ca)) throw new MaxApiException(0, 'CA_MISSING');
        $headers = ['Authorization: ' . $token, 'Accept: application/json', 'Connection: close'];
        $options = [
            'method' => $method, 'ignore_errors' => true, 'follow_location' => 0,
            'timeout' => $timeout, 'header' => '',
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json; charset=utf-8';
            $options['content'] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        $options['header'] = implode("\r\n", $headers);
        $context = stream_context_create([
            'http' => $options,
            'ssl' => ['cafile' => $ca, 'verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => 'platform-api2.max.ru'],
        ]);
        $url = 'https://platform-api2.max.ru' . $path . ($query ? '?' . http_build_query($query) : '');
        $result = @file_get_contents($url, false, $context);
        if ($result === false) throw new MaxApiException(0, 'CONNECTION_FAILED');
        $status = 0;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $header, $match)) $status = (int)$match[1];
        }
        try {
            $data = json_decode($result, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new MaxApiException($status, 'INVALID_RESPONSE');
        }
        if (!is_array($data)) throw new MaxApiException($status, 'INVALID_RESPONSE');
        if ($status < 200 || $status >= 300 || ($data['success'] ?? true) === false) {
            $code = $data['code'] ?? 'REQUEST_FAILED';
            if (!is_string($code) || !preg_match('/^[A-Za-z0-9_.-]{1,80}$/D', $code)) $code = 'REQUEST_FAILED';
            throw new MaxApiException($status, $code);
        }
        return $data;
    }
}
