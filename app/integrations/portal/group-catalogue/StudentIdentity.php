<?php
declare(strict_types=1);
namespace PeopleProject\Portal\GroupCatalogue;

/** Мост только для уже подтверждённого движком номера студбилета; сам не аутентифицирует пользователя. */
final class StudentIdentity
{
    /**
     * @param \PDO $db Собственная БД мероприятий. @param string $source Фиксированный источник из закрытого конфига владельца.
     * @param string $number Уже проверенный серверным ЛК номер, НИКОГДА не query/body/header/cookie клиента.
     * @return ?array{id:string,roles:list<string>,active:bool,directoryEnabled:bool} Свежая локальная проекция/null.
     * Не угадывает session-поля, не создаёт профиль/роль, не читает внешнюю БД, email или ФИО.
     */
    public static function resolveByTrustedStudentNumber(\PDO $db, string $source, string $number): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $source)) return null;
        try { $number = StudentRecord::number($number); } catch (Failure) { return null; }
        $q = $db->prepare('SELECT u.id,u.active,u.directory_enabled FROM source_student_identities i JOIN users u ON u.id=i.user_id WHERE i.source=? AND i.student_number=?');
        $q->execute([$source, $number]);
        $user = $q->fetch(\PDO::FETCH_ASSOC);
        if (!$user || $q->fetch(\PDO::FETCH_ASSOC) || !(bool)$user['active'] || !(bool)$user['directory_enabled']) return null;
        $q = $db->prepare('SELECT role FROM user_roles WHERE user_id=? ORDER BY role');
        $q->execute([$user['id']]);
        $roles = $q->fetchAll(\PDO::FETCH_COLUMN);
        if (!$roles) return null;
        return ['id' => $user['id'], 'roles' => $roles, 'active' => true, 'directoryEnabled' => true];
    }
}
