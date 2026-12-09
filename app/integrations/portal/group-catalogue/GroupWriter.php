<?php
declare(strict_types=1);
namespace PeopleProject\Portal\GroupCatalogue;

/** Пишет только собственную БД под общей блокировкой. Внешнее соединение не передаётся writer. */
final class GroupWriter
{
    /** @param \PDO $db БД в транзакции под command_mutex. @param array $plan Проверенный бесконфликтный план. @return array<string,string> label→локальный ID; существующие записи не перезаписываются. */
    public static function groups(\PDO $db, array $plan): array
    {
        if (!$db->inTransaction()) throw new \LogicException('Group writer requires transaction.');
        $q = $db->prepare('INSERT IGNORE INTO directory_sources(id,label) VALUES(?,?)');
        $q->execute([$plan['provider'], $plan['provider']]);
        $result = [];
        foreach ($plan['groups'] as $group) {
            $id = $group['groupId'];
            if ($group['action'] === 'create-draft') {
                $id = self::uuid();
                $q = $db->prepare("INSERT INTO study_groups(id,name,faculty,curator_id,leader_id,status) VALUES(?,?,'',NULL,NULL,'draft')");
                $q->execute([$id, $group['name']]);
                $q = $db->prepare('INSERT INTO directory_groups(provider_id,external_id,group_id,source_hash) VALUES(?,?,?,?)');
                $q->execute([$plan['provider'], $group['externalId'], $id, hash('sha256', 'lkstudent.group/label-v1:' . $group['name'])]);
            }
            $result[$group['name']] = $id;
        }
        return $result;
    }

    /** @return string Новый криптографически случайный UUIDv4 без обращения к БД/внешним ID. */
    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
        $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
