<?php
declare(strict_types=1);

/** Добавляет только синтетический MVC-сценарий после backend-fixture prepare в выделенной *_test БД. */
if (PHP_SAPI !== 'cli' || !getenv('POKEMON_CONFIG')) exit(1);
require dirname(__DIR__, 2) . '/app/database.php';
require dirname(__DIR__, 2) . '/app/backend/support.php';
if (!str_ends_with(app_config()['database']['name'], '_test')) throw new RuntimeException('Только отдельная тестовая БД.');
$db = database();
$db->beginTransaction();
try {
    execute_sql($db, 'UPDATE users SET active=1,directory_enabled=1');
    execute_sql($db, "INSERT INTO group_memberships(user_id,group_id) VALUES('outsider','g1')");
    $start = gmdate('Y-m-d H:i:s', time() + 86400);
    $end = gmdate('Y-m-d H:i:s', time() + 90000);
    // Автор без приглашения и член той же группы всё равно не должен получить студенческую карточку.
    execute_sql($db, "INSERT INTO requests(id,author_id,title,description,type,location,starts_at,ends_at,audience,participant_limit,lifecycle) VALUES(?,?,?,?,?,?,?,?,?,1,'active')", [
        'portal-event', 'outsider', 'MVC <script>alert(1)</script>', 'Только синтетические данные для проверки MVC.',
        'event', 'Тестовая аудитория', $start, $end, 'selected',
    ]);
    execute_sql($db, "INSERT INTO group_approvals(id,request_id,group_id,decision,decided_by) VALUES('portal-approval','portal-event','g1','approved','teacher')");
    execute_sql($db, "INSERT INTO invitations(id,request_id,user_id,group_id,response) VALUES('portal-invite','portal-event','student','g1','pending')");
    $db->commit();
} catch (Throwable $error) {
    if ($db->inTransaction()) $db->rollBack();
    throw $error;
}
echo "MVC synthetic fixture: OK\n";
