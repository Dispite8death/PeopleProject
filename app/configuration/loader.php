<?php
declare(strict_types=1);

/**
 * Читает доверенный локальный конфиг JSON или PHP без подстановки публичного демо.
 * @param string $path Абсолютный либо локальный путь из POKEMON_CONFIG.
 * @return array<string,mixed> Значения настроек; секреты остаются на сервере.
 * @throws RuntimeException Когда файл отсутствует, нечитаем или имеет другой формат.
 * @throws JsonException Когда JSON повреждён. PHP-конфиги исполняются как доверенный код.
 */
function configuration_read(string $path): array
{
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('The configured application settings file is unavailable.');
    }
    if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'php') {
        $data = require $path;
    } else {
        $text = file_get_contents($path);
        if ($text === false) throw new RuntimeException('Cannot read application settings.');
        if (!(json_decode($text, false, 512, JSON_THROW_ON_ERROR) instanceof stdClass)) {
            throw new RuntimeException('Application settings must be an object.');
        }
        $data = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
    }
    if (!is_array($data) || array_is_list($data)) {
        throw new RuntimeException('Application settings must be an associative array.');
    }
    return $data;
}

/**
 * Проверяет профиль приложения и требования локального институционального запуска.
 * @param array<string,mixed> $config Загруженный серверный конфиг.
 * @return array<string,mixed> Тот же конфиг после проверки, без изменения секретов.
 * @throws RuntimeException При неизвестном режиме либо PHP ниже 8.5 в профиле sdo.
 */
function configuration_validate(array $config): array
{
    if (!in_array($config['mode'] ?? null, ['http', 'demo'], true)) {
        throw new RuntimeException('The application mode is invalid.');
    }
    if (($config['portal']['mode'] ?? '') !== 'sdo') return $config;
    if (PHP_VERSION_ID < 80500) throw new RuntimeException('SDO requires PHP 8.5 or later.');
    if ($config['mode'] !== 'http') throw new RuntimeException('SDO requires HTTP backend.');
    return $config;
}

/**
 * Определяет корень проекта независимо от места приватного файла настроек.
 * @return string Абсолютный путь к каталогу app/config/public.
 */
function configuration_project_root(): string
{
    return dirname(__DIR__, 2);
}
