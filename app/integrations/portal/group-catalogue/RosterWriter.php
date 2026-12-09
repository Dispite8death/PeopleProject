<?php
declare(strict_types=1);
namespace PeopleProject\Portal\GroupCatalogue;

/** Записывает только свои source-only студенческие профили; источник не получает права admin/локальный вход. */
final class RosterWriter
{
    /**
     * @param \PDO $db Собственная БД в общей транзакции. @param string $source Источник.
     * @param array $plan Приватный бесконфликтный полный diff. @param array<string,string> $groups Фактические ID после GroupWriter.
     * @return void Существующие люди/роли/история не удаляются; уведомления не создаются.
     */
    public static function apply(\PDO $db, string $source, array $plan, array $groups): void
    {
        if (!$db->inTransaction()) throw new \LogicException('Roster writer requires transaction.');
        foreach ($plan['people'] as $item) {
            if ($item['action'] === 'retain-local-profile') continue;
            $record = $item['record'];
            $userId = $item['mapping']['user_id'] ?? self::create($db, $record['name']);
            $groupId = $groups[$record['group']] ?? $plan['scope'][$record['group']];
            self::person($db, $source, $userId, $record, $groupId, $item['mapping'] !== null);
        }
        foreach ($plan['prune'] as $item) {
            if ($item['action'] !== 'detach-owned-membership') continue;
            $mapped = $item['mapping'];
            $q = $db->prepare('DELETE FROM group_memberships WHERE user_id=? AND group_id=?');
            $q->execute([$mapped['user_id'], $mapped['managed_group_id']]);
            $q = $db->prepare('UPDATE source_student_identities SET managed_group_id=NULL WHERE source=? AND student_number=? AND managed_group_id=?');
            $q->execute([$source, $mapped['student_number'], $mapped['managed_group_id']]);
        }
    }

    /** @param \PDO $db Собственная БД под mutex. @param string $name Настоящее ФИО источника. @return string Новый userID; email=NULL и заведомо непригодный локальный password verifier, без писем/ссылок. */
    private static function create(\PDO $db, string $name): string
    {
        $id = GroupWriter::uuid();
        $disabledVerifier = '!source-only!' . bin2hex(random_bytes(32));
        $q = $db->prepare('INSERT INTO users(id,name,email,password_hash,active,directory_enabled,created_at) VALUES(?,?,NULL,?,1,1,UTC_TIMESTAMP())');
        $q->execute([$id, $name, $disabledVerifier]);
        $q = $db->prepare("INSERT INTO user_roles(user_id,role) VALUES(?,'student')");
        $q->execute([$id]);
        return $id;
    }

    /**
     * @param \PDO $db Собственная БД под mutex. @param string $source Источник. @param string $id Собственный userID.
     * @param array $row Канонические ПДн, не журналируются. @param string $group ID группы. @param bool $existing Существующая own-связь.
     * @return void Меняет только имя/source-map/свою membership; пароль/email/активность/роли имеющегося профиля не трогает.
     */
    private static function person(\PDO $db, string $source, string $id, array $row, string $group, bool $existing): void
    {
        $q = $db->prepare('UPDATE users SET name=? WHERE id=?');
        $q->execute([$row['name'], $id]);
        if ($existing) {
            $q = $db->prepare('UPDATE source_student_identities SET source_row_id=?,notification_email=?,managed_group_id=?,source_hash=?,last_seen_at=UTC_TIMESTAMP() WHERE source=? AND student_number=? AND user_id=?');
            $q->execute([$row['rowId'], $row['email'], $group, $row['hash'], $source, $row['number'], $id]);
        } else {
            $q = $db->prepare('INSERT INTO source_student_identities(source,student_number,source_row_id,user_id,origin_owned,notification_email,managed_group_id,source_hash) VALUES(?,?,?,?,1,?,?,?)');
            $q->execute([$source, $row['number'], $row['rowId'], $id, $row['email'], $group, $row['hash']]);
        }
        $q = $db->prepare('INSERT INTO group_memberships(user_id,group_id) VALUES(?,?) ON DUPLICATE KEY UPDATE group_id=VALUES(group_id)');
        $q->execute([$id, $group]);
    }
}
