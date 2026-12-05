<?php
declare(strict_types=1);
// No real MailTransport/MaxApiClient is instantiated. Integration also requires
// explicit fake settings and an independently reset *_test database.
if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/backend/service.php';
require_once dirname(__DIR__) . '/app/backend/email-delivery.php';
require_once dirname(__DIR__) . '/app/backend/email-admin.php';
require_once dirname(__DIR__) . '/app/backend/max-actions.php';
require_once dirname(__DIR__) . '/app/backend/max-delivery.php';
require_once dirname(__DIR__) . '/API/V1/student-tasks.php';
$checks = 0;
function policy_check(bool $value, string $label): void {
    global $checks;
    if (!$value) throw new RuntimeException($label);
    $checks++;
}
function policy_event(string $type, string $request = 'policy-request', string $user = 'student'): string {
    return match ($type) {
        'approval' => "approval:$request:g1", 'invitation' => "invitation:$request:$user",
        'full' => "full:$request", 'cancel' => "lifecycle:$request:cancel", 'complete' => "lifecycle:$request:complete",
        'reservation' => 'reservation:policy-invitation', 'promoted' => 'reservation-promoted:policy-invitation',
        'unavailable' => 'reservation-unavailable:policy-invitation',
        default => "$type:$request:change",
    };
}
policy_check(function_exists('notification_external_policy'), 'Central pure notification policy is available');
foreach (['email', 'max'] as $channel) {
    foreach (['decision', 'response', 'schedule-response', 'updated', 'plans-updated', 'cancel', 'complete', 'reservation'] as $type) {
        policy_check(!notification_external_policy($channel, policy_event($type, 'policy-request', 'author'), 'policy-request', 'author', 'author'), "$channel author is not notified of $type");
    }
    policy_check(notification_external_policy($channel, policy_event('full'), 'policy-request', 'author', 'author'), "$channel full notifies author");
    policy_check(!notification_external_policy($channel, policy_event('full'), 'policy-request', 'student', 'author'), "$channel full does not broadcast to students");
    policy_check(notification_external_policy($channel, policy_event('invitation', 'policy-request', 'author'), 'policy-request', 'author', 'author'), "$channel author who is invited retains student invitation semantics");
    policy_check(notification_external_policy($channel, policy_event('approval', 'policy-request', 'author'), 'policy-request', 'author', 'author', true), "$channel author who is responsible retains approval semantics");
    foreach (['response', 'decision', 'schedule-response', 'updated', 'reservation'] as $type) {
        policy_check(!notification_external_policy($channel, policy_event($type), 'policy-request', 'student', 'author'), "$channel student does not receive $type");
    }
    foreach (['invitation', 'plans-updated', 'cancel'] as $type) {
        policy_check(notification_external_policy($channel, policy_event($type), 'policy-request', 'student', 'author'), "$channel student may receive $type");
    }
}
foreach (['promoted', 'unavailable'] as $type) {
    foreach (['email','max'] as $channel) policy_check(notification_external_policy($channel, policy_event($type), 'policy-request', 'student', 'author'), "$channel retains system-driven $type");
}
policy_check(!notification_external_policy('email', policy_event('complete'), 'policy-request', 'student', 'author'), 'Email excludes ordinary student completion');
policy_check(notification_external_policy('max', policy_event('complete'), 'policy-request', 'student', 'author'), 'MAX retains participant completion');
foreach (['email','max'] as $channel) policy_check(notification_external_policy($channel,policy_event('complete'),'policy-request','representative','author',true), "$channel retains responsible completion");
policy_check(!notification_external_policy('none', policy_event('invitation'), 'policy-request', 'student', 'author'), 'Disabled channel never creates external delivery');
if (($argv[1] ?? '') === '--pure') {
    echo "PASS: $checks pure notification policy checks (no database or network)\n";
    exit;
}
$config = app_config();
if (!getenv('POKEMON_CONFIG') || !str_ends_with($config['database']['name'], '_test')
    || ($config['mail']['username'] ?? '') !== 'fake-mail-user-never-send'
    || ($config['max']['botToken'] ?? '') !== 'fake-test-token-never-send') throw new RuntimeException('Dedicated *_test DB and explicitly fake settings required.');
$db = database();
final class PolicyMailTransport implements MailTransport {
    public array $calls = [];
    public function send(array $message): void {
        if (!str_ends_with($message['toEmail'], '@example.test')) throw new RuntimeException('Non-test email recipient');
        $this->calls[] = $message;
    }
}
final class PolicyMaxTransport implements MaxTransport {
    public array $calls = [];
    public function request(string $method, string $path, array $query = [], ?array $body = null, int $timeout = 40): array {
        $this->calls[] = compact('method', 'path', 'query', 'body');
        return $path === '/messages' ? ['message' => ['body' => ['mid' => 'policy-fake-' . count($this->calls)]]] : ['success' => true];
    }
}
function policy_actor(PDO $db, string $userId): WorkspaceService {
    $record = row($db, 'SELECT * FROM users WHERE id = ?', [$userId]);
    $_SESSION = ['user_id' => $userId, 'session_version' => (int)$record['session_version']];
    return new WorkspaceService($db, user_view($db, $record));
}
function policy_command(PDO $db, string $actor, callable $operation): mixed {
    $service = policy_actor($db, $actor);
    $key = 'policy_' . new_id();
    return $service->command($key, hash('sha256', $key), 200, fn() => $operation($service))['data'];
}
function policy_channel(PDO $db, string $userId, string $channel): void {
    $max = ['admin' => '887001', 'teacher' => '887002', 'student' => '887003', 'student2' => '887004', 'outsider' => '887005'][$userId];
    execute_sql($db, 'INSERT INTO max_links (user_id,max_user_id,enabled) VALUES (?,?,1) ON DUPLICATE KEY UPDATE max_user_id=VALUES(max_user_id),enabled=1', [$userId,$max]);
    max_atomic($db, fn() => notification_set_channel($db, $userId, $channel));
}
function policy_request(PDO $db, string $id, string $author = 'admin'): void {
    static $offset=0;
    $start=(new DateTimeImmutable('2033-01-03 01:00:00',new DateTimeZone('UTC')))->modify('+'.($offset++).' days');
    execute_sql($db, 'INSERT INTO requests (id,author_id,title,description,type,location,starts_at,ends_at,audience,participant_limit) VALUES (?,?,?,?,?,?,?,?,?,?)', [$id,$author,'Policy test','No network involved','help','Library',$start->format('Y-m-d H:i:s'),$start->modify('+1 hour')->format('Y-m-d H:i:s'),'selected',1]);
    execute_sql($db, "INSERT INTO group_approvals (id,request_id,group_id,decision,decided_by) VALUES (?,?,?,'approved','teacher')", ['approval-'.$id,$id,'g1']);
    foreach (['student','student2'] as $user) execute_sql($db, 'INSERT INTO invitations (id,request_id,user_id,group_id) VALUES (?,?,?,?)', ['i-'.$id.'-'.$user,$id,$user,'g1']);
}
function policy_clean_queues(PDO $db): void {
    execute_sql($db, 'DELETE FROM email_outbox'); execute_sql($db, 'DELETE FROM max_outbox');
    execute_sql($db, 'DELETE FROM email_quota_usage'); execute_sql($db, 'DELETE FROM email_quota_accounts');
}
function policy_queued(PDO $db, string $channel, string $notificationId): bool {
    $table = $channel === 'email' ? 'email_outbox' : 'max_outbox';
    return row($db, "SELECT id FROM $table WHERE notification_id = ?", [$notificationId]) !== null;
}
function policy_emit(PDO $db, string $request, string $recipient, string $type): string {
    $event = policy_event($type,$request,$recipient);
    $context = $type === 'invitation' ? ['kind'=>'invitation','id'=>'i-'.$request.'-'.$recipient] : null;
    max_atomic($db, fn() => notify_user($db,$recipient,$request,'Policy '.$type,'Test only',$event,$context));
    $notice = row($db,'SELECT id FROM notifications WHERE user_id = ? AND event_key = ?',[$recipient,$event]);
    policy_check($notice !== null, "Internal history persists: $type");
    return $notice['id'];
}
policy_request($db, 'policy-request');
// No row in notification_preferences still follows the default email channel.
foreach (['email','max'] as $channel) {
    policy_clean_queues($db);
    $matrixRequest='matrix-'.$channel; policy_request($db,$matrixRequest);
    execute_sql($db,"UPDATE invitations SET response='accepted' WHERE request_id=? AND user_id='student2'",[$matrixRequest]);
    foreach (['admin','teacher','student','student2'] as $user) policy_channel($db,$user,$channel);
    foreach (['decision','response','schedule-response','updated','plans-updated','complete'] as $type) {
        $notice = policy_emit($db,$matrixRequest,'admin',$type);
        policy_check(!policy_queued($db,$channel,$notice), "$channel author $type creates no delivery");
    }
    $full = policy_emit($db,$matrixRequest,'admin','full');
    policy_check(policy_queued($db,$channel,$full), "$channel author full creates delivery");
    foreach (['student','student2'] as $user) {
        foreach (['full','updated','reservation'] as $type) {
            $notice = policy_emit($db,$matrixRequest,$user,$type);
            policy_check(!policy_queued($db,$channel,$notice), "$channel student $type creates no delivery");
        }
    }
    // Use fresh events per channel because notify_user deliberately never replays history.
    $request = 'policy-'.$channel;
    policy_request($db,$request);
    $notice=policy_emit($db,$request,'student','invitation');
    policy_check(policy_queued($db,$channel,$notice), "$channel invitation queues normally");
    foreach (['pending','accepted','reserved'] as $response) {
        execute_sql($db,'UPDATE invitations SET response = ? WHERE request_id = ? AND user_id = ?',[$response,$request,'student']);
        foreach (['plans-updated','cancel'] as $type) {
            policy_check(notification_external_allowed($db,'student',$request,policy_event($type,$request,'student'),$channel), "$channel $response student receives $type");
        }
    }
    foreach (['declined','withdrawn'] as $response) {
        execute_sql($db,'UPDATE invitations SET response = ? WHERE request_id = ? AND user_id = ?',[$response,$request,'student']);
        foreach (['invitation','full','plans-updated','cancel','complete','promoted'] as $type) {
            policy_check(!notification_external_allowed($db,'student',$request,policy_event($type,$request,'student'),$channel), "$channel $response student never receives $type");
        }
    }
    execute_sql($db,"UPDATE invitations SET response = 'pending' WHERE request_id = ? AND user_id = ?",[$request,'student']);
    policy_check(!notification_external_allowed($db,'student',$request,policy_event('complete',$request,'student'),$channel), "$channel pending student does not receive completion");
    foreach (['accepted','reserved'] as $response) {
        execute_sql($db,'UPDATE invitations SET response = ? WHERE request_id = ? AND user_id = ?',[$response,$request,'student']);
        policy_check(notification_external_allowed($db,'student',$request,policy_event('complete',$request,'student'),$channel) === ($channel==='max'), "$channel $response completion respects channel policy");
    }
}
// Semantic role overlap: membership does not remove the author's invitation; an
// author who is also a group representative retains the separate approval duty.
execute_sql($db,"INSERT INTO user_roles (user_id,role) VALUES ('admin','student')");
execute_sql($db,"INSERT INTO group_memberships (user_id,group_id) VALUES ('admin','g1')");
execute_sql($db,"INSERT INTO invitations (id,request_id,user_id,group_id) VALUES ('policy-author-invitation','policy-request','admin','g1')");
foreach (['email','max'] as $channel) policy_check(notification_external_allowed($db,'admin','policy-request','invitation:policy-request:admin',$channel), "$channel author-student invitation remains permitted");
policy_request($db,'policy-own-group','teacher');
execute_sql($db,"UPDATE group_approvals SET decision='pending',decided_by=NULL WHERE request_id='policy-own-group'");
foreach (['email','max'] as $channel) policy_check(notification_external_allowed($db,'teacher','policy-own-group','approval:policy-own-group:g1',$channel), "$channel author-curator approval remains permitted");

// A declined/withdrawn participant is excluded even when the same account is
// the current curator. The organizer's full notice is a separate semantic duty.
execute_sql($db,"INSERT INTO invitations (id,request_id,user_id,group_id) VALUES ('policy-curator-invitation','policy-request','teacher','g1')");
foreach (['declined','withdrawn'] as $response) {
    execute_sql($db,'UPDATE invitations SET response=? WHERE id=?',[$response,'policy-curator-invitation']);
    foreach (['email','max'] as $channel) foreach (['plans-updated','cancel','complete'] as $type) {
        policy_check(!notification_external_allowed($db,'teacher','policy-request',policy_event($type),$channel),"$channel opted-out curator is excluded from $type");
    }
}
execute_sql($db,"UPDATE invitations SET response='pending' WHERE id='policy-curator-invitation'");
foreach (['email','max'] as $channel) policy_check(notification_external_allowed($db,'teacher','policy-request',policy_event('complete'),$channel),"$channel responsible still receives closing in their group duty");
// Automatic invalidation has its own event key and is a deliberate one-time
// exception after the system changed reserved -> declined.
execute_sql($db,"UPDATE invitations SET response='declined' WHERE id='i-policy-request-student'");
foreach (['email','max'] as $channel) {
    policy_check(notification_external_allowed($db,'student','policy-request','reservation-unavailable:i-policy-request-student',$channel),"$channel automatic invalidation can explain its system removal");
    policy_check(!notification_external_allowed($db,'student','policy-request','reservation-unavailable:someone-elses-invitation',$channel),"$channel invalidation must match the recipient's exact invitation");
}
execute_sql($db,"UPDATE invitations SET response='pending' WHERE id='i-policy-request-student'");

// Legacy pending jobs must be rejected on delivery, not merely hidden on create.
function policy_legacy(PDO $db, string $channel, string $request, string $recipient, string $event, string $state='pending'): array {
    $nid=new_id(); $oid=new_id();
    execute_sql($db,'INSERT INTO notifications (id,user_id,request_id,event_key,title,text) VALUES (?,?,?,?,?,?)',[$nid,$recipient,$request,$event,'Old notification','Test only']);
    if($channel==='email') execute_sql($db,'INSERT INTO email_outbox (id,event_key,user_id,notification_id,recipient_email,state,last_error) VALUES (?,?,?,?,?,?,?)',[$oid,'policy-legacy-'.$oid,$recipient,$nid,$recipient.'@example.test',$state,$state==='failed'?'SMTP_RECIPIENT_REJECTED':null]);
    else execute_sql($db,'INSERT INTO max_outbox (id,event_key,user_id,notification_id,max_user_id,text,attachments_json,state) VALUES (?,?,?,?,?,?,?,?)',[$oid,'policy-legacy-'.$oid,$recipient,$nid,['admin'=>'887001','student'=>'887003'][$recipient],'Old message','[]',$state]);
    return ['id'=>$oid,'notificationId'=>$nid];
}
policy_clean_queues($db);
foreach (['admin','student'] as $user) policy_channel($db,$user,'email');
$legacy=[];
foreach ([['admin','response:legacy'],['admin','decision:legacy'],['student','full:policy-request:legacy'],['student','reservation:legacy'],['student','updated:policy-request:legacy'],['student','lifecycle:policy-request:complete']] as [$user,$event]) $legacy[]=policy_legacy($db,'email','policy-request',$user,$event);
$fakeMail=new PolicyMailTransport();$sent=email_deliver($db,$fakeMail,100);
policy_check($fakeMail->calls===[] && $sent['sent']===0,'Suppressed old email jobs never call SMTP');
foreach($legacy as $item){$stored=row($db,'SELECT state,attempts FROM email_outbox WHERE id = ?',[$item['id']]);policy_check($stored['state']==='cancelled' && (int)$stored['attempts']===0,'Suppressed old email is cancelled without an attempt');}
policy_check(email_quota_status($db)['used']===0,'Policy cancellations do not reserve or consume mail quota');
$failed=policy_legacy($db,'email','policy-request','admin','response:failed-legacy','failed');
$view=email_admin_item($db,policy_actor($db,'admin')->viewer,$failed['id']);
policy_check(!in_array('retry',$view['allowedActions'],true),'Queue editor cannot resend a forbidden old event');
policy_clean_queues($db);
foreach (['admin','student'] as $user) policy_channel($db,$user,'max');
foreach ([['admin','response:legacy-max'],['admin','decision:legacy-max'],['student','full:policy-request:legacy-max'],['student','reservation:legacy-max']] as [$user,$event]) policy_legacy($db,'max','policy-request',$user,$event);
$fakeMax=new PolicyMaxTransport();$stats=max_deliver($db,$fakeMax,100);
policy_check($fakeMax->calls===[] && $stats['sent']===0 && $stats['cancelled']===4,'Old forbidden MAX notifications are cancelled before API');
// Bot command/menu replies have no notification_id and are outside the event budget policy.
max_atomic($db,fn()=>max_queue_reply($db,'887003','Состояние привязки','policy-menu-reply'));
$fakeMax=new PolicyMaxTransport();max_deliver($db,$fakeMax,100);
policy_check(count($fakeMax->calls)===1 && $fakeMax->calls[0]['path']==='/messages','Bot replies are not suppressed with unsolicited notifications');

// Responses made on the site do not create personal external acknowledgements.
foreach (['email','max'] as $channel) {
    policy_clean_queues($db); policy_channel($db,'student',$channel); policy_channel($db,'student2',$channel);
    $request='site-accept-'.$channel; policy_request($db,$request);
    execute_sql($db,'UPDATE requests SET participant_limit=2 WHERE id=?',[$request]);
    policy_command($db,'student',fn($s)=>$s->respond('i-'.$request.'-student',['action'=>'accept']));
    foreach (['email_outbox','max_outbox'] as $table) policy_check(row($db,"SELECT id FROM $table WHERE user_id='student'")===null,"$channel website acceptance has no personal external receipt");
    $request='site-reserve-'.$channel; policy_request($db,$request);
    execute_sql($db,"UPDATE invitations SET response='accepted' WHERE request_id=? AND user_id='student2'",[$request]);
    policy_command($db,'student',fn($s)=>$s->respond('i-'.$request.'-student',['action'=>'reserve']));
    foreach (['email_outbox','max_outbox'] as $table) policy_check(row($db,"SELECT id FROM $table WHERE user_id='student'")===null,"$channel website reserve has no personal external receipt");
    $request='immediate-'.$channel; policy_request($db,$request);
    policy_command($db,'student',fn($s)=>$s->respond('i-'.$request.'-student',['action'=>'reserve']));
    policy_check(row($db,'SELECT response FROM invitations WHERE request_id=? AND user_id=?',[$request,'student'])['response']==='accepted','An empty main place can immediately accept a reserve action');
    foreach (['email_outbox','max_outbox'] as $table) policy_check(row($db,"SELECT id FROM $table WHERE user_id='student'")===null,"$channel same-user immediate promotion has no duplicate external receipt");
    // Later automatic promotion is a system change, not an acknowledgement of
    // the promoted student's own current click, and must notify in either channel.
    $request='automatic-'.$channel; policy_request($db,$request);
    policy_command($db,'student2',fn($s)=>$s->respond('i-'.$request.'-student2',['action'=>'accept']));
    policy_command($db,'student',fn($s)=>$s->respond('i-'.$request.'-student',['action'=>'reserve']));
    policy_clean_queues($db);
    policy_command($db,'student2',fn($s)=>$s->respond('i-'.$request.'-student2',['action'=>'withdraw']));
    $notice=row($db,'SELECT id FROM notifications WHERE event_key=? AND user_id=?',['reservation-promoted:i-'.$request.'-student','student']);
    policy_check($notice!==null && policy_queued($db,$channel,$notice['id']),"$channel later automatic promotion notifies the student");
}

// The interaction path must still acknowledge a button in MAX, while no extra
// personal confirmation is mailed or enqueued from the site's/domain response.
policy_clean_queues($db);policy_channel($db,'student','max');policy_channel($db,'admin','max');
policy_request($db,'policy-callback');
execute_sql($db,'UPDATE requests SET participant_limit = NULL WHERE id = ?', ['policy-callback']);
$nid=policy_emit($db,'policy-callback','student','invitation');
execute_sql($db,"UPDATE max_outbox SET state='sent',sent_at=UTC_TIMESTAMP() WHERE notification_id=?",[$nid]);
$inv='i-policy-callback-student';
$update=['update_type'=>'message_callback','callback'=>['callback_id'=>'policy-callback-1','timestamp'=>1900000000000,'payload'=>'pp1:invitation:'.$inv.':'.$nid.':accept','user'=>['user_id'=>887003,'is_bot'=>false]],'message'=>['sender'=>['user_id'=>777777,'is_bot'=>true],'recipient'=>['chat_type'=>'dialog','user_id'=>887003],'body'=>['mid'=>'policy-fake-source','text'=>'Test invitation']]];
$fakeMax=new PolicyMaxTransport();
policy_check(max_process_callback($db,$update,$fakeMax),'MAX callback is processed');
policy_check(row($db,'SELECT response FROM invitations WHERE id=?',[$inv])['response']==='accepted','MAX acceptance still changes the domain state');
$answers=array_values(array_filter($fakeMax->calls,fn($call)=>$call['path']==='/answers'));
policy_check(count($answers)===1 && str_contains(json_encode($answers[0]['body'],JSON_UNESCAPED_UNICODE),'участие подтверждено'),'MAX button receives immediate confirmation');
policy_check((int)row($db,"SELECT COUNT(*) AS n FROM max_outbox WHERE notification_id IS NOT NULL AND state='pending'")['n']===0,'Callback does not create an unsolicited self-confirmation or author response');
$before=(int)row($db,'SELECT COUNT(*) AS n FROM max_outbox')['n'];max_process_callback($db,$update,new PolicyMaxTransport());
policy_check((int)row($db,'SELECT COUNT(*) AS n FROM max_outbox')['n']===$before,'Duplicate callback does not duplicate notification jobs');
// Deployment cleanup cancels only disallowed pending domain messages. It may
// not rewrite delivered/uncertain history, touch bot replies, or release quota.
policy_clean_queues($db);
$rows=[];
foreach (['email','max'] as $channel) {
    foreach ([['admin','response:batch-'.$channel],['student','full:policy-request:batch-'.$channel]] as [$user,$event]) $rows[]=[$channel,policy_legacy($db,$channel,'policy-request',$user,$event)];
}
$sent=policy_legacy($db,'email','policy-request','admin','response:already-sent','sent');
$uncertain=policy_legacy($db,'email','policy-request','admin','response:already-unknown','uncertain');
$allowed=policy_legacy($db,'email','policy-request','admin','invitation:policy-request:admin');
max_atomic($db,fn()=>max_queue_reply($db,'887003','Меню','policy-prune-menu'));
email_quota_record_external($db,mail_settings(),'accepted-before-policy-cleanup','now');
$pruned=notification_cancel_disallowed_pending($db);
policy_check($pruned===['email'=>2,'max'=>2],'Batch cleanup counts both disallowed pending channels');
foreach($rows as [$channel,$item]){$table=$channel==='email'?'email_outbox':'max_outbox';policy_check(row($db,"SELECT state FROM $table WHERE id=?",[$item['id']])['state']==='cancelled','Batch cleanup cancelled an obsolete domain job');}
foreach([[$sent,'sent'],[$uncertain,'uncertain'],[$allowed,'pending']] as [$item,$state]) policy_check(row($db,'SELECT state FROM email_outbox WHERE id=?',[$item['id']])['state']===$state,'Batch cleanup preserves delivered/uncertain/allowed history');
policy_check(row($db,"SELECT state FROM max_outbox WHERE event_key='reply:policy-prune-menu'")['state']==='pending','Batch cleanup preserves bot/menu replies');
policy_check(email_quota_status($db)['used']===1,'Batch cleanup does not reset previously consumed quota');
policy_check(notification_cancel_disallowed_pending($db)===['email'=>0,'max'=>0],'Repeated batch cleanup is idempotent');

// A full notice cancelled by a transient vacancy may be resumed only before
// delivery. The same notification and outbox identity survive the oscillation.
function policy_full_row(PDO $db, string $request, string $channel): array {
    $table=$channel==='email'?'email_outbox':'max_outbox';
    $item=row($db,"SELECT o.*,n.id AS notice_id FROM $table o JOIN notifications n ON n.id=o.notification_id WHERE n.user_id='admin' AND n.event_key=?",['full:'.$request]);
    if(!$item)throw new RuntimeException('Full notice missing for '.$channel);
    return $item;
}
function policy_full_count(PDO $db, string $request, string $channel): array {
    $table=$channel==='email'?'email_outbox':'max_outbox';
    return [(int)row($db,"SELECT COUNT(*) AS n FROM notifications WHERE user_id='admin' AND event_key=?",['full:'.$request])['n'],
        (int)row($db,"SELECT COUNT(*) AS n FROM $table o JOIN notifications n ON n.id=o.notification_id WHERE n.user_id='admin' AND n.event_key=?",['full:'.$request])['n']];
}
function policy_send_channel(PDO $db, string $channel, PolicyMailTransport|PolicyMaxTransport $fake): void {
    if($channel==='email')email_deliver($db,$fake,100);else max_deliver($db,$fake,100);
}
execute_sql($db,"INSERT IGNORE INTO group_memberships (user_id,group_id) VALUES ('outsider','g1')");
foreach(['email','max'] as $channel){
    policy_clean_queues($db);policy_channel($db,'admin',$channel);
    $request='full-oscillate-'.$channel;policy_request($db,$request);
    execute_sql($db,'INSERT INTO invitations (id,request_id,user_id,group_id) VALUES (?,?,?,?)',['i-'.$request.'-outsider',$request,'outsider','g1']);
    policy_command($db,'student2',fn($s)=>$s->respond('i-'.$request.'-student2',['action'=>'accept']));
    $original=policy_full_row($db,$request,$channel);
    policy_check($original['state']==='pending',"$channel first full notice waits for delivery");
    policy_command($db,'student2',fn($s)=>$s->respond('i-'.$request.'-student2',['action'=>'withdraw']));
    $cancelled=policy_full_row($db,$request,$channel);
    policy_check($cancelled['state']==='cancelled' && $cancelled['last_error']==='CAPACITY_REOPENED',"$channel vacancy marks the unsent full notice as transiently cancelled");
    policy_command($db,'student',fn($s)=>$s->respond('i-'.$request.'-student',['action'=>'accept']));
    $resumed=policy_full_row($db,$request,$channel);
    policy_check($resumed['state']==='pending' && $resumed['id']===$original['id'] && $resumed['notice_id']===$original['notice_id'],"$channel refill resumes the identical unsent delivery and history");
    policy_check((int)$resumed['attempts']===0 && $resumed['last_error']===null && email_quota_status($db)['used']===0,"$channel resume does not spend an SMTP attempt or quota");
    policy_check(policy_full_count($db,$request,$channel)===[1,1],"$channel resume creates neither another notice nor another outbox row");
    $fake=$channel==='email'?new PolicyMailTransport():new PolicyMaxTransport();policy_send_channel($db,$channel,$fake);
    policy_check(count($fake->calls)===1 && policy_full_row($db,$request,$channel)['state']==='sent',"$channel resumed full notice is delivered exactly once");
    $usage=email_quota_status($db)['used'];
    policy_command($db,'student',fn($s)=>$s->respond('i-'.$request.'-student',['action'=>'withdraw']));
    policy_command($db,'outsider',fn($s)=>$s->respond('i-'.$request.'-outsider',['action'=>'accept']));
    policy_send_channel($db,$channel,$fake);
    policy_check(count($fake->calls)===1 && policy_full_count($db,$request,$channel)===[1,1],"$channel further vacancy/refill never duplicates a delivered full notice");
    policy_check(email_quota_status($db)['used']===$usage,"$channel later oscillation does not change used mail quota");
}
foreach(['email','max'] as $channel){
    policy_clean_queues($db);policy_channel($db,'admin',$channel);
    $request='full-obsolete-'.$channel;policy_request($db,$request);
    policy_command($db,'student2',fn($s)=>$s->respond('i-'.$request.'-student2',['action'=>'accept']));
    $original=policy_full_row($db,$request,$channel);$table=$channel==='email'?'email_outbox':'max_outbox';
    policy_command($db,'student2',fn($s)=>$s->respond('i-'.$request.'-student2',['action'=>'withdraw']));
    execute_sql($db,"UPDATE $table SET last_error='NOTIFICATION_OBSOLETE' WHERE id=?",[$original['id']]);
    policy_command($db,'student',fn($s)=>$s->respond('i-'.$request.'-student',['action'=>'accept']));
    policy_check(policy_full_row($db,$request,$channel)['state']==='pending' && policy_full_row($db,$request,$channel)['id']===$original['id'],"$channel an obsolete unsent full notice can resume after actual refill");
    $fake=$channel==='email'?new PolicyMailTransport():new PolicyMaxTransport();policy_send_channel($db,$channel,$fake);
    policy_check(count($fake->calls)===1 && policy_full_count($db,$request,$channel)===[1,1],"$channel obsolete-resumed notice sends once without duplication");
}
$blocked=[['cancelled','ADMIN_CANCELLED'],['cancelled','CHANNEL_CHANGED'],['uncertain','SMTP_REPLY_LOST'],['sending',null]];
foreach(['email','max'] as $channel)foreach($blocked as $index=>[$state,$reason]){
    policy_clean_queues($db);policy_channel($db,'admin',$channel);
    $request='full-block-'.$index.'-'.$channel;policy_request($db,$request);
    policy_command($db,'student2',fn($s)=>$s->respond('i-'.$request.'-student2',['action'=>'accept']));
    $original=policy_full_row($db,$request,$channel);$table=$channel==='email'?'email_outbox':'max_outbox';
    $attempts=in_array($state,['sending','uncertain'],true)?1:0;
    if($channel==='email' && $attempts){max_atomic($db,function()use($db,$original,$state){$slot=email_quota_reserve($db,mail_settings(),$original['id'],1);if($state==='uncertain')email_quota_finish($db,$slot,'uncertain');});}
    execute_sql($db,"UPDATE $table SET state=?,attempts=?,last_error=?,lease_until=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 HOUR) WHERE id=?",[$state,$attempts,$reason,$original['id']]);
    $usage=email_quota_status($db)['used'];
    policy_command($db,'student2',fn($s)=>$s->respond('i-'.$request.'-student2',['action'=>'withdraw']));
    policy_command($db,'student',fn($s)=>$s->respond('i-'.$request.'-student',['action'=>'accept']));
    $current=policy_full_row($db,$request,$channel);
    policy_check($current['state']===$state && $current['last_error']===$reason && $current['id']===$original['id'],"$channel refill never undoes $state/$reason");
    policy_check((int)$current['attempts']===$attempts && policy_full_count($db,$request,$channel)===[1,1],"$channel blocked resume preserves attempts and history");
    policy_check(email_quota_status($db)['used']===$usage,"$channel blocked resume cannot alter previously spent or reserved quota");
}
// A possibly delivered full notice in the other channel blocks replay too.
foreach(['email','max'] as $channel){
    policy_clean_queues($db);policy_channel($db,'admin',$channel);
    $request='full-cross-'.$channel;policy_request($db,$request);
    policy_command($db,'student2',fn($s)=>$s->respond('i-'.$request.'-student2',['action'=>'accept']));
    $original=policy_full_row($db,$request,$channel);$other=$channel==='email'?'max':'email';
    $oid=new_id();
    if($other==='email'){
        execute_sql($db,"INSERT INTO email_outbox (id,event_key,user_id,notification_id,recipient_email,state,attempts,last_error) VALUES (?,?,?,?,?,'uncertain',1,'SMTP_REPLY_LOST')",[$oid,'old-channel-'.$oid,'admin',$original['notice_id'],'admin@example.test']);
        max_atomic($db,function()use($db,$oid){$slot=email_quota_reserve($db,mail_settings(),$oid,1);email_quota_finish($db,$slot,'uncertain');});
    }else execute_sql($db,"INSERT INTO max_outbox (id,event_key,user_id,notification_id,max_user_id,text,attachments_json,state,attempts,last_error) VALUES (?,?,?,?,?,?,?,'uncertain',1,'UNKNOWN_RESULT')",[$oid,'old-channel-'.$oid,'admin',$original['notice_id'],'887001','Already tried','[]']);
    $usage=email_quota_status($db)['used'];
    policy_command($db,'student2',fn($s)=>$s->respond('i-'.$request.'-student2',['action'=>'withdraw']));
    policy_command($db,'student',fn($s)=>$s->respond('i-'.$request.'-student',['action'=>'accept']));
    policy_check(policy_full_row($db,$request,$channel)['state']==='cancelled',"$channel cannot rearm when $other has an uncertain prior send");
    policy_check(email_quota_status($db)['used']===$usage,"$channel cross-channel suppression leaves quota unchanged");
}

echo "PASS: $checks notification policy checks (fake email/MAX, no network)\n";
