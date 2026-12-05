<?php
declare(strict_types=1);
// All fixtures are rolled back. This file never loads an external delivery transport.
if (PHP_SAPI !== 'cli' || !getenv('POKEMON_CONFIG')) exit(1);
require dirname(__DIR__) . '/app/database.php';
require __DIR__ . '/schedule-fixture.php';
$config = app_config()['database'];
if (!str_ends_with($config['name'], '_test') || !in_array($config['host'], ['127.0.0.1', 'localhost', '::1'], true)) throw new RuntimeException('Use a dedicated loopback *_test database.');
$db = database();
$passed = 0;
function integration_schedule(string $name, callable $test): void
{
    global $passed;
    try { $test(); $passed++; }
    catch (Throwable $error) { throw new RuntimeException("FAIL $name: {$error->getMessage()}", 0, $error); }
}
function schedule_test_counts(PDO $db): array
{
    $out = [];
    foreach (['study_groups', 'group_schedules', 'schedule_settings', 'notifications', 'email_outbox', 'max_outbox'] as $table) $out[$table] = (int)$db->query("SELECT COUNT(*) FROM $table")->fetchColumn();
    return $out;
}
$db->beginTransaction();
try {
    $prefix = 'schedule-' . bin2hex(random_bytes(4));
    $adminId = new_id(); $studentId = new_id(); $groupId = new_id();
    foreach ([[$adminId, 'admin'], [$studentId, 'student']] as [$id, $role]) {
        execute_sql($db, "INSERT INTO users (id, name, email, password_hash) VALUES (?, ?, ?, 'not-a-usable-password')", [$id, "Schedule $role", "$prefix-$role@example.test"]);
        execute_sql($db, 'INSERT INTO user_roles (user_id, role) VALUES (?, ?)', [$id, $role]);
    }
    execute_sql($db, "INSERT INTO user_roles (user_id, role) VALUES (?, 'leader')", [$studentId]);
    execute_sql($db, "INSERT INTO study_groups (id, name, leader_id, status) VALUES (?, ?, ?, 'active')", [$groupId, $prefix, $studentId]);
    execute_sql($db, 'INSERT INTO group_memberships (user_id, group_id) VALUES (?, ?)', [$studentId, $groupId]);
    $admin = ['id' => $adminId, 'roles' => ['admin']];
    $student = ['id' => $studentId, 'roles' => ['student', 'leader']];
    $settings = schedule_test_settings();
    integration_schedule('no schedule never free', function () use ($db, $groupId) {
        $empty = schedule_get($db, $groupId);
        schedule_test_assert(!$empty['exists'] && count($empty['days']) === 7, 'Expected seven-day empty schedule.');
        schedule_test_assert($empty['days'][6] === ['weekday' => 7, 'known' => true, 'dayOff' => ['numerator' => true, 'denominator' => true], 'lessons' => []], 'New editor schedule must show Sunday off by default.');
        schedule_test_assert(schedule_availability($db, $groupId, '2026-12-07 01:00:00', '2026-12-07 02:00:00')['status'] === 'unknown', 'Empty group became free.');
        schedule_test_assert(schedule_availability($db, $groupId, '2026-12-06T13:00:00+11:00', '2026-12-06T14:00:00+11:00')['status'] === 'unknown', 'Default editor Sunday must not publish an absent schedule.');
    });
    integration_schedule('admin required inside mutations', function () use ($db, $student, $groupId, $settings) {
        schedule_test_problem(fn() => schedule_save_settings($db, $student, $settings), 403);
        schedule_test_problem(fn() => schedule_save_group($db, $student, $groupId, schedule_test_document()), 403);
        schedule_test_problem(fn() => schedule_import_preview($db, $student, ['document' => []]), 403);
        schedule_test_problem(fn() => schedule_export($db, $student), 403);
    });
    integration_schedule('settings save and stale revision', function () use ($db, $admin, &$settings) {
        $settings = schedule_save_settings($db, $admin, $settings);
        schedule_test_assert($settings['revision'] === 1, 'Initial revision must be one.');
        schedule_test_problem(fn() => schedule_save_settings($db, $admin, schedule_test_settings()), 409, 'SCHEDULE_CHANGED');
    });
    integration_schedule('group save strict revision and source', function () use ($db, $admin, $groupId) {
        $input = schedule_test_document(); $input['source'] = 'original.pdf SHA-256 example';
        $saved = schedule_save_group($db, $admin, $groupId, $input);
        schedule_test_assert($saved['revision'] === 1 && $saved['exists'], 'Initial schedule revision.');
        schedule_test_problem(fn() => schedule_save_group($db, $admin, $groupId, $input), 409, 'SCHEDULE_CHANGED');
        $edit = schedule_document_fields($saved); unset($edit['source']);
        $saved = schedule_save_group($db, $admin, $groupId, $edit);
        schedule_test_assert($saved['source'] === $input['source'], 'Editing must preserve provenance.');
    });
    integration_schedule('database UTC adaptation and current membership', function () use ($db, $groupId, $studentId) {
        schedule_test_assert(schedule_availability($db, $groupId, '2026-12-06 21:30:00', '2026-12-06 22:00:00')['status'] === 'busy', 'SQL UTC timestamp not adapted.');
        schedule_test_assert(schedule_student_availability($db, $studentId, '2026-12-06 23:00:00', '2026-12-06 23:10:00')['status'] === 'free', 'Student free lookup failed.');
        schedule_test_assert(schedule_student_availability($db, 'no-membership', '2026-12-06 23:00:00', '2026-12-06 23:10:00')['status'] === 'unknown', 'Missing membership became free.');
    });
    integration_schedule('omitted Sunday is stored as a day off and used for students', function () use ($db, $admin, $groupId, $studentId) {
        $input = schedule_document_fields(schedule_get($db, $groupId));
        $input['days'] = array_slice($input['days'], 0, 6);
        $saved = schedule_save_group($db, $admin, $groupId, $input);
        schedule_test_assert(count($saved['days']) === 7 && $saved['days'][6] === ['weekday' => 7, 'known' => true, 'dayOff' => ['numerator' => true, 'denominator' => true], 'lessons' => []], 'Saved document lost the default Sunday.');
        foreach (['2026-12-06', '2026-12-13'] as $date) schedule_test_assert(schedule_student_availability($db, $studentId, "{$date}T13:00:00+11:00", "{$date}T14:00:00+11:00")['status'] === 'free', 'Sunday student availability must work in both week types.');
    });
    integration_schedule('explicit unknown Sunday survives save and lookup', function () use ($db, $admin, $groupId) {
        $original = schedule_document_fields(schedule_get($db, $groupId));
        $input = $original;
        $input['days'][6] = ['weekday' => 7, 'known' => false, 'dayOff' => ['numerator' => false, 'denominator' => false], 'lessons' => []];
        $saved = schedule_save_group($db, $admin, $groupId, $input);
        schedule_test_assert($saved['days'][6] === $input['days'][6], 'Explicit unknown Sunday was replaced during persistence.');
        schedule_test_assert(schedule_availability($db, $groupId, '2026-12-06T13:00:00+11:00', '2026-12-06T14:00:00+11:00')['status'] === 'unknown', 'Stored unknown Sunday became free.');
        $original['revision'] = $saved['revision'];
        schedule_save_group($db, $admin, $groupId, $original);
    });
    integration_schedule('dated Sunday occupation overrides the saved day off', function () use ($db, $admin, $groupId, $studentId) {
        $original = schedule_document_fields(schedule_get($db, $groupId));
        $input = $original;
        $input['days'] = array_slice($input['days'], 0, 6);
        $input['datedLessons'] = [['date' => '2026-12-06', 'period' => 3, 'subject' => 'Воскресный экзамен']];
        $saved = schedule_save_group($db, $admin, $groupId, $input);
        schedule_test_assert(schedule_student_availability($db, $studentId, '2026-12-06T12:00:00+11:00', '2026-12-06T13:00:00+11:00')['status'] === 'busy', 'A dated Sunday lesson must block student selection.');
        schedule_test_assert(schedule_student_availability($db, $studentId, '2026-12-06T13:20:00+11:00', '2026-12-06T14:00:00+11:00')['status'] === 'free', 'Sunday should become free at the dated lesson end.');
        $original['revision'] = $saved['revision'];
        schedule_save_group($db, $admin, $groupId, $original);
    });
    integration_schedule('explicit weekly Sunday lesson remains configurable', function () use ($db, $admin, $groupId) {
        $original = schedule_document_fields(schedule_get($db, $groupId));
        $input = $original;
        $input['days'][6] = ['weekday' => 7, 'known' => true, 'dayOff' => ['numerator' => false, 'denominator' => false], 'lessons' => [['period' => 3, 'split' => false, 'subject' => 'Воскресная практика']]];
        $saved = schedule_save_group($db, $admin, $groupId, $input);
        foreach (['2026-12-06', '2026-12-13'] as $date) schedule_test_assert(schedule_availability($db, $groupId, "{$date}T12:00:00+11:00", "{$date}T13:00:00+11:00")['status'] === 'busy', 'Stored weekly Sunday occupation must override the default.');
        $original['revision'] = $saved['revision'];
        schedule_save_group($db, $admin, $groupId, $original);
    });
    integration_schedule('switch single or remove referenced bells rejects without writes', function () use ($db, $admin, $settings) {
        $single = $settings; $single['weekMode'] = 'single'; $single['anchorDate'] = $single['anchorType'] = null;
        $error = schedule_test_problem(fn() => schedule_save_settings($db, $admin, $single), 409, 'SCHEDULE_SETTINGS_CONFLICT');
        schedule_test_assert(!empty($error->fields['conflicts'][0]['groupName']), 'Conflict details must identify the group.');
        $deleted = $settings; array_shift($deleted['bells']);
        schedule_test_problem(fn() => schedule_save_settings($db, $admin, $deleted), 409, 'SCHEDULE_SETTINGS_CONFLICT');
        schedule_test_assert(schedule_settings($db)['revision'] === $settings['revision'], 'Failed setting changed revision.');
    });
    integration_schedule('unresolved source markers cannot silently disappear', function () use ($db, $admin, $groupId) {
        $old = schedule_get($db, $groupId);
        $draft = schedule_document_fields($old); $draft['status'] = 'draft'; $draft['reviewNotes'] = ['Проверить обрезанную ячейку'];
        $saved = schedule_save_group($db, $admin, $groupId, $draft);
        $drop = schedule_document_fields($saved); $drop['reviewNotes'] = []; $drop['status'] = 'published';
        schedule_test_problem(fn() => schedule_save_group($db, $admin, $groupId, $drop));
        $drop['reviewConfirmed'] = true;
        $saved = schedule_save_group($db, $admin, $groupId, $drop);
        schedule_test_assert($saved['status'] === 'published', 'Explicit review should permit publication.');
    });
    $canonical = ['schemaVersion' => '1.0', 'groups' => [['groupName' => "$prefix-imported"] + schedule_test_document()]];
    $input = ['document' => $canonical, 'missingGroups' => 'createDrafts', 'replaceExisting' => false];
    integration_schedule('preview is read-only and missing-group policy explicit', function () use ($db, $admin, $input) {
        $before = schedule_test_counts($db);
        $preview = schedule_import_preview($db, $admin, $input);
        schedule_test_assert($preview['canApply'] && $preview['items'][0]['action'] === 'createDraft', 'Creation plan wrong.');
        schedule_test_assert($before === schedule_test_counts($db), 'Preview modified storage.');
        $error = $input; $error['missingGroups'] = 'error';
        schedule_test_assert(!schedule_import_preview($db, $admin, $error)['canApply'], 'Missing groups should block.');
        $skip = $input; $skip['missingGroups'] = 'skip';
        $plan = schedule_import_preview($db, $admin, $skip);
        schedule_test_assert($plan['canApply'] && $plan['summary']['skip'] === 1, 'Skip plan wrong.');
    });
    $createdId = null;
    integration_schedule('apply creates draft group and no external notifications', function () use ($db, $admin, $input, &$createdId) {
        $before = schedule_test_counts($db);
        $preview = schedule_import_preview($db, $admin, $input);
        $result = schedule_import_apply($db, $admin, $input + ['previewToken' => $preview['previewToken']]);
        $createdId = $result['items'][0]['groupId'];
        $created = row($db, 'SELECT status, leader_id FROM study_groups WHERE id = ?', [$createdId]);
        schedule_test_assert($created['status'] === 'draft' && $created['leader_id'] === null, 'Missing group must not become active.');
        schedule_test_assert(schedule_availability($db, $createdId, '2026-12-07T01:00:00Z', '2026-12-07T02:00:00Z')['status'] === 'unknown', 'Draft group became free.');
        $after = schedule_test_counts($db);
        foreach (['notifications', 'email_outbox', 'max_outbox'] as $table) schedule_test_assert($before[$table] === $after[$table], "Import generated $table.");
    });
    integration_schedule('replacement, source mappings and stale preview guarded', function () use ($db, $admin, $createdId, $input) {
        schedule_test_assert(!schedule_import_preview($db, $admin, $input)['canApply'], 'Existing schedule requires explicit replacement.');
        $replace = $input; $replace['replaceExisting'] = true;
        $replace['document']['groups'][0]['groupName'] = 'source-alias';
        $replace['mappings'] = ['source-alias' => $createdId];
        $preview = schedule_import_preview($db, $admin, $replace);
        schedule_test_assert($preview['canApply'] && $preview['items'][0]['groupId'] === $createdId, 'Explicit mapping not applied.');
        $edit = schedule_document_fields(schedule_get($db, $createdId));
        schedule_save_group($db, $admin, $createdId, $edit);
        schedule_test_problem(fn() => schedule_import_apply($db, $admin, $replace + ['previewToken' => $preview['previewToken']]), 409, 'SCHEDULE_IMPORT_CHANGED');
        $preview = schedule_import_preview($db, $admin, $replace);
        $replace['document']['groups'][0]['validTo'] = '2026-12-30';
        schedule_test_problem(fn() => schedule_import_apply($db, $admin, $replace + ['previewToken' => $preview['previewToken']]), 409, 'SCHEDULE_IMPORT_CHANGED');
    });
    integration_schedule('failed batch has no partial writes', function () use ($db, $admin, $prefix) {
        $good = ['groupName' => "$prefix-valid-batch"] + schedule_test_document();
        $bad = ['groupName' => "$prefix-invalid-batch"] + schedule_test_document(); $bad['days'][0]['lessons'][0]['period'] = 20;
        $input = ['document' => ['schemaVersion' => '1.0', 'groups' => [$good, $bad]], 'missingGroups' => 'createDrafts'];
        $before = schedule_test_counts($db);
        $preview = schedule_import_preview($db, $admin, $input);
        schedule_test_assert(!$preview['canApply'] && $preview['summary']['errors'] > 0, 'Invalid batch should block.');
        schedule_test_problem(fn() => schedule_import_apply($db, $admin, $input + ['previewToken' => $preview['previewToken']]));
        schedule_test_assert($before === schedule_test_counts($db), 'Valid first group leaked from failed batch.');
    });
    integration_schedule('raw78 full transaction and review flags', function () use ($db, $admin) {
        $input = ['document' => schedule_test_raw(), 'validFrom' => '2026-12-05', 'validTo' => '2026-12-31', 'missingGroups' => 'createDrafts'];
        $preview = schedule_import_preview($db, $admin, $input);
        schedule_test_assert($preview['canApply'] && $preview['summary']['total'] === 78 && $preview['summary']['reviewRequired'] === 13, 'Raw78 preview mismatch: ' . json_encode($preview['summary']));
        $result = schedule_import_apply($db, $admin, $input + ['previewToken' => $preview['previewToken']]);
        schedule_test_assert(count($result['items']) === 78, 'Incomplete batch.');
        $review = 0;
        foreach ($result['items'] as $item) {
            $doc = schedule_get($db, $item['groupId']);
            if ($doc['status'] === 'draft') $review++;
            schedule_test_assert($doc['validFrom'] === '2026-12-05' && $doc['validTo'] === '2026-12-31', 'Import validity wrong.');
            schedule_test_assert($doc['days'][6] === ['weekday' => 7, 'known' => true, 'dayOff' => ['numerator' => true, 'denominator' => true], 'lessons' => []], 'Imported missing Sunday must be stored as a day off.');
        }
        schedule_test_assert($review === 13, 'Unverified names or incomplete dates were published.');
    });
    integration_schedule('attestation appends without inventing duration', function () use ($db, $admin) {
        $ps = row($db, "SELECT id FROM study_groups WHERE name = 'ПС-31'");
        $before = schedule_get($db, $ps['id']);
        $input = ['document' => schedule_test_attestation(), 'validFrom' => '2026-12-05', 'validTo' => '2026-12-31', 'missingGroups' => 'error', 'replaceExisting' => true];
        $preview = schedule_import_preview($db, $admin, $input);
        schedule_test_assert($preview['canApply'], 'Attestation preview blocked.');
        schedule_import_apply($db, $admin, $input + ['previewToken' => $preview['previewToken']]);
        $after = schedule_get($db, $ps['id']);
        schedule_test_assert($after['days'] === $before['days'] && $after['status'] === 'draft', 'Weekly coverage lost or incomplete exams published.');
        schedule_test_assert(count($after['datedLessons']) === count($before['datedLessons']) + 3, 'Attestation append incomplete.');
        $events = array_slice($after['datedLessons'], -3);
        foreach ($events as $event) schedule_test_assert($event['endTime'] === null, 'Attestation duration guessed.');
    });
    integration_schedule('canonical export reimport and settings opt-in', function () use ($db, $admin, $groupId) {
        $export = schedule_export($db, $admin, $groupId);
        schedule_test_assert($export['schemaVersion'] === '1.0' && count($export['groups']) === 1, 'Export wrong.');
        $input = ['document' => $export, 'missingGroups' => 'error', 'replaceExisting' => true];
        $preview = schedule_import_preview($db, $admin, $input);
        schedule_test_assert($preview['canApply'] && !$preview['summary']['settingsChanged'], 'Settings applied without opt-in.');
        $input['importSettings'] = true;
        $preview = schedule_import_preview($db, $admin, $input);
        schedule_test_assert($preview['canApply'] && $preview['summary']['settingsChanged'], 'Settings opt-in lost.');
        // Even an untouched group is part of a global-calendar preview's revision snapshot.
        $other = row($db, 'SELECT group_id FROM group_schedules WHERE group_id <> ? LIMIT 1', [$groupId]);
        schedule_save_group($db, $admin, $other['group_id'], schedule_document_fields(schedule_get($db, $other['group_id'])));
        schedule_test_problem(fn() => schedule_import_apply($db, $admin, $input + ['previewToken' => $preview['previewToken']]), 409, 'SCHEDULE_IMPORT_CHANGED');
    });
    integration_schedule('group metadata changes preserve calendar', function () use ($db, $groupId, $prefix) {
        $before = schedule_get($db, $groupId);
        execute_sql($db, 'UPDATE study_groups SET name = ? WHERE id = ?', ["$prefix-renamed", $groupId]);
        $after = schedule_get($db, $groupId);
        schedule_test_assert($before['days'] === $after['days'] && $before['revision'] === $after['revision'], 'Group rename deleted or rewrote schedule.');
    });
    echo "Schedule integration tests: $passed passed; all fixtures rolled back.\n";
} finally {
    if ($db->inTransaction()) $db->rollBack();
}
