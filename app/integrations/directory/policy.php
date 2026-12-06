<?php
declare(strict_types=1);

/**
 * Проверяет изменения ролей/группы источника до записи, не ослабляя местные ограничения.
 * @param PDO $db БД приложения.
 * @param string $userId Уже связанный локальный человек.
 * @param array<string,mixed> $person Запись из канонической выгрузки.
 * @param string $provider Источник внешней группы.
 * @return ?string Причина ручного разрешения конфликта либо null.
 */
function directory_role_conflict(PDO $db, string $userId, array $person, string $provider): ?string
{
    $roles = array_column(rows($db, 'SELECT role FROM user_roles WHERE user_id=?', [$userId]), 'role');
    if (in_array('admin', $roles, true)) return null; // Локальные администраторы источником не меняются.
    $removed = array_diff($roles, $person['roles'], ['leader']);
    if (in_array('student', $removed, true) && row($db, "SELECT i.id FROM invitations i JOIN requests r ON r.id=i.request_id WHERE i.user_id=? AND i.response IN ('accepted','reserved') AND r.lifecycle='active' LIMIT 1", [$userId])) {
        return 'Сначала завершите активные участия/резерв: роль студента нельзя снять автоматически.';
    }
    if (in_array('curator', $removed, true) && row($db, 'SELECT id FROM study_groups WHERE curator_id=? LIMIT 1', [$userId])) {
        return 'Сначала назначьте другого куратора в связанных группах.';
    }
    if (row($db, 'SELECT id FROM study_groups WHERE leader_id=? LIMIT 1', [$userId])) {
        $group = $person['groupExternalId'] === null ? null : row($db, 'SELECT group_id FROM directory_groups WHERE provider_id=? AND external_id=?', [$provider, $person['groupExternalId']]);
        $membership = row($db, 'SELECT group_id FROM group_memberships WHERE user_id=?', [$userId]);
        if (!in_array('student', $person['roles'], true) || !$group || $group['group_id'] !== ($membership['group_id'] ?? null)) {
            return 'Перед переводом старосты назначьте замену в его группе.';
        }
    }
    return null;
}
