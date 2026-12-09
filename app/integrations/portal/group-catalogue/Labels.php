<?php
declare(strict_types=1);
namespace PeopleProject\Portal\GroupCatalogue;

/** Читает только подтверждённую lkstudent.group; название является меткой, а не университетским GUID. */
final class Labels
{
    /**
     * @param \PDO $source Отдельный источник с SELECT. @param int $limit Явный предел полного списка.
     * @return list<string> Полный сортированный список меток, без ФИО/email/телефонов.
     * @throws Failure При изменённой схеме, некорректном UTF-8 или limit+1; частичный список не возвращается.
     */
    public static function read(\PDO $source, int $limit): array
    {
        self::schema($source);
        $query = $source->query('SELECT DISTINCT BINARY TRIM(`group`) AS group_name FROM `lkstudent` '
            . 'WHERE `group` IS NOT NULL AND TRIM(`group`)<>\'\' ORDER BY group_name LIMIT ' . ($limit + 1));
        $labels = [];
        $seen = 0;
        while ($row = $query->fetch(\PDO::FETCH_ASSOC)) {
            if (++$seen > $limit) throw new Failure('SOURCE_GROUP_LIMIT', 'Источник содержит больше разрешённого числа меток; частичный импорт запрещён.', 4);
            $label = self::normalize($row['group_name'] ?? null);
            if ($label !== null) $labels[$label] = $label;
        }
        $labels = array_values($labels);
        sort($labels, SORT_STRING);
        return $labels;
    }

    /** @param mixed $value Значение TRIM(group), не ID. @return ?string Непустая метка до15Unicodeсимволов; пустые пробелы дают null. @throws Failure При управляющих/неоднозначных краевых пробелах. */
    public static function normalize(mixed $value): ?string
    {
        if ($value === null) return null;
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) throw new Failure('SOURCE_GROUP_INVALID', 'Недопустимая кодировка метки группы.', 4);
        $value = trim($value, ' ');
        if ($value === '' || preg_match('/^\s*$/uD', $value)) return null;
        if (mb_strlen($value) > 15 || preg_match('/[\p{C}\p{Zl}\p{Zp}]|^\s|\s$/u', $value)) {
            throw new Failure('SOURCE_GROUP_INVALID', 'Метка группы не соответствует varchar(15) или содержит недопустимые символы.', 4);
        }
        return $value;
    }

    /** @param string $label Проверенная точная метка. @return string Локальный label-based source key, не ID вуза; переименование создаёт другой ключ. */
    public static function key(string $label): string
    {
        return 'label-v1-' . rtrim(strtr(base64_encode(hash('sha256', $label, true)), '+/', '-_'), '=');
    }

    /** @param \PDO $source Read-only источник. @return void Проверяет только известный varchar(15) utf8mb4. @throws Failure При несовпадении; строки людей не читаются. */
    private static function schema(\PDO $source): void
    {
        $q = $source->query("SELECT DATA_TYPE,CHARACTER_MAXIMUM_LENGTH,CHARACTER_SET_NAME FROM information_schema.COLUMNS "
            . "WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='lkstudent' AND COLUMN_NAME='group'");
        $row = $q->fetch(\PDO::FETCH_ASSOC);
        if (!$row || $row['DATA_TYPE'] !== 'varchar' || (int)$row['CHARACTER_MAXIMUM_LENGTH'] !== 15
            || $row['CHARACTER_SET_NAME'] !== 'utf8mb4' || $q->fetch(\PDO::FETCH_ASSOC)) {
            throw new Failure('SOURCE_SCHEMA_MISMATCH', 'Нужна подтверждённая структура lkstudent.group varchar(15) utf8mb4.', 4);
        }
    }
}
