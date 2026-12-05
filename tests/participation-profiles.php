<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !getenv('POKEMON_CONFIG')) exit(1);
require dirname(__DIR__) . '/app/database.php';
require dirname(__DIR__) . '/app/backend/participation-profiles.php';
$config = app_config();
if (!str_ends_with($config['database']['name'], '_test') || !in_array($config['database']['host'], ['127.0.0.1','localhost','::1'], true)
    || ($config['mail']['enabled'] ?? false) || ($config['max']['enabled'] ?? false)) throw new RuntimeException('Dedicated loopback test database with disabled transports is required.');
$db=database();$checks=0;
function profiles_check(bool $value,string $label):void { global $checks;if(!$value)throw new RuntimeException($label);$checks++; }
function profiles_problem(callable $fn,int $status,string $code='VALIDATION_ERROR'):void {
    try{$fn();}catch(ApiProblem $e){profiles_check($e->status===$status&&$e->errorCode===$code,'Expected bounded safe API error');return;}
    throw new RuntimeException('Expected an API error.');
}
function profiles_request(PDO $db,string $id,string $state):void {
    execute_sql($db,"INSERT INTO requests(id,author_id,title,description,type,location,starts_at,ends_at,audience,participant_limit,lifecycle) VALUES (?,'teacher',?,'Test','event','', '2026-11-01 01:00:00','2026-11-01 02:00:00','selected',10,?)",[$id,$id,$state]);
}
function profiles_invite(PDO $db,string $request,string $user,string $group,string $response):void {
    execute_sql($db,'INSERT INTO invitations(id,request_id,user_id,group_id,response) VALUES (?,?,?,?,?)',[new_id(),$request,$user,$group,$response]);
}
$admin=['id'=>'admin','roles'=>['admin']];$student=['id'=>'student','roles'=>['student']];$teacher=['id'=>'teacher','roles'=>['teacher','curator']];
foreach([$student,$teacher,['id'=>'unknown','roles'=>[]]] as $viewer){
    profiles_problem(fn()=>participation_profiles($db,$viewer,[]),403,'FORBIDDEN');
    profiles_problem(fn()=>participation_student_profile($db,$viewer,'student'),403,'FORBIDDEN');
    profiles_problem(fn()=>participation_group_profile($db,$viewer,'g1'),403,'FORBIDDEN');
}
foreach([['kind'=>'bad'],['kind'=>[]],['search'=>[]],['search'=>"bad\0"],['search'=>str_repeat('x',201)],['page'=>0],['page'=>true],['page'=>1.5],['page'=>'01'],['page'=>'1 OR 1'],['perPage'=>101],['perPage'=>0],['unknown'=>'field']] as $bad)profiles_problem(fn()=>participation_profiles($db,$admin,$bad),422);
profiles_problem(fn()=>participation_student_profile($db,$admin,'student',['kind'=>'groups']),422);
profiles_problem(fn()=>participation_group_profile($db,$admin,'g1',['perPage'=>[]]),422);
profiles_problem(fn()=>participation_student_profile($db,$admin,'missing'),404,'NOT_FOUND');
profiles_problem(fn()=>participation_group_profile($db,$admin,'missing'),404,'NOT_FOUND');
profiles_problem(fn()=>participation_student_profile($db,$admin,'bad/id'),404,'NOT_FOUND');
profiles_problem(fn()=>participation_student_profile($db,$admin,'teacher'),404,'NOT_FOUND');
$empty=participation_student_profile($db,$admin,'student');profiles_check($empty['summary']['total']===0&&$empty['events']===[],'No completed events is a real zero, not an error');
$db->beginTransaction();
try{
    execute_sql($db,"INSERT INTO study_groups(id,name,faculty,status) VALUES ('profiles-g2','Group %_! <x>','Profile test faculty','draft')");
    execute_sql($db,"INSERT INTO study_groups(id,name,faculty,status) VALUES ('profiles-empty','Empty profile group','','draft')");
    execute_sql($db,"INSERT INTO users(id,name,email,password_hash,active) VALUES ('profiles-history','History <script>','profiles-history@example.test','not-usable',0)");
    $states=['accepted','declined','withdrawn','pending','reserved'];
    foreach($states as $index=>$response){$request='profiles-completed-'.$index;profiles_request($db,$request,'completed');execute_sql($db,"INSERT INTO group_approvals(id,request_id,group_id,decision,decided_by,decided_role) VALUES (?,?,'g1','approved','teacher','curator')",[new_id(),$request]);profiles_invite($db,$request,'student','g1',$response);}
    foreach(['rejected','pending'] as $decision){$request='profiles-group-'.$decision;profiles_request($db,$request,'completed');execute_sql($db,'INSERT INTO group_approvals(id,request_id,group_id,decision) VALUES (?,?,?,?)',[new_id(),$request,'g1',$decision]);}
    foreach(['active','cancelled'] as $state){$request='profiles-'.$state;profiles_request($db,$request,$state);execute_sql($db,"INSERT INTO group_approvals(id,request_id,group_id,decision) VALUES (?,?,'g1','approved')",[new_id(),$request]);profiles_invite($db,$request,'student','g1','accepted');}
    profiles_invite($db,'profiles-completed-0','student2','g1','accepted');profiles_invite($db,'profiles-completed-0','profiles-history','g1','accepted');
    profiles_invite($db,'profiles-cancelled','teacher','g1','pending');
    execute_sql($db,"UPDATE group_memberships SET group_id='profiles-g2' WHERE user_id='student'");
    $before=[];foreach(['notifications','email_outbox','max_outbox','requests','invitations'] as $table)$before[$table]=(int)row($db,"SELECT COUNT(*) AS n FROM $table")['n'];
    $profile=participation_student_profile($db,$admin,'student');
    profiles_check($profile['summary']===['total'=>5,'accepted'=>1,'declined'=>2,'declinedOnly'=>1,'withdrawn'=>1,'pending'=>1,'reserved'=>1],'Only completed student responses are counted; reserve is separate');
    profiles_check($profile['student']['currentGroup']['id']==='profiles-g2','Current membership is only reference metadata');
    profiles_check(count($profile['events'])===5,'Student event history excludes active and cancelled');
    foreach($profile['events'] as $event){profiles_check($event['group']['id']==='g1','Historical group does not change with student membership');profiles_check($event['lifecycle']==='completed'&&str_ends_with($event['startsAt'],'Z'),'History has explicit lifecycle and UTC');}
    profiles_check(count(array_unique(array_column($profile['events'],'invitationId')))===5,'Events not multiplied by roles or joins');
    $page=participation_student_profile($db,$admin,'student',['perPage'=>2,'page'=>2]);profiles_check(count($page['events'])===2&&$page['pagination']===['page'=>2,'perPage'=>2,'total'=>5,'pages'=>3],'Student details have stable bounded pagination');
    profiles_check(participation_student_profile($db,$admin,'student',['page'=>100000])['events']===[],'Out-of-range page is empty without changing totals');
    $history=participation_student_profile($db,$admin,'profiles-history');profiles_check($history['student']['active']===false&&$history['summary']['accepted']===1,'Historical student remains inspectable when inactive and without current role');
    $former=participation_student_profile($db,$admin,'teacher');profiles_check($former['summary']['total']===0,'Historically invited non-student remains in directory without counting cancelled events');
    $group=participation_group_profile($db,$admin,'g1');
    profiles_check($group['summary']['decisions']===['total'=>7,'approved'=>5,'rejected'=>1,'pending'=>1],'Group decisions are counted independently without invitation join multiplication');
    profiles_check($group['summary']['students']===['total'=>7,'accepted'=>3,'declined'=>2,'declinedOnly'=>1,'withdrawn'=>1,'pending'=>1,'reserved'=>1],'Group counts retain responses of moved and inactive former members');
    profiles_check(count($group['events'])===7&&$group['pagination']['total']===7,'Group history includes rejected or unanswered approvals without invitations');
    $first=next($group['events']);profiles_check($first['lifecycle']==='completed','Completed-only group history');
    $e=participation_group_profile($db,$admin,'g1',['perPage'=>2,'page'=>2]);profiles_check(count($e['events'])===2&&$e['pagination']['pages']===4,'Group detail pagination is bounded');
    $empty=participation_group_profile($db,$admin,'profiles-empty');profiles_check($empty['summary']['students']['total']===0&&$empty['summary']['decisions']['total']===0&&$empty['events']===[],'Empty groups have zero history');
    $groups=participation_profiles($db,$admin,['kind'=>'groups','search'=>'%_!']);profiles_check($groups['pagination']['total']===1&&$groups['items'][0]['id']==='profiles-g2','LIKE wildcards are literal user text');
    profiles_check(participation_profiles($db,$admin,['kind'=>'groups','search'=>"' OR 1=1 --"])['pagination']['total']===0,'Search text remains a bound parameter');
    $students=participation_profiles($db,$admin,['kind'=>'students','search'=>'student','perPage'=>1]);profiles_check(count($students['items'])===1&&$students['pagination']['total']===2,'Student list pagination and name search');
    $students=participation_profiles($db,$admin,['kind'=>'students','search'=>'History']);profiles_check(count($students['items'])===1&&$students['items'][0]['id']==='profiles-history','Historical profiles are listed');
    $students=participation_profiles($db,$admin,['kind'=>'students','search'=>'%_!']);profiles_check(count($students['items'])===1&&$students['items'][0]['id']==='student','Current group search uses literal matching');
    foreach(participation_profiles($db,$admin,[])['items'] as $item){profiles_check(!array_key_exists('email',$item)&&!array_key_exists('password_hash',$item),'Directory exposes no credentials or unnecessary emails');}
    profiles_check($profile['scope']['attendanceConfirmed']===false&&$group['scope']['historicalGroupSource']==='invitations.group_id','Scope does not claim attendance evidence');
    foreach($before as $table=>$count)profiles_check((int)row($db,"SELECT COUNT(*) AS n FROM $table")['n']===$count,'Read-only profiles have no database side effects');
    $orphan='profiles-orphan';profiles_request($db,$orphan,'completed');profiles_invite($db,$orphan,'outsider','profiles-g2','pending');
    $g2=participation_group_profile($db,$admin,'profiles-g2');profiles_check($g2['summary']['students']['pending']===1&&count($g2['events'])===1&&$g2['events'][0]['decision']===null,'Legacy invitation history is preserved without inventing an approval decision');
}finally{if($db->inTransaction())$db->rollBack();}
echo "PASS: $checks participation profile checks (isolated DB, no delivery)\n";
