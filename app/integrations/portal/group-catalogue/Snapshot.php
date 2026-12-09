<?php
declare(strict_types=1);
namespace PeopleProject\Portal\GroupCatalogue;

/** Один согласованный read-only snapshot внешнего источника, отдельно от транзакции собственной БД. */
final class Snapshot
{
    /**
     * @param array $options Проверенная политика. @param list<string> $selected Пусто — только метки; иначе полный состав выбранных групп.
     * @param ?callable $connector Подмена только unit-тестом. @return array Приватный snapshot; rows содержат ПДн.
     * @throws \Throwable При любой неполноте; внешние INSERT/UPDATE/DELETE/DDL не выполняются.
     */
    public static function read(array $options, array $selected, ?callable $connector = null, bool $all = false): array
    {
        if (($selected || $all) && !$options['allowRoster']) throw new Failure('ROSTER_DISABLED', 'Чтение состава с персональными данными отдельно не разрешено.', 3);
        $connection = Options::connect($options, $connector);
        $source = $connection['pdo'];
        if ($source->inTransaction()) throw new Failure('SOURCE_TRANSACTION_ACTIVE', 'Для снимка нужен отдельный свободный источник.');
        $source->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $source->beginTransaction();
        try {
            $labels = Labels::read($source, $options['maxGroups']);
            if ($all) {
                $selected = array_values(array_unique([...$labels, ...$selected]));
                sort($selected, SORT_STRING);
            }
            if (count($selected) > 5000) throw new Failure('SELECTED_GROUP_LIMIT', 'Выбранный полный состав превышает предел групп; частичный snapshot запрещён.', 4);
            $rows = $selected ? RosterReader::read($source, $selected, $options['maxStudents']) : [];
            $source->commit();
            return ['groupNames' => $labels, 'rows' => $rows, 'selectedGroups' => $selected,
                'fingerprint' => $connection['fingerprint'], 'complete' => true];
        } catch (\Throwable $error) {
            if ($source->inTransaction()) $source->rollBack();
            throw $error;
        }
    }
}
