<?php
declare(strict_types=1);
namespace PeopleProject\Portal\SourceCheck;

/** Описывает только подтверждённую структуру: справочник студентов и отдельную БД ЛК. */
final class SchemaCatalog
{
    /**
     * @param string $profile students или lk; расписание намеренно не имеет схемы.
     * @return array<string,array<string,string>> Таблица → обязательное поле → SQL-тип, без строк людей.
     * @throws CheckFailure Если схема не предоставлена или reference повреждён.
     */
    public static function required(string $profile): array
    {
        if ($profile === 'students') return ['lkstudent' => ['id' => 'int', 'group' => 'varchar(15)']];
        if ($profile !== 'lk') throw new CheckFailure('SCHEMA_UNKNOWN', 'Схема расписания ещё не предоставлена.', 3);
        $path = dirname(__DIR__, 4) . '/docs/sdo/reference/host-lk-schema.json';
        $value = json_decode((string)file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        $tables = [];
        foreach ($value['tables'] as $table) {
            foreach ($table['columns'] as $column) $tables[$table['name']][$column['name']] = $column['type'];
        }
        if (count($tables) !== 18 || array_sum(array_map('count', $tables)) !== 148) {
            throw new CheckFailure('SCHEMA_REFERENCE_INVALID', 'Недоступна подтверждённая структура ЛК.');
        }
        return $tables;
    }

    /**
     * @param string $type SQL-тип из системного каталога/подтверждённого reference.
     * @return string Нормализованный тип; int display width не меняет совместимость чтения.
     * Никаких пользовательских SQL-идентификаторов этот метод не строит.
     */
    public static function normalizeType(string $type): string
    {
        $type = strtolower(trim($type));
        return (string)preg_replace('/\b(tinyint|smallint|mediumint|int|bigint)\(\d+\)/', '$1', $type);
    }
}
