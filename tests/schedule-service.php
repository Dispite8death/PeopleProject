<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/database.php';
require dirname(__DIR__) . '/app/backend/service.php';
if (PHP_SAPI !== 'cli' || !str_ends_with(app_config()['database']['name'], '_test')) exit(1);
$db = database();
$checks = 0;
function check(bool $value, string $message): void { global $checks; if (!$value) throw new RuntimeException($message); $checks++; }
function as_user(string $id): WorkspaceService {
    global $db;
    $u = row($db, 'SELECT * FROM users WHERE id = ?', [$id]);
    $_SESSION = ['user_id' => $id, 'session_version' => $u['session_version']];
    return new WorkspaceService($db, user_view($db, $u));
}
function command(string $actor, callable $fn): mixed {
    $s = as_user($actor);
    return $s->command('schedule-' . new_id(), hash('sha256', new_id()), 200, fn() => $fn($s))['data'];
}
function fails(string $code, callable $fn): void {
    try { $fn(); } catch (ApiProblem $e) { check($e->errorCode === $code, "Expected $code, got {$e->errorCode}"); return; }
    throw new RuntimeException("Expected $code");
}
$settings = ['revision' => 0, 'timezone' => 'Asia/Magadan', 'weekMode' => 'alternating', 'anchorDate' => '2026-08-31', 'anchorType' => 'numerator', 'bells' => [
    ['period'=>1,'start'=>'08:30','end'=>'10:00'], ['period'=>2,'start'=>'10:10','end'=>'11:40'], ['period'=>4,'start'=>'13:50','end'=>'15:20']]];
command('admin', fn($s) => schedule_save_settings($db, $s->viewer, $settings));
$days = [];
for ($n=1; $n<=7; $n++) $days[] = ['weekday'=>$n,'known'=>true,'dayOff'=>['numerator'=>false,'denominator'=>false],'lessons'=>[]];
$days[0]['lessons'] = [['period'=>1,'split'=>false,'subject'=>'Математика']];
$doc = ['revision'=>0,'status'=>'published','validFrom'=>'2026-12-05','validTo'=>'2026-12-31','days'=>$days,'datedLessons'=>[],'reviewNotes'=>[],'reviewConfirmed'=>false];
$saved = command('admin', fn($s) => schedule_save_group($db,$s->viewer,'g1',$doc));
function update_doc(array $doc): array {
    global $db;
    $input = schedule_document_fields($doc);
    return command('admin', fn($s) => schedule_save_group($db,$s->viewer,'g1',$input));
}
$teacher = as_user('teacher');
$busy = $teacher->availability(['startsAt'=>'2026-12-07T09:59:00+11:00','endsAt'=>'2026-12-07T10:10:00+11:00']);
check($busy['eligibleGroupIds'] === [] && $busy['groups'][0]['status'] === 'busy', 'Class overlap excludes group');
$free = $teacher->availability(['startsAt'=>'2026-12-07T10:00:00+11:00','endsAt'=>'2026-12-07T10:10:00+11:00']);
check($free['eligibleGroupIds'] === ['g1'] && $free['groups'][0]['availableStudents'] === 2,'End boundary is free');
fails('FORBIDDEN', fn() => as_user('student')->availability(['startsAt'=>'2026-12-07T10:00:00+11:00','endsAt'=>'2026-12-07T10:10:00+11:00']));
fails('NO_FREE_GROUPS', fn() => command('teacher', fn($s) => $s->create(['title'=>'Busy','description'=>'Test','location'=>'','type'=>'event','audience'=>'free','groupIds'=>['g1'],'startsAt'=>'2026-12-07T09:00:00+11:00','endsAt'=>'2026-12-07T09:30:00+11:00','limit'=>1])));
$input = ['title'=>'Schedule test','description'=>'Test','location'=>'','type'=>'event','audience'=>'free','groupIds'=>['forged'],'startsAt'=>'2026-12-07T10:00:00+11:00','endsAt'=>'2026-12-07T11:40:00+11:00','limit'=>1];
$r = command('teacher', fn($s) => $s->create($input));
check($r['groupIds'] === ['g1'], 'Client cannot forge free-selection group IDs');
$a = row($db,'SELECT id FROM group_approvals WHERE request_id = ?',[$r['id']])['id'];
command('teacher',fn($s) => $s->decide($a,['decision'=>'approved']));
$inv = row($db,'SELECT id FROM invitations WHERE request_id = ? AND user_id = ?',[$r['id'],'student'])['id'];
$saved['days'][0]['lessons'][] = ['period'=>2,'split'=>false,'subject'=>'Физика'];
$saved = update_doc($saved);
fails('SCHEDULE_CONFLICT',fn() => command('student',fn($s) => $s->respond($inv,['action'=>'accept'])));
$view=as_user('student')->invitationView(row($db,'SELECT * FROM invitations WHERE id = ?',[$inv]));
check(!in_array('accept',$view['allowedActions'],true) && in_array('decline',$view['allowedActions'],true),'Conflict hides acceptance but allows decline');
command('student',fn($s) => $s->respond($inv,['action'=>'decline']));
$input['startsAt']='2026-12-07T13:50:00+11:00'; $input['endsAt']='2026-12-07T15:20:00+11:00';
$r=command('teacher',fn($s) => $s->create($input));
$a=row($db,'SELECT id FROM group_approvals WHERE request_id = ?',[$r['id']])['id'];
command('teacher',fn($s) => $s->decide($a,['decision'=>'approved']));
$i1=row($db,'SELECT id FROM invitations WHERE request_id = ? AND user_id = ?',[$r['id'],'student'])['id'];
$i2=row($db,'SELECT id FROM invitations WHERE request_id = ? AND user_id = ?',[$r['id'],'student2'])['id'];
command('student',fn($s)=>$s->respond($i1,['action'=>'accept']));
command('student2',fn($s)=>$s->respond($i2,['action'=>'reserve']));
$saved['days'][0]['lessons'][]=['period'=>4,'split'=>false,'subject'=>'Вновь добавленная пара']; $saved=update_doc($saved);
command('student',fn($s)=>$s->respond($i1,['action'=>'withdraw']));
check(row($db,'SELECT response FROM invitations WHERE id = ?',[$i2])['response']==='reserved','Changed calendar prevents promotion without erasing reserve');
array_pop($saved['days'][0]['lessons']); $saved=update_doc($saved);
command('teacher',function($s) use($r) { $s->refreshScheduleReservations('g1'); return []; });
check(row($db,'SELECT response FROM invitations WHERE id = ?',[$i2])['response']==='accepted','Reserve promotes after eligibility returns');
$input['audience']='selected';$input['groupIds']=['g1'];$input['startsAt']='2026-12-07T09:00:00+11:00';$input['endsAt']='2026-12-07T09:30:00+11:00';
$r=command('teacher',fn($s)=>$s->create($input)); check($r['audience']==='selected','Manual selection remains available');
$outside=as_user('teacher')->availability(['startsAt'=>'2027-01-01T10:00:00+11:00','endsAt'=>'2027-01-01T11:00:00+11:00']);
check(!$outside['hasKnownSchedule'] && $outside['eligibleGroupIds']===[],'Expired coverage is unknown');
echo "Schedule service: $checks checks passed\n";
