<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/integrations/portal/group-catalogue/bootstrap.php';
require_once __DIR__ . '/source-groups-db-fixture.php';
use PeopleProject\Portal\GroupCatalogue\{GroupWriter,StudentIdentity};

$checks = 0;
$config = sg_db_configuration();
$db = $config['database'];
$pdo = new PDO('mysql:host=127.0.0.1;port=13327;dbname=' . $db['name'] . ';charset=utf8mb4', $db['user'], $db['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
if (sg_db_count($pdo, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='lkstudent'") !== 0) {
    throw new RuntimeException('Fixture lkstudent already exists; no table changed');
}
$tag = 'SG' . bin2hex(random_bytes(3));
$provider = 'source-groups-' . strtolower($tag);
$groupA = $tag . '-A'; $groupB = $tag . '-B';
$folder = sys_get_temp_dir() . '/source-groups-db-' . bin2hex(random_bytes(6));
mkdir($folder, 0700); mkdir($folder . '/public', 0700);
$source = $folder . '/source.json'; $app = $folder . '/app.json'; $module = $folder . '/module.php';
$config['integrations']['onec']['groupProvider'] = $provider;
sg_db_private($app, $config);
sg_db_private($source, ['version' => 1, 'settings' => ['enabled' => true, 'host' => '127.0.0.1', 'port' => 13327,
    'database' => $db['name'], 'username' => $db['user'], 'password' => $db['password'], 'tls' => false]]);
$moduleConfig = ['documentRoot' => $folder . '/public', 'appConfigFile' => $app,
    'sourceGroups' => ['enabled' => true, 'groupProvider' => $provider, 'allowApply' => true, 'allowRoster' => true],
    'profiles' => ['students' => ['enabled' => true, 'settingsFile' => $source, 'allowedHosts' => ['127.0.0.1'], 'allowPlaintextLoopback' => true]]];
sg_db_private($module, $moduleConfig, true);
$manualUser = GroupWriter::uuid();
$manualGroups = [];
$fixtureCreated = false;
try {
    $pdo->exec('CREATE TABLE lkstudent(id INT NOT NULL PRIMARY KEY,zachetka VARCHAR(45),`group` VARCHAR(15),surname VARCHAR(45),name VARCHAR(45),patronymic VARCHAR(45),email VARCHAR(45)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $fixtureCreated = true;
    $mail = strtolower($tag) . '@example.test';
    sg_db_source($pdo, 1, '00001', $groupA, $mail);
    sg_db_source($pdo, 2, '00002', $groupB, 'second@example.test');
    $q = $pdo->prepare("INSERT INTO users(id,name,email,password_hash,active,directory_enabled) VALUES(?,'Учебный Студент',?,'!unusable-test!',1,1)");
    $q->execute([$manualUser, $mail]);
    $messagesBefore = sg_db_count($pdo, 'SELECT COUNT(*) FROM notifications');
    $list = sg_db_run(['--list'], $module);
    sg_db_check($list['groupNames'] === [$groupA, $groupB] && !$list['peopleRead'], 'Native complete labels only');
    $preview = sg_db_run([], $module);
    sg_db_check($preview['counts']['createDraft'] === 2, 'Group preview missing create diff');
    sg_db_check(sg_db_count($pdo, 'SELECT COUNT(*) FROM directory_groups WHERE provider_id=?', [$provider]) === 0, 'Preview wrote groups');
    sg_db_run(['--apply', '--hash', str_repeat('0', 64)], $module, 'PREVIEW_CHANGED');
    sg_db_run(['--apply', '--hash', $preview['hash']], $module);
    sg_db_check(sg_db_count($pdo, 'SELECT COUNT(*) FROM directory_groups WHERE provider_id=?', [$provider]) === 2, 'Group mapping not applied');
    sg_db_check(sg_db_count($pdo, 'SELECT COUNT(*) FROM study_groups g JOIN directory_groups d ON d.group_id=g.id WHERE d.provider_id=? AND (g.leader_id IS NOT NULL OR g.curator_id IS NOT NULL)', [$provider]) === 0, 'Source assigned responsible roles');
    $roster = sg_db_run(['--roster', '--all-groups'], $module);
    $visible = json_encode($roster, JSON_UNESCAPED_UNICODE);
    sg_db_check(!str_contains($visible, 'Учебный') && !str_contains($visible, $mail) && !str_contains($visible, '"00001"'), 'Preview leaked direct PII');
    sg_db_apply(['--roster', '--all-groups'], $module);
    $links = sg_db_links($pdo, $provider);
    sg_db_check(count($links) === 2 && $links['00001'] !== $manualUser, 'Source auto-linked existing email/name profile');
    $q = $pdo->prepare('SELECT u.email,u.active,u.password_hash,i.notification_email FROM users u JOIN source_student_identities i ON i.user_id=u.id WHERE i.source=? AND i.student_number=?');
    $q->execute([$provider, '00001']); $created = $q->fetch();
    sg_db_check($created['email'] === null && (int)$created['active'] === 1 && !password_verify('anything', $created['password_hash']), 'External source profile received local credentials');
    sg_db_check($created['notification_email'] === $mail, 'Contact not stored in source map');
    sg_db_check(sg_db_count($pdo, "SELECT COUNT(*) FROM user_roles WHERE user_id=? AND role='student'", [$links['00001']]) === 1, 'Student role missing');
    sg_db_apply(['--roster', '--all-groups'], $module);
    sg_db_check(count(sg_db_links($pdo, $provider)) === 2, 'Repeated import created duplicate profiles');
    sg_db_source($pdo, 3, '00001', $groupB, 'duplicate@example.test');
    sg_db_run(['--roster', '--group', $groupA], $module, 'SOURCE_STUDENT_NUMBER_DUPLICATE');
    $pdo->exec('DELETE FROM lkstudent WHERE id=3');
    $pdo->exec('UPDATE lkstudent SET zachetka=NULL WHERE id=1');
    sg_db_run(['--roster', '--group', $groupA], $module, 'SOURCE_STUDENT_NUMBER_REQUIRED');
    $pdo->exec("UPDATE lkstudent SET zachetka='00001' WHERE id=1");
    $limited = $moduleConfig; $limited['sourceGroups']['maxStudents'] = 1;
    sg_db_private($folder . '/limited.php', $limited, true);
    sg_db_run(['--roster', '--all-groups'], $folder . '/limited.php', 'SOURCE_ROSTER_LIMIT');
    sg_db_check(sg_db_count($pdo, 'SELECT COUNT(*) FROM group_memberships WHERE user_id IN (?,?)', array_values($links)) === 2, 'Incomplete snapshot pruned membership');
    $q = $pdo->prepare('UPDATE lkstudent SET `group`=? WHERE id=1'); $q->execute([$groupB]);
    sg_db_apply(['--roster', '--group', $groupA], $module);
    sg_db_check(sg_db_count($pdo, 'SELECT COUNT(*) FROM group_memberships WHERE user_id=?', [$links['00001']]) === 0, 'Empty complete selected group did not detach own membership');
    sg_db_check(sg_db_count($pdo, "SELECT COUNT(*) FROM user_roles WHERE user_id=? AND role='student'", [$links['00001']]) === 1, 'Missing source person lost role');
    sg_db_check(count(sg_db_links($pdo, $provider)) === 2, 'Missing source person was deleted');
    $q->execute([$groupA]);
    sg_db_apply(['--roster', '--group', $groupA], $module);
    $groups = $pdo->prepare('SELECT g.name,g.id FROM study_groups g JOIN directory_groups d ON d.group_id=g.id WHERE d.provider_id=?');
    $groups->execute([$provider]); $groupIds = $groups->fetchAll(PDO::FETCH_KEY_PAIR);
    $q = $pdo->prepare('UPDATE group_memberships SET group_id=? WHERE user_id=?'); $q->execute([$groupIds[$groupB], $links['00001']]);
    $conflict = sg_db_run(['--roster', '--group', $groupA], $module);
    sg_db_check(count($conflict['roster']['conflicts']) === 1, 'Manual membership change not detected');
    sg_db_run(['--roster', '--group', $groupA, '--apply', '--hash', $conflict['hash']], $module, 'SOURCE_SYNC_CONFLICT');
    sg_db_check(sg_db_count($pdo, 'SELECT COUNT(*) FROM group_memberships WHERE user_id=? AND group_id=?', [$links['00001'], $groupIds[$groupB]]) === 1, 'Manual membership overwritten');
    $q->execute([$groupIds[$groupA], $links['00001']]);
    $q = $pdo->prepare("INSERT INTO user_roles(user_id,role) VALUES(?,'admin')"); $q->execute([$links['00001']]);
    $pdo->exec("UPDATE lkstudent SET name='Изменённый' WHERE id=1");
    $protected = sg_db_apply(['--roster', '--group', $groupA], $module);
    sg_db_check($protected['roster']['retainedLocalProfiles'] === 1, 'Admin profile not retained');
    $q = $pdo->prepare('SELECT name FROM users WHERE id=?'); $q->execute([$links['00001']]);
    sg_db_check($q->fetchColumn() === 'Учебный Студент', 'Source overwrote admin name');
    $q = $pdo->prepare("DELETE FROM user_roles WHERE user_id=? AND role='admin'"); $q->execute([$links['00001']]);
    $pdo->exec("UPDATE lkstudent SET name='Студент' WHERE id=1");
    $q = $pdo->prepare('UPDATE lkstudent SET email=? WHERE id=2'); $q->execute(['not-an-email']);
    sg_db_apply(['--roster', '--group', $groupB], $module);
    sg_db_check(sg_db_count($pdo, 'SELECT COUNT(*) FROM source_student_identities WHERE source=? AND student_number=? AND notification_email IS NULL', [$provider, '00002']) === 1, 'Invalid source contact invented delivery address');
    $identity = StudentIdentity::resolveByTrustedStudentNumber($pdo, $provider, '00001');
    sg_db_check($identity['id'] === $links['00001'] && $identity['roles'] === ['student'], 'Trusted-number resolver lost leading zeros or roles');
    sg_db_check(StudentIdentity::resolveByTrustedStudentNumber($pdo, $provider, '0001') === null, 'Resolver guessed a different number');
    $q = $pdo->prepare('UPDATE users SET active=0 WHERE id=?'); $q->execute([$links['00001']]);
    sg_db_check(StudentIdentity::resolveByTrustedStudentNumber($pdo, $provider, '00001') === null, 'Resolver ignored fresh deactivation');
    $q = $pdo->prepare('UPDATE users SET active=1 WHERE id=?'); $q->execute([$links['00001']]);
    sg_db_check(sg_db_count($pdo, 'SELECT COUNT(*) FROM notifications') === $messagesBefore, 'Source sync created notifications');
    echo "PASS: $checks native source group/roster checks (synthetic isolated *_test)\n";
} finally {
    $links = sg_db_links($pdo, $provider);
    foreach ($links as $id) {
        $pdo->prepare('DELETE FROM group_memberships WHERE user_id=?')->execute([$id]);
        $pdo->prepare('DELETE FROM user_roles WHERE user_id=?')->execute([$id]);
    }
    $pdo->prepare('DELETE FROM source_student_identities WHERE source=?')->execute([$provider]);
    foreach ($links as $id) $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$id]);
    $q = $pdo->prepare('SELECT group_id FROM directory_groups WHERE provider_id=?'); $q->execute([$provider]); $ids = $q->fetchAll(PDO::FETCH_COLUMN);
    $pdo->prepare('DELETE FROM directory_groups WHERE provider_id=?')->execute([$provider]);
    foreach ($ids as $id) $pdo->prepare('DELETE FROM study_groups WHERE id=?')->execute([$id]);
    $pdo->prepare('DELETE FROM directory_sources WHERE id=?')->execute([$provider]);
    $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$manualUser]);
    if ($fixtureCreated) $pdo->exec('DROP TABLE lkstudent');
    foreach (glob($folder . '/*') as $file) if (is_file($file)) unlink($file);
    rmdir($folder . '/public'); rmdir($folder);
}
