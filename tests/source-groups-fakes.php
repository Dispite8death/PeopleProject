<?php
declare(strict_types=1);

/** Только синтетическая подмена read-only источника; сеть/настоящие конструкторы PDO не вызываются. */
final class SourceGroupsFakePdo extends PDO
{
    public array $queries = [];
    private bool $transaction = false;
    /** @param array $records Синтетические строки согласованной проекции. */
    public function __construct(public array $records = []) {}
    /** @return bool Подмена состояния отдельного read-only snapshot. */
    public function inTransaction(): bool { return $this->transaction; }
    /** @return bool Начинает только fake snapshot. */
    public function beginTransaction(): bool { $this->transaction = true; return true; }
    /** @return bool Завершает только fake snapshot. */
    public function commit(): bool { $this->transaction = false; return true; }
    /** @return bool Откатывает только fake snapshot. */
    public function rollBack(): bool { $this->transaction = false; return true; }
    /** @return int Разрешает только управление read-only snapshot, запрещает изменения данных. */
    public function exec(string $statement): int|false
    {
        $this->queries[] = $statement;
        if ($statement !== 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY') throw new RuntimeException('Unexpected source write');
        return 0;
    }
    /** @return PDOStatement Fake известных metadata и полного списка меток. */
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queries[] = $query;
        if (str_contains($query, 'SELECT COLUMN_NAME,DATA_TYPE')) {
            $rows = [];
            foreach (['id', 'zachetka', 'group', 'surname', 'name', 'patronymic', 'email'] as $name) {
                $rows[] = ['COLUMN_NAME' => $name, 'DATA_TYPE' => $name === 'id' ? 'int' : 'varchar', 'CHARACTER_MAXIMUM_LENGTH' => $name === 'id' ? null : ($name === 'group' ? 15 : 45)];
            }
            return new SourceGroupsFakeStatement($rows);
        }
        if (str_contains($query, 'information_schema')) return new SourceGroupsFakeStatement([['DATA_TYPE' => 'varchar', 'CHARACTER_MAXIMUM_LENGTH' => 15, 'CHARACTER_SET_NAME' => 'utf8mb4']]);
        if (!str_starts_with($query, 'SELECT DISTINCT BINARY TRIM(`group`)')) throw new RuntimeException('Unexpected source projection');
        $groups = [];
        foreach ($this->records as $row) {
            $name = $row['group_name'];
            if ($name !== null && trim($name, ' ') !== '') $groups[trim($name, ' ')] = ['group_name' => trim($name, ' ')];
        }
        ksort($groups, SORT_STRING);
        preg_match('/LIMIT ([0-9]+)$/D', $query, $match);
        return new SourceGroupsFakeStatement(array_slice(array_values($groups), 0, (int)$match[1]));
    }
    /** @return PDOStatement Подмена выбранного состава/глобальной проверки дублей. */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        return new SourceGroupsFakeStatement([], function (array $params) use ($query): array {
            if (str_contains($query, 'COUNT(*) AS n')) {
                $counts = [];
                foreach ($this->records as $row) {
                    $number = trim((string)$row['zachetka'], ' ');
                    if (in_array($number, $params, true)) $counts[$number] = ($counts[$number] ?? 0) + 1;
                }
                $result = [];
                foreach ($counts as $number => $count) if ($count !== 1) $result[] = ['student_number' => (string)$number, 'n' => $count];
                return $result;
            }
            $rows = array_values(array_filter($this->records, static fn(array $r): bool => in_array(trim((string)$r['group_name'], ' '), $params, true)));
            preg_match('/LIMIT ([0-9]+)$/D', $query, $match);
            return array_slice($rows, 0, (int)$match[1]);
        });
    }
}

/** Хранит только ответы fake, не запросы БД. */
final class SourceGroupsFakeStatement extends PDOStatement
{
    private int $index = 0;
    /** @param array $rows Синтетические результаты. @param ?Closure $execute Fake параметризованного запроса. */
    public function __construct(private array $rows, private ?Closure $execute = null) {}
    /** @return bool Вычисляет только fake ответ. */
    public function execute(?array $params = null): bool
    {
        if ($this->execute !== null) $this->rows = ($this->execute)($params ?? []);
        $this->index = 0;
        return true;
    }
    /** @return mixed Следующая fake строка либо false. */
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->rows[$this->index++] ?? false;
    }
}
