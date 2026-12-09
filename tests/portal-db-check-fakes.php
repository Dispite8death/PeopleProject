<?php
declare(strict_types=1);

/** Подмена PDO: хранит только синтетические metadata и перечень SQL; сокетов не открывает. */
final class ProbeFakePdo extends PDO
{
    public array $queries = [];
    public bool $failQuery = false;
    public string $one = '1';
    public string $serverVersion = '8.4.10-secret-hostname';

    /** @param array $metadata Строки information_schema, а не студенты. @return void Не вызывает PDO constructor/сеть. */
    public function __construct(public array $metadata) {}

    /** @return PDOStatement Пустая проекция или синтетический скаляр; настоящий SQL не выполняется. */
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queries[] = $query;
        if ($this->failQuery) throw new PDOException('password=unit-secret DSN=private-host');
        return new ProbeFakeStatement([], match ($query) { 'SELECT 1' => $this->one, 'SELECT VERSION()' => $this->serverVersion, default => null });
    }

    /** @return PDOStatement Подготовленный fake metadata, не запрос строк людей. */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        return new ProbeFakeStatement($this->metadata);
    }
}

/** Возвращает предопределённые строки системного каталога; с реальной БД не связан. */
final class ProbeFakeStatement extends PDOStatement
{
    private int $position = 0;
    /** @param array $rows Только metadata. @param mixed $scalar SELECT1/version. @return void Не создаёт настоящий statement. */
    public function __construct(private array $rows, private mixed $scalar = null) {}
    /** @return bool Принимает параметры без SQL и сети; null соответствует отсутствию параметров. */
    public function execute(?array $params = null): bool { return true; }
    /** @return mixed Одна синтетическая строка либо false, не пользовательские записи. */
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->rows[$this->position++] ?? false;
    }
    /** @return mixed Заранее заданный скаляр, без обращения к серверу. */
    public function fetchColumn(int $column = 0): mixed { return $this->scalar; }
}
