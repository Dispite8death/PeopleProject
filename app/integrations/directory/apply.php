<?php
declare(strict_types=1);
require_once __DIR__ . '/write.php';

/**
 * Применяет подтверждённую выгрузку атомарно; отсутствующие записи не удаляются.
 * @param WorkspaceService $service Администратор приложения; вызывает метод внутри command().
 * @param array<string,mixed> $document Исходный JSON выгрузки без секретов/паролей.
 * @param string $expectedHash Хеш предварительного просмотра этого же документа.
 * @return array<string,mixed> Итоги либо прежние итоги точного повторения snapshotId.
 * @throws ApiProblem 409 при изменении документа/повторе ID с другим содержимым, 422 при конфликтах.
 */
function directory_apply(WorkspaceService $service, array $document, string $expectedHash): array
{
    require_role($service->viewer, 'admin');
    if (!$service->db->inTransaction()) throw new LogicException('Directory apply requires command transaction.');
    $doc = directory_validate($document);
    $hash = integration_hash($document);
    if (!hash_equals($hash, $expectedHash)) problem(409, 'STATE_CHANGED', 'Выгрузка изменилась после предварительного просмотра.');
    $previous = row($service->db, 'SELECT payload_hash,summary_json FROM directory_sync_runs WHERE provider_id=? AND snapshot_id=?', [$doc['provider'], $doc['snapshotId']]);
    if ($previous) {
        if (!hash_equals($previous['payload_hash'], $hash)) problem(409, 'IDEMPOTENCY_CONFLICT', 'snapshotId уже использован с другим документом.');
        return json_decode($previous['summary_json'], true, 32, JSON_THROW_ON_ERROR);
    }
    $plan = directory_preview($service->db, $document);
    if ($plan['conflicts']) problem(422, 'DIRECTORY_CONFLICT', 'Сначала разрешите конфликты привязок.', ['conflicts' => $plan['conflicts']]);
    $latest = row($service->db, 'SELECT MAX(generated_at) AS generated_at FROM directory_sync_runs WHERE provider_id=?', [$doc['provider']]);
    if (($latest['generated_at'] ?? null) !== null && $doc['generatedAt'] < $latest['generated_at']) {
        problem(409, 'DIRECTORY_STALE_SNAPSHOT', 'Выгрузка старше уже применённой. Обновите данные источника.');
    }
    execute_sql($service->db, 'INSERT IGNORE INTO directory_sources(id,label) VALUES(?,?)', [$doc['provider'], $doc['provider']]);
    foreach ($doc['groups'] as $group) directory_write_group($service->db, $doc['provider'], $group);
    foreach ($doc['users'] as $person) directory_write_user($service, $doc['provider'], $person);
    $summary = ['snapshotId' => $doc['snapshotId'], 'hash' => $plan['hash'], 'groupsProcessed' => count($doc['groups']),
        'usersProcessed' => count($doc['users']), 'localAdminsRetained' => count(array_filter($plan['users'], fn($u) => $u['action'] === 'retain-local-admin')), 'missingUsersRetained' => $plan['missingUsersRetained'],
        'missingPolicy' => 'retain', 'notificationsCreated' => 0];
    execute_sql($service->db, 'INSERT INTO directory_sync_runs(id,provider_id,snapshot_id,payload_hash,summary_json,created_by,generated_at) VALUES(?,?,?,?,?,?,?)',
        [new_id(), $doc['provider'], $doc['snapshotId'], $plan['hash'], json_encode($summary, JSON_THROW_ON_ERROR), $service->viewer['id'], $doc['generatedAt']]);
    return $summary;
}
