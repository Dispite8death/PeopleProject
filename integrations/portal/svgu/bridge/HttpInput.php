<?php
declare(strict_types=1);

namespace PeopleProject\Svgu\Bridge;

use PeopleProject\Events\Http\ModuleProblem;
use PeopleProject\Events\Http\Request;

/** Читает только HTTP-данные действия; никакие заголовки/поля не определяют личность или путь конфигурации. */
final class HttpInput
{
    /**
     * Отделяет query, не декодируя закодированные разделители в маршруты.
     * @param string $uri REQUEST_URI, который родной Router сопоставляет целиком.
     * @return string Только локальный path без query; admin/config-пути далее не разрешаются.
     * @throws ModuleProblem 400 при абсолютном/небезопасном URI.
     */
    public static function path(string $uri): string
    {
        if (!str_starts_with($uri, '/') || str_starts_with($uri, '//') || str_contains($uri, '\\')
            || preg_match('/[\x00-\x20\x7f]/', $uri)) {
            ModuleProblem::raise(400, 'BAD_REQUEST', 'Неверный адрес раздела.');
        }
        return explode('?', $uri, 2)[0];
    }

    /**
     * Переводит PHP HTTP-вход в независимый Request; $_GET не подмешивается к командам.
     * @param array<string,mixed> $server Данные сервера, не аргументы личности.
     * @param array<string,mixed> $post Поля стандартной формы. @param string $raw Тело JSON, максимум 64 КиБ.
     * @return Request Метод/Accept/CSRF/Idempotency-Key и собственные поля; route params назначит dispatcher.
     * @throws ModuleProblem 400/413/415 при испорченном/слишком большом/неподдержанном теле.
     */
    public static function request(array $server, array $post, string $raw): Request
    {
        $headers = [];
        foreach (['HTTP_ACCEPT' => 'Accept', 'HTTP_X_CSRF_TOKEN' => 'X-CSRF-Token',
            'HTTP_IDEMPOTENCY_KEY' => 'Idempotency-Key', 'CONTENT_TYPE' => 'Content-Type'] as $key => $name) {
            if (is_string($server[$key] ?? null)) $headers[$name] = $server[$key];
        }
        $method = is_string($server['REQUEST_METHOD'] ?? null) ? strtoupper($server['REQUEST_METHOD']) : '';
        $input = $method === 'POST' ? self::body($headers['Content-Type'] ?? '', $post, $raw) : [];
        return new Request($method, $input, [], $headers);
    }

    /**
     * Принимает JSON-object или обычную форму; пустое тело не становится личностью.
     * @param string $type Content-Type. @param array $post Разобранные поля формы. @param string $raw Тело.
     * @return array<string,mixed> Только поля действия. @throws ModuleProblem 400/413/415.
     */
    private static function body(string $type, array $post, string $raw): array
    {
        if (strlen($raw) > 65536 || strlen(serialize($post)) > 65536) {
            ModuleProblem::raise(413, 'PAYLOAD_TOO_LARGE', 'Слишком большой запрос.');
        }
        $type = strtolower(trim(explode(';', $type)[0]));
        if ($type === 'application/json') {
            $object = json_decode($raw, false, 32);
            if (!is_object($object) || json_last_error() !== JSON_ERROR_NONE) {
                ModuleProblem::raise(400, 'BAD_JSON', 'Нужен JSON-объект.');
            }
            return json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        }
        if ($type !== '' && $type !== 'application/x-www-form-urlencoded') {
            ModuleProblem::raise(415, 'UNSUPPORTED_MEDIA_TYPE', 'Формат запроса не поддерживается.');
        }
        return $post;
    }
}
