<?php
declare(strict_types=1);
namespace PeopleProject\Portal\SourceCheck;
use PeopleProject\Events\Infrastructure\SourceSettings\SourceConfig;
use PeopleProject\Svgu\Bridge\ModuleConfig;

/** Читает закрытый JSON без создания lock-файлов, chmod, записи и показа реквизитов. */
final class PrivateSettings
{
    /**
     * @param string $path Абсолютный файл оператора; URL, symlink и публичный файл запрещены.
     * @param string $documentRoot Реальный HTTP-корень ЛК, а не предполагаемый каталог public.
     * @return array Проверенные settings version=1; null/неизвестные поля отклоняются SourceConfig.
     * @throws CheckFailure При неверном формате/правах; значения и путь не включаются в ошибку.
     */
    public static function read(string $path, string $documentRoot): array
    {
        self::privateFile($path);
        try {
            ModuleConfig::outsideRoot($path, $documentRoot);
        } catch (\InvalidArgumentException) {
            self::invalid();
        }
        $before = lstat($path);
        $handle = @fopen($path, 'rb');
        if ($handle === false) self::invalid();
        try {
            if (!flock($handle, LOCK_SH)) self::invalid();
            $stat = fstat($handle);
            if (!$stat || $stat['ino'] !== $before['ino'] || $stat['dev'] !== $before['dev']
                || ($stat['mode'] & 077) !== 0 || $stat['size'] > 32768) self::invalid();
            $raw = stream_get_contents($handle, 32769);
            $value = json_decode($raw === false ? '' : $raw, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($value) || ($value['version'] ?? null) !== 1 || !is_array($value['settings'] ?? null)) self::invalid();
            if (array_diff(array_keys($value), ['version', 'settings'])) self::invalid();
            return SourceConfig::candidate($value['settings'], SourceConfig::defaults());
        } catch (CheckFailure $error) {
            throw $error;
        } catch (\Throwable) {
            self::invalid();
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param string $path Явный локальный абсолютный путь к приватному обычному файлу.
     * @return void Проверяет только метаданные; сам файл не выполняется и не читается.
     * @throws CheckFailure При доступе группы/остальных, symlink, URL или размере более 32 КиБ.
     */
    public static function privateFile(string $path): void
    {
        if (!str_starts_with($path, '/') || str_contains($path, "\0") || str_contains($path, '://') || is_link($path)) self::invalid();
        $stat = @lstat($path);
        if (!$stat || ($stat['mode'] & 0170000) !== 0100000 || ($stat['mode'] & 077) !== 0 || $stat['size'] > 32768) self::invalid();
        if (!is_readable($path)) self::invalid();
    }

    /** @return never Всегда безопасный отказ; не раскрывает содержимое/имя файла и ничего не изменяет. */
    private static function invalid(): never
    {
        throw new CheckFailure('PRIVATE_CONFIG_INVALID', 'Нужен закрытый обычный файл настроек вне HTTP-корня (права 0600).');
    }
}
