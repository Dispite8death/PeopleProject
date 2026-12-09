<?php
declare(strict_types=1);

namespace PeopleProject\Svgu\Bridge;

use InvalidArgumentException;

/** Читает только явно выбранный оператором локальный PHP-конфиг; HTTP/env не являются источниками пути. */
final class ModuleConfig
{
    /**
     * Загружает доверенную рабочую копию; PHP-конфиг может содержать серверные callbacks.
     * @param string $path Абсолютный путь к приватному файлу, не URL/параметр запроса.
     * @return array<string,mixed> Настройки с выключенными по умолчанию правами и источниками.
     * @throws InvalidArgumentException При неверном пути, типах или размещении внутри documentRoot.
     * Не открывает сессию/БД, не регистрирует маршруты и не раскрывает содержимое исключением.
     */
    public static function load(string $path): array
    {
        self::absoluteFile($path);
        $value = (static fn(string $file): mixed => require $file)($path);
        if (!is_array($value)) throw new InvalidArgumentException('Нужен серверный массив настроек модуля.');
        $config = self::normalize($value);
        $root = self::documentRoot($config);
        if ($root !== null) self::outsideRoot($path, $root);
        return $config;
    }

    /**
     * Проверяет серверный массив, сохраняя только явные callbacks; null никогда не даёт доступ.
     * @param array<string,mixed> $value Настройки оператора; отсутствие enabled означает false.
     * @return array<string,mixed> Массив с basePath и profiles; null-пути остаются отключёнными.
     * @throws InvalidArgumentException При неверных типах/префиксе/небезопасном пути.
     */
    public static function normalize(array $value): array
    {
        $value += ['enabled' => false, 'basePath' => '/events', 'projectRoot' => null, 'documentRoot' => null,
            'appConfigFile' => null, 'trustedIdentityResolver' => null, 'permissionResolver' => null,
            'layoutReadyResolver' => null, 'profiles' => [], 'assets' => []];
        if (!is_bool($value['enabled']) || !is_string($value['basePath'])
            || strlen($value['basePath']) > 160 || !preg_match('~^/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+$~D', $value['basePath'])) {
            throw new InvalidArgumentException('Неверные настройки включения или маршрута модуля.');
        }
        foreach (['trustedIdentityResolver', 'permissionResolver', 'layoutReadyResolver'] as $key) {
            if ($value[$key] !== null && !is_callable($value[$key])) throw new InvalidArgumentException('Нужен серверный callback.');
        }
        foreach (['projectRoot', 'documentRoot', 'appConfigFile'] as $key) {
            if ($value[$key] !== null && (!is_string($value[$key]) || !self::isAbsolute($value[$key]))) {
                throw new InvalidArgumentException('Путь настройки должен быть абсолютным локальным путём.');
            }
        }
        if (!is_array($value['profiles']) || !is_array($value['assets'])) throw new InvalidArgumentException('Нужны массивы профилей и ресурсов.');
        return $value;
    }

    /**
     * Возвращает только явно заданный HTTP-корень, не угадывая каталог public движка.
     * @param array<string,mixed> $config Проверенные настройки; null означает «не задан».
     * @return ?string Абсолютный существующий каталог либо null.
     * @throws InvalidArgumentException При недоступном каталоге.
     */
    public static function documentRoot(array $config): ?string
    {
        $root = $config['documentRoot'] ?? null;
        if ($root === null) return null;
        if (!is_string($root) || !self::isAbsolute($root) || !is_dir($root)) {
            throw new InvalidArgumentException('Укажите существующий HTTP-корень ЛК.');
        }
        return realpath($root) ?: throw new InvalidArgumentException('HTTP-корень недоступен.');
    }

    /**
     * Отклоняет публичный секретный файл, учитывая символьные ссылки и границу каталога.
     * @param string $path Существующий приватный файл. @param string $root Существующий HTTP-корень.
     * @return void Не изменяет файлов. @throws InvalidArgumentException При публичном/недоступном пути.
     */
    public static function outsideRoot(string $path, string $root): void
    {
        $file = realpath($path);
        $public = realpath($root);
        if ($file === false || $public === false || $file === $public || str_starts_with($file, rtrim($public, '/') . '/')) {
            throw new InvalidArgumentException('Приватные настройки должны находиться вне HTTP-корня.');
        }
    }

    /**
     * Проверяет файл до require; stream-wrapper, относительные пути и NUL запрещены.
     * @param string $path Абсолютный операторский путь. @return void Только проверка файловой системы.
     * @throws InvalidArgumentException При непригодном файле.
     */
    private static function absoluteFile(string $path): void
    {
        if (!self::isAbsolute($path) || !is_file($path) || !is_readable($path)) {
            throw new InvalidArgumentException('Приватный конфиг модуля недоступен.');
        }
    }

    /** @param string $path Кандидат пути. @return bool Явный POSIX-путь без wrapper/NUL; данные HTTP не читаются. */
    private static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') && !str_contains($path, '\0') && !str_contains($path, '://') && !str_contains($path, "\0");
    }
}
