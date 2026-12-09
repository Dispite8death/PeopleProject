<?php
declare(strict_types=1);

/** CLI-only вымышленные группы/люди E2E; не каталог университета, не fixture рабочего сайта. */
require dirname(__DIR__, 2) . '/app/database.php';
require dirname(__DIR__, 2) . '/app/backend/support.php';
if (PHP_SAPI !== 'cli' || getenv('POKEMON_ONEC_E2E') !== 'synthetic-only') exit(1);
$config = app_config();
if ($config['database']['host'] !== '127.0.0.1' || $config['database']['port'] !== 13327
    || !str_ends_with($config['database']['name'], '_test') || $config['mail']['enabled'] || $config['max']['enabled']) {
    throw new RuntimeException('Own test database and disabled delivery required.');
}
$db = database();
if (($argv[1] ?? '') === 'status') {
    echo json_encode(['requests' => rows($db, 'SELECT id,title,lifecycle,workflow FROM requests ORDER BY created_at,id'),
        'invitations' => rows($db, 'SELECT request_id,user_id,response FROM invitations ORDER BY request_id,user_id'),
        'emailJobs' => (int)row($db, 'SELECT COUNT(*) n FROM email_outbox')['n'],
        'maxJobs' => (int)row($db, 'SELECT COUNT(*) n FROM max_outbox')['n']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}
if (($argv[1] ?? '') !== 'seed') throw new RuntimeException('Explicit seed/status operation required.');
execute_sql($db, "UPDATE users SET name=CASE id WHEN 'student' THEN 'Анна · тест' WHEN 'student2' THEN 'Борис · тест'
    WHEN 'outsider' THEN 'Глеб · другая группа' ELSE name END");
execute_sql($db, "INSERT INTO users(id,name,email,password_hash,active) SELECT 'student3','Вера · тест',NULL,password_hash,1 FROM users WHERE id='student'");
execute_sql($db, "INSERT INTO user_roles(user_id,role) VALUES('student3','student')");
execute_sql($db, "UPDATE study_groups SET name='ТЕСТ-ГРУППА-1С',curator_id=NULL,leader_id=NULL,status='draft' WHERE id='g1'");
execute_sql($db, "INSERT INTO study_groups(id,name,faculty,status) VALUES('g2','ТЕСТ-ДРУГАЯ-ГРУППА','','draft')");
execute_sql($db, "INSERT INTO group_memberships(user_id,group_id) VALUES('student3','g1'),('outsider','g2')");
execute_sql($db, "INSERT INTO directory_sources(id,label) VALUES('onec-e2e-directory','Only synthetic E2E catalogue')");
foreach ([['group-one', 'g1'], ['group-two', 'g2']] as [$external, $group]) {
    execute_sql($db, "INSERT INTO directory_groups(provider_id,external_id,group_id,source_hash) VALUES('onec-e2e-directory',?,?,?)", [$external, $group, str_repeat('0', 64)]);
}
echo "Synthetic E2E students/groups seeded; no delivery enabled.\n";
