<?php
declare(strict_types=1);
namespace PeopleProject\Portal\GroupCatalogue;

/** Предварительный полный diff выбранных групп; не выводит номера/ФИО/email и не меняет данные. */
final class RosterPlan
{
    /**
     * @param \PDO $db Собственная БД. @param string $source Источник. @param array $snapshot Полный согласованный source snapshot.
     * @param array $groupPlan План полного каталога. @return array Приватный план people/prune/scope/conflicts.
     * @throws Failure Неизвестная выбранная группа не становится созданной по произвольному имени.
     */
    public static function make(\PDO $db, string $source, array $snapshot, array $groupPlan): array
    {
        $scope = self::scope($db, $source, $snapshot['selectedGroups'], $groupPlan);
        $people = [];
        foreach ($snapshot['rows'] as $record) $people[] = StudentPlan::make($db, $source, $record);
        $numbers = array_column($snapshot['rows'], 'number');
        $prune = self::prune($db, $source, array_values(array_filter($scope)), $numbers);
        $conflicts = [];
        foreach (array_merge($people, $prune) as $item) {
            if ($item['conflict'] !== null) $conflicts[] = ['sourceRowId' => $item['record']['rowId'] ?? $item['mapping']['source_row_id'], 'code' => $item['conflict']];
        }
        return ['scope' => $scope, 'people' => $people, 'prune' => $prune, 'conflicts' => $conflicts];
    }

    /** @param \PDO $db Собственная БД. @param string $source Источник. @param list<string> $selected Проверенные названия. @param array $plan Полный каталог. @return array<string,?string> Метка→известный ID/null для действительно новой source-группы. */
    private static function scope(\PDO $db, string $source, array $selected, array $plan): array
    {
        $known = [];
        foreach ($plan['groups'] as $group) $known[$group['name']] = $group['groupId'];
        $scope = [];
        foreach ($selected as $name) {
            if (array_key_exists($name, $known)) { $scope[$name] = $known[$name]; continue; }
            $q = $db->prepare('SELECT g.id,g.name FROM directory_groups d JOIN study_groups g ON g.id=d.group_id WHERE d.provider_id=? AND d.external_id=?');
            $q->execute([$source, Labels::key($name)]);
            $row = $q->fetch(\PDO::FETCH_ASSOC);
            if (!$row || $row['name'] !== $name) throw new Failure('SELECTED_GROUP_NOT_IN_SOURCE', 'Выбранная метка отсутствует в источнике и его прежних явных привязках.', 4);
            $scope[$name] = $row['id'];
        }
        return $scope;
    }

    /**
     * @param \PDO $db Собственная БД. @param string $source Источник. @param list<string> $groups Известные локальные ID выбранных групп.
     * @param list<string> $incoming Полный набор номеров snapshot. @return array Только принадлежащие источнику кандидаты отсоединения; отсутствующие люди сохраняются.
     */
    private static function prune(\PDO $db, string $source, array $groups, array $incoming): array
    {
        if (!$groups) return [];
        $q = $db->prepare('SELECT student_number FROM source_student_identities WHERE source=? AND managed_group_id IN ('
            . implode(',', array_fill(0, count($groups), '?')) . ') ORDER BY student_number LIMIT 50001');
        $q->execute([$source, ...$groups]);
        $items = [];
        $seen = 0;
        while (($number = $q->fetchColumn()) !== false) {
            if (++$seen > 50000) throw new Failure('LOCAL_ROSTER_LIMIT', 'Локальный состав превышает безопасный предел полного diff.', 4);
            if (in_array($number, $incoming, true)) continue;
            $mapped = StudentPlan::mapping($db, $source, $number);
            $protected = StudentPlan::protected($mapped);
            $conflict = !$protected && $mapped['current_group_id'] !== null && $mapped['current_group_id'] !== $mapped['managed_group_id'] ? 'MANUAL_MEMBERSHIP_CHANGED' : null;
            $items[] = ['mapping' => $mapped, 'action' => $protected ? 'retain-local-profile' : 'detach-owned-membership', 'conflict' => $conflict];
        }
        return $items;
    }
}
