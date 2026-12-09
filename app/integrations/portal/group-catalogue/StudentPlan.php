<?php
declare(strict_types=1);
namespace PeopleProject\Portal\GroupCatalogue;

/** Сопоставляет только source+номер; совпадение email/ФИО никогда не присваивает локальный профиль. */
final class StudentPlan
{
    /**
     * @param \PDO $db Собственная БД. @param string $source Явный источник. @param array $record Приватная каноническая запись.
     * @return array Приватный план; Presenter не выводит ФИО/email/номер, но sourceRowID остаётся связанными данными.
     */
    public static function make(\PDO $db, string $source, array $record): array
    {
        $mapped = self::mapping($db, $source, $record['number']);
        $q = $db->prepare('SELECT student_number FROM source_student_identities WHERE source=? AND source_row_id=?');
        $q->execute([$source, $record['rowId']]);
        $rowOwner = $q->fetchColumn();
        $conflict = $rowOwner !== false && $rowOwner !== $record['number'] ? 'SOURCE_ROW_ALREADY_CLAIMED' : null;
        $protected = $mapped !== null && self::protected($mapped);
        if ($mapped && !$protected && $mapped['current_group_id'] !== $mapped['managed_group_id']) $conflict = 'MANUAL_MEMBERSHIP_CHANGED';
        return ['record' => $record, 'mapping' => $mapped, 'action' => $mapped ? ($protected ? 'retain-local-profile' : 'update-source-profile') : 'create-source-student',
            'conflict' => $conflict];
    }

    /**
     * @param \PDO $db Собственная БД. @param string $source Источник. @param string $number Проверенный номер.
     * @return ?array Связь/локальные flags и membership; пароль и MAX-секреты не читаются.
     */
    public static function mapping(\PDO $db, string $source, string $number): ?array
    {
        $q = $db->prepare("SELECT i.*,u.id AS local_id,u.name AS local_name,u.email AS local_email,u.active,u.directory_enabled,m.group_id AS current_group_id,
            EXISTS(SELECT 1 FROM user_roles r WHERE r.user_id=i.user_id AND r.role='student') AS student_role,
            EXISTS(SELECT 1 FROM user_roles r WHERE r.user_id=i.user_id AND r.role<>'student') AS other_role,
            EXISTS(SELECT 1 FROM directory_users d WHERE d.user_id=i.user_id) AS catalogue_binding,
            EXISTS(SELECT 1 FROM onec_teacher_identities t WHERE t.user_id=i.user_id) AS teacher_binding
            FROM source_student_identities i LEFT JOIN users u ON u.id=i.user_id
            LEFT JOIN group_memberships m ON m.user_id=i.user_id WHERE i.source=? AND i.student_number=?");
        $q->execute([$source, $number]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @param array $mapped Локальное состояние. @return bool Ручные/административные/чужие профили сохраняются целиком; права источником не повышаются. */
    public static function protected(array $mapped): bool
    {
        return !(bool)$mapped['origin_owned'] || !$mapped['local_id'] || $mapped['local_email'] !== null
            || !(bool)$mapped['student_role'] || (bool)$mapped['other_role']
            || (bool)$mapped['catalogue_binding'] || (bool)$mapped['teacher_binding'];
    }
}
