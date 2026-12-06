<?php
declare(strict_types=1);
require_once __DIR__ . '/configuration/loader.php';

/**
 * Возвращает проверенный серверный конфиг один раз за запрос.
 * @return array<string,mixed> Настройки БД, портала и выключенных/включённых интеграций.
 * @throws RuntimeException При недоступном явно заданном файле; скрытого fallback нет.
 * @throws JsonException При повреждённом JSON. Не передавать весь массив браузеру.
 */
function app_config(): array
{
    static $config = null;
    if ($config !== null) return $config;
    $explicit = getenv('POKEMON_CONFIG');
    $path = $explicit ?: dirname(__DIR__) . '/config/local.json';
    if (!is_file($path) && !$explicit) $path = dirname(__DIR__) . '/config/example.json';
    return $config = configuration_validate(configuration_read($path));
}

// Это часовой пояс существующих мероприятий; внешние даты передаются с UTC-offset.
date_default_timezone_set('Asia/Magadan');
