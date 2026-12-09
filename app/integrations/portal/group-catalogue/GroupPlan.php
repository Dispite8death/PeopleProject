<?php
declare(strict_types=1);
namespace PeopleProject\Portal\GroupCatalogue;

/** Preview не переименовывает группы, не назначает ответственных и не связывает совпавшие имена. */
final class GroupPlan
{
    /**
     * @param \PDO $db Собственная БД. @param string $provider Явный groupProvider.
     * @param list<string> $labels Полный проверенный список. @param string $fingerprint Source+destination identity hash без секретов.
     * @return array План и hash для осознанного apply; только metadata/названия групп.
     */
    public static function make(\PDO $db, string $provider, array $labels, string $fingerprint): array
    {
        self::collisions($db, $labels);
        $items = [];
        foreach ($labels as $label) $items[] = self::item($db, $provider, $label);
        $incoming = array_column($items, 'externalId');
        $q = $db->prepare("SELECT d.external_id,g.name FROM directory_groups d JOIN study_groups g ON g.id=d.group_id "
            . "WHERE d.provider_id=? AND d.external_id LIKE 'label-v1-%' ORDER BY d.external_id LIMIT 20001");
        $q->execute([$provider]);
        $retained = [];
        $count = 0;
        while ($row = $q->fetch(\PDO::FETCH_ASSOC)) {
            if (++$count > 20000) throw new Failure('LOCAL_MAPPING_LIMIT', 'Слишком много локальных привязок для полного preview.', 4);
            if (!in_array($row['external_id'], $incoming, true)) $retained[] = $row['name'];
        }
        $plan = ['provider' => $provider, 'groups' => $items, 'missingGroupsRetained' => $retained,
            'conflicts' => array_values(array_filter($items, static fn(array $g): bool => $g['conflict'] !== null))];
        $plan['hash'] = hash('sha256', json_encode([$fingerprint, $plan], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $plan['counts'] = ['groups' => count($items), 'createDraft' => count(array_filter($items, static fn(array $g): bool => $g['action'] === 'create-draft')),
            'conflicts' => count($plan['conflicts']), 'missingRetained' => count($retained)];
        return $plan;
    }

    /** @param \PDO $db Целевая БД. @param string $provider Источник. @param string $label Точная метка. @return array Не меняет даже явно привязанное локальное имя/status. */
    private static function item(\PDO $db, string $provider, string $label): array
    {
        $key = Labels::key($label);
        $q = $db->prepare('SELECT d.group_id,g.name,g.status FROM directory_groups d LEFT JOIN study_groups g ON g.id=d.group_id WHERE d.provider_id=? AND d.external_id=?');
        $q->execute([$provider, $key]);
        $mapped = $q->fetch(\PDO::FETCH_ASSOC);
        $q = $db->prepare('SELECT id,name FROM study_groups WHERE name=?');
        $q->execute([$label]);
        $existing = $q->fetch(\PDO::FETCH_ASSOC);
        $conflict = null;
        if ($mapped && $mapped['name'] !== $label) $conflict = 'MAPPED_NAME_CHANGED';
        if ($existing && (!$mapped || $existing['id'] !== $mapped['group_id'])) $conflict = 'LOCAL_NAME_REQUIRES_EXPLICIT_BINDING';
        return ['name' => $label, 'externalId' => $key, 'groupId' => $mapped['group_id'] ?? null,
            'status' => $mapped['status'] ?? null, 'action' => $mapped ? 'retain-mapped' : 'create-draft', 'conflict' => $conflict];
    }

    /** @param \PDO $db Целевая БД. @param list<string> $labels Имена source snapshot. @return void Проверяет collation study_groups.name, не догадкой casefold. */
    private static function collisions(\PDO $db, array $labels): void
    {
        if (count($labels) < 2) return;
        $row = $db->query("SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='study_groups' AND COLUMN_NAME='name'")->fetch(\PDO::FETCH_ASSOC);
        $collation = $row['COLLATION_NAME'] ?? '';
        if (!preg_match('/^utf8mb4_[A-Za-z0-9_]+$/D', $collation)) throw new Failure('LOCAL_SCHEMA_MISMATCH', 'Нужна подтверждённая UTF-8 структура локальных групп.', 4);
        $parts = array_fill(0, count($labels), 'SELECT CAST(? AS CHAR CHARACTER SET utf8mb4) AS label');
        $q = $db->prepare('SELECT MIN(label) AS group_name,COUNT(*) AS n FROM (' . implode(' UNION ALL ', $parts)
            . ') source_labels GROUP BY label COLLATE ' . $collation . ' HAVING COUNT(*)>1');
        $q->execute($labels);
        if ($q->fetch(\PDO::FETCH_ASSOC)) throw new Failure('SOURCE_GROUP_COLLISION', 'Несколько меток источника совпадают по правилам сравнения целевой БД; автоматическое объединение запрещено.', 4);
    }
}
