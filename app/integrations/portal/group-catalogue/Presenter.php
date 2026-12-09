<?php
declare(strict_types=1);
namespace PeopleProject\Portal\GroupCatalogue;

/** Публичный для CLI результат отделён от приватного плана с ФИО/номерами/email. */
final class Presenter
{
    /**
     * @param array $snapshot Приватный source snapshot. @param string $provider Явный источник.
     * @return array Только список групп и metadata, без реквизитов и отдельных людей.
     */
    public static function catalogue(array $snapshot, string $provider): array
    {
        return ['ok' => true, 'mode' => 'list', 'complete' => true, 'provider' => $provider,
            'projection' => 'lkstudent.group', 'dataClass' => 'group-labels-only', 'peopleRead' => false,
            'groupNames' => $snapshot['groupNames'], 'count' => count($snapshot['groupNames']),
            'keyStrategy' => 'label-v1-sha256-base64url; not-university-id; rename-is-new-key', 'sourceWrites' => 0];
    }

    /** @param array $plan Приватный group/roster diff. @param string $mode preview/apply. @return array Без ФИО/email/номеров; sourceRowID в roster тоже является метаданными ПДн. */
    public static function plan(array $plan, string $mode): array
    {
        $groups = $plan['groupPlan'];
        $result = ['ok' => true, 'mode' => $mode, 'complete' => true, 'provider' => $groups['provider'], 'hash' => $plan['hash'],
            'dataClass' => $plan['roster'] === null ? 'group-labels-only' : 'personal-data-roster-metadata',
            'groupNames' => $plan['snapshot']['groupNames'], 'groups' => $groups['groups'], 'counts' => $groups['counts'],
            'conflicts' => $groups['conflicts'], 'missingGroupsRetained' => $groups['missingGroupsRetained'],
            'sourceWrites' => 0, 'notificationsCreated' => 0, 'keyStrategy' => 'label-v1-sha256-base64url; not-university-id'];
        if ($plan['roster'] !== null) $result['roster'] = self::roster($plan['roster']);
        return $result;
    }

    /** @param array $roster Приватные people/prune. @return array Счётчики/actions/sourceRowID; ФИО, номер и контакт не сериализуются. */
    private static function roster(array $roster): array
    {
        $changes = [];
        $warnings = [];
        foreach ($roster['people'] as $item) {
            $changes[] = ['sourceRowId' => $item['record']['rowId'], 'group' => $item['record']['group'], 'action' => $item['action'], 'conflict' => $item['conflict']];
            array_push($warnings, ...$item['record']['warnings']);
        }
        foreach ($roster['prune'] as $item) $changes[] = ['sourceRowId' => $item['mapping']['source_row_id'], 'action' => $item['action'], 'conflict' => $item['conflict']];
        $actions = array_column($changes, 'action');
        return ['selectedGroups' => array_keys($roster['scope']), 'sourceStudents' => count($roster['people']),
            'createStudents' => count(array_filter($actions, static fn(string $a): bool => $a === 'create-source-student')),
            'retainedLocalProfiles' => count(array_filter($actions, static fn(string $a): bool => $a === 'retain-local-profile')),
            'detachOwnedMemberships' => count(array_filter($actions, static fn(string $a): bool => $a === 'detach-owned-membership')),
            'changes' => $changes, 'warnings' => $warnings, 'conflicts' => $roster['conflicts'], 'usersDeleted' => 0, 'rolesRemoved' => 0];
    }
}
