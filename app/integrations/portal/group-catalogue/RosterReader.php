<?php
declare(strict_types=1);
namespace PeopleProject\Portal\GroupCatalogue;

/** Читает полный состав только выбранных групп и проверяет глобальную уникальность их номеров. */
final class RosterReader
{
    /**
     * @param \PDO $source Read-only consistent snapshot. @param list<string> $groups Точные проверенные метки.
     * @param int $limit Полный предел строк; limit+1 всегда прерывает весь snapshot.
     * @return list<array> Приватные записи ПДн, не DTO вывода. Телефон/guid/образование не читаются.
     */
    public static function read(\PDO $source, array $groups, int $limit): array
    {
        self::schema($source);
        $marks = implode(',', array_fill(0, count($groups), '?'));
        $q = $source->prepare('SELECT id,zachetka,TRIM(`group`) AS group_name,surname,name,patronymic,email FROM lkstudent '
            . 'WHERE BINARY TRIM(`group`) IN (' . $marks . ') ORDER BY id LIMIT ' . ($limit + 1));
        $q->execute($groups);
        $records = [];
        $numbers = [];
        while ($row = $q->fetch(\PDO::FETCH_ASSOC)) {
            if (count($records) >= $limit) throw new Failure('SOURCE_ROSTER_LIMIT', 'Состав превышает разрешённый предел; частичный snapshot и очистка состава запрещены.', 4);
            $record = StudentRecord::normalize($row);
            if (!in_array($record['group'], $groups, true)) throw new Failure('SOURCE_GROUP_AMBIGUOUS', 'Источник вернул неоднозначную метку группы.', 4);
            if (isset($numbers[$record['number']])) self::duplicate($record['rowId']);
            $numbers[$record['number']] = $record['rowId'];
            $records[] = $record;
        }
        self::globalUniqueness($source, $numbers);
        return $records;
    }

    /** @param \PDO $source Источник. @param array<string,string> $numbers Номер→sourceRowID, только в памяти. @return void Проверяет дубли даже вне выбранных групп; LIMIT1 по человеку не используется. */
    private static function globalUniqueness(\PDO $source, array $numbers): void
    {
        foreach (array_chunk(array_keys($numbers), 200) as $batch) {
            $q = $source->prepare('SELECT BINARY TRIM(zachetka) AS student_number,COUNT(*) AS n FROM lkstudent '
                . 'WHERE BINARY TRIM(zachetka) IN (' . implode(',', array_fill(0, count($batch), '?'))
                . ') GROUP BY BINARY TRIM(zachetka) HAVING COUNT(*)<>1');
            $q->execute(array_map('strval', $batch));
            if ($row = $q->fetch(\PDO::FETCH_ASSOC)) self::duplicate($numbers[$row['student_number']] ?? null);
        }
    }

    /** @param \PDO $source Источник с известной схемой. @return void Проверяет только нужные семь колонок; данные людей не читаются. */
    private static function schema(\PDO $source): void
    {
        $expected = ['id' => ['int', null], 'zachetka' => ['varchar', 45], 'group' => ['varchar', 15],
            'surname' => ['varchar', 45], 'name' => ['varchar', 45], 'patronymic' => ['varchar', 45], 'email' => ['varchar', 45]];
        $q = $source->query("SELECT COLUMN_NAME,DATA_TYPE,CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS "
            . "WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='lkstudent' AND COLUMN_NAME IN ('id','zachetka','group','surname','name','patronymic','email')");
        $found = [];
        while ($row = $q->fetch(\PDO::FETCH_ASSOC)) {
            $type = [$row['DATA_TYPE'], $row['CHARACTER_MAXIMUM_LENGTH'] === null ? null : (int)$row['CHARACTER_MAXIMUM_LENGTH']];
            if (($expected[$row['COLUMN_NAME']] ?? null) !== $type) throw new Failure('SOURCE_ROSTER_SCHEMA_MISMATCH', 'Схема состава не соответствует подтверждённой lkstudent.', 4);
            $found[] = $row['COLUMN_NAME'];
        }
        if (count($found) !== count($expected)) throw new Failure('SOURCE_ROSTER_SCHEMA_MISMATCH', 'В источнике отсутствуют необходимые поля состава.', 4);
    }

    /** @param ?string $rowId Только ключ проблемной строки, без номера/имени/email. @return never Нет snapshot — нет pruning. */
    private static function duplicate(?string $rowId): never
    {
        throw new Failure('SOURCE_STUDENT_NUMBER_DUPLICATE', 'Номер студбилета не уникален в полном источнике; требуется исправление без автоматического выбора записи.', 4, ['sourceRowId' => $rowId]);
    }
}
