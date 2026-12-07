<?php
declare(strict_types=1);
namespace PeopleProject\Events\Infrastructure\SourceSettings;

/** Закрытый локальный store; в настоящем ЛК его можно заменить серверным хранилищем настроек. */
final class FileSettingsStore
{
    /**
     * Принимает только серверные пути; конструктор не создаёт файл и не читает БД.
     * @param string $path Абсолютный путь приватного JSON вне document root, например .local/portal-events/source.json.
     * @param ?string $publicRoot Корень публикуемых файлов для запрета записи в него; null берёт DOCUMENT_ROOT.
     * @throws \RuntimeException При относительном/публичном пути; реальные значения не включаются в ошибку.
     */
    public function __construct(private readonly string $path, private readonly ?string $publicRoot = null)
    {
        if (!str_starts_with($path, DIRECTORY_SEPARATOR) || str_contains($path, "\0") || preg_match('~(?:^|/)\.\.?(?:/|$)~', $path)) throw new \RuntimeException('Нужен абсолютный приватный путь настроек источника.');
        $root = $publicRoot ?? ($_SERVER['DOCUMENT_ROOT'] ?? '');
        $parent = $this->resolvedParent();
        $web = $root !== '' ? realpath($root) : false;
        if ($root !== '' && $web === false) throw new \RuntimeException('Нужно указать существующий корень публикуемых файлов.');
        if ($parent && $web && ($parent === $web || str_starts_with($parent, $web . DIRECTORY_SEPARATOR))) throw new \RuntimeException('Настройки источника нельзя хранить в публикуемом каталоге.');
    }

    /**
     * Разрешает существующего предка приватного пути, учитывая ещё не созданные каталоги.
     * @return string Канонический родитель; не создаёт каталоги и не выполняет сеть.
     * @throws \RuntimeException При невозможности разрешить корень пути.
     */
    private function resolvedParent(): string
    {
        $probe = dirname($this->path);
        $suffix = [];
        while (!file_exists($probe)) {
            array_unshift($suffix, basename($probe));
            $parent = dirname($probe);
            if ($parent === $probe) throw new \RuntimeException('Невозможно определить приватный путь настроек.');
            $probe = $parent;
        }
        $base = realpath($probe);
        if ($base === false) throw new \RuntimeException('Невозможно определить приватный путь настроек.');
        return $base . ($suffix ? DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $suffix) : '');
    }

    /**
     * Читает приватный документ под разделяемой блокировкой.
     * @return array Полные настройки с паролем для серверных сервисов; наружу не возвращать.
     * @throws \RuntimeException При повреждённом документе/небезопасном файле; не показывает содержимое.
     */
    public function read(): array
    {
        if (is_link($this->path)) throw new \RuntimeException('Символические ссылки настроек запрещены.');
        if (!file_exists($this->path)) return SourceConfig::defaults();
        $handle = $this->lock(LOCK_SH);
        try { return $this->readLocked(); }
        finally { @flock($handle, LOCK_UN); fclose($handle); }
    }

    /**
     * Обновляет документ под одной блокировкой, сохраняя корректность password=keep при конкуренции.
     * @param callable $change Функция array stored → array next; не должна выполнять сеть.
     * @return array Сохранённые приватные настройки; в ответ формы направлять только publicView().
     * @throws \Throwable Ошибка проверки/записи; исходный файл остаётся прежним до атомарного rename.
     */
    public function update(callable $change): array
    {
        $handle = $this->lock(LOCK_EX);
        try {
            $next = $change($this->readLocked());
            $this->writeLocked($next);
            return $next;
        } finally { @flock($handle, LOCK_UN); fclose($handle); }
    }

    /** @param int $mode LOCK_SH/LOCK_EX. @return resource Собственная блокировка, закрывается вызывающим. @throws \RuntimeException При symlink, открытых правах либо невозможности блокировки. */
    private function lock(int $mode)
    {
        $folder = dirname($this->path);
        if (is_link($folder) || is_link($this->path) || is_link($this->path . '.lock')) throw new \RuntimeException('Символические ссылки настроек запрещены.');
        if (!is_dir($folder) && !@mkdir($folder, 0700, true) && !is_dir($folder)) throw new \RuntimeException('Не удалось создать закрытый каталог настроек.');
        if (!@chmod($folder, 0700)) throw new \RuntimeException('Не удалось закрыть каталог настроек.');
        $web = $this->publicRoot ?? ($_SERVER['DOCUMENT_ROOT'] ?? '');
        $actual = realpath($folder);
        $public = $web !== '' ? realpath($web) : false;
        if ($actual && $public && ($actual === $public || str_starts_with($actual, $public . DIRECTORY_SEPARATOR))) throw new \RuntimeException('Публичный путь настроек запрещён.');
        $handle = @fopen($this->path . '.lock', 'c+');
        if ($handle === false || !@chmod($this->path . '.lock', 0600) || !@flock($handle, $mode)) {
            if (is_resource($handle)) fclose($handle);
            throw new \RuntimeException('Не удалось заблокировать настройки источника.');
        }
        return $handle;
    }

    /** @return array Проверенные приватные настройки; чтение выполняется только под собственной блокировкой. @throws \RuntimeException При открытых правах, повреждении или неожиданной версии. */
    private function readLocked(): array
    {
        if (!file_exists($this->path)) return SourceConfig::defaults();
        clearstatcache(true, $this->path);
        if (is_link($this->path) || (fileperms($this->path) & 0077) !== 0 || filesize($this->path) > 32768) throw new \RuntimeException('Небезопасный файл настроек источника.');
        $raw = @file_get_contents($this->path);
        try { $document = json_decode($raw === false ? '' : $raw, true, 32, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new \RuntimeException('Файл настроек источника повреждён.'); }
        if (!is_array($document) || ($document['version'] ?? null) !== 1 || !is_array($document['settings'] ?? null)) throw new \RuntimeException('Неизвестный формат настроек источника.');
        $stored = $document['settings'];
        $secret = $stored['password'] ?? null;
        if (!is_string($secret)) throw new \RuntimeException('Файл настроек источника повреждён.');
        // В сохранённом файле пустой password означает пустой, а не семантику keep.
        return SourceConfig::candidate($stored, SourceConfig::defaults());
    }

    /** @param array $next Проверенные приватные настройки. @return void Атомарно пишет JSON 0600; временный файл удаляется при ошибке. @throws \RuntimeException При дисковой ошибке. */
    private function writeLocked(array $next): void
    {
        $temporary = @tempnam(dirname($this->path), '.events-source-');
        if ($temporary === false) throw new \RuntimeException('Не удалось подготовить настройки источника.');
        try {
            if (!@chmod($temporary, 0600)) throw new \RuntimeException('Не удалось закрыть настройки источника.');
            $json = json_encode(['version' => 1, 'settings' => $next], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
            if (@file_put_contents($temporary, $json) !== strlen($json) || !@rename($temporary, $this->path)) throw new \RuntimeException('Не удалось сохранить настройки источника.');
        } finally { if (is_file($temporary)) @unlink($temporary); }
    }
}
