import {webcrypto} from 'node:crypto';
globalThis.crypto ??= webcrypto;
import test from 'node:test';
import assert from 'node:assert/strict';
import {DemoProvider} from '../public/assets/js/demo-provider.js';
import {validateRequest,overlap} from '../public/assets/js/domain.js';
import {HttpProvider} from '../public/assets/js/http-provider.js';
import {esc} from '../public/assets/js/ui.js';
const provider=()=>new DemoProvider({storage:null,delay:0,now:()=>Date.parse('2026-11-01T00:00:00+11:00')});
const request=(extra={})=>({title:'Проверка сквозного сценария',description:'Вымышленная заявка для проверки.',type:'help',startsAt:'2026-11-16T10:00:00+11:00',endsAt:'2026-11-16T12:00:00+11:00',audience:'selected',groupIds:['g1'],limit:1,location:'Библиотека',...extra});

test('автор → куратор → студент → отчёт → лимит → отмена → добор',async()=>{
 const api=provider(),e=await api.createRequest(request());
 assert.equal(e.status,'awaiting_approvals');
 await api.setActor('s2');assert.equal((await api.getWorkspace()).invitations.some(i=>i.requestId===e.id),false);
 await api.setActor('t1');await api.decideGroup(`${e.id}-g1`,'approved');
 await api.setActor('s2');await api.respondInvitation(`${e.id}-s2`,'accept');await api.respondInvitation(`${e.id}-s2`,'accept');
 await api.setActor('s3');assert.equal((await api.getWorkspace()).invitations.find(i=>i.requestId===e.id).state,'full');
 await assert.rejects(api.respondInvitation(`${e.id}-s3`,'accept'),{code:'CAPACITY_FULL'});
 await api.setActor('t1');const report=await api.getRequest(e.id);assert.equal(report.request.participantCount,1);assert.equal(report.request.status,'full');assert.equal(report.request.lifecycle,'active');
 await api.setActor('s2');await api.respondInvitation(`${e.id}-s2`,'withdraw');
 await api.setActor('s3');await api.respondInvitation(`${e.id}-s3`,'accept');
 await api.setActor('t1');assert.equal((await api.getRequest(e.id)).request.participantCount,1);
});
test('только куратор при его наличии; отказ не передаётся старосте',async()=>{
 const api=provider(),e=await api.createRequest(request());await api.setActor('s3');
 await assert.rejects(api.decideGroup(`${e.id}-g1`,'approved'),{code:'FORBIDDEN'});
 await api.setActor('t1');await api.decideGroup(`${e.id}-g1`,'rejected');
 await api.setActor('s3');assert.equal((await api.getWorkspace()).approvals.some(a=>a.requestId===e.id),false);
 assert.equal((await api.getWorkspace()).invitations.some(i=>i.requestId===e.id),false);
});
for(const finalAction of ['decline','withdraw'])test(`${finalAction} окончателен для этой заявки даже при полном лимите и демо-ошибках`,async()=>{
 const api=provider(),event=await api.createRequest(request());
 await api.decideGroup(`${event.id}-g1`,'approved');
 await api.setActor('s2');
 if(finalAction==='withdraw')await api.respondInvitation(`${event.id}-s2`,'accept');
 await api.respondInvitation(`${event.id}-s2`,finalAction);
 await api.setActor('s3');await api.respondInvitation(`${event.id}-s3`,'accept');
 await api.setActor('s2');
 for(const scenario of ['normal','last_place','conflict']){
  await api.setScenario(scenario);
  await assert.rejects(api.respondInvitation(`${event.id}-s2`,'accept'),{code:'STATE_CHANGED'});
  const view=(await api.getWorkspace()).invitations.find(item=>item.id===`${event.id}-s2`);
  assert.equal(view.response,finalAction==='decline'?'declined':'withdrawn');
  assert.deepEqual(view.allowedActions,[]);
 }
 await api.setScenario('normal');await api.setActor('t1');
 const other=await api.createRequest(request({startsAt:'2026-11-17T10:00:00+11:00',endsAt:'2026-11-17T12:00:00+11:00'}));
 await api.decideGroup(`${other.id}-g1`,'approved');await api.setActor('s2');
 assert.equal((await api.respondInvitation(`${other.id}-s2`,'accept')).response,'accepted','refusal does not block another event');
});
test('староста без куратора совмещает оба кабинета',async()=>{
 const api=provider(),e=await api.createRequest(request({groupIds:['g3']}));await api.setActor('s1');
 await api.decideGroup(`${e.id}-g3`,'approved');const w=await api.getWorkspace();
 assert(w.viewer.roles.includes('student'));assert(w.viewer.roles.includes('leader'));assert(w.invitations.some(i=>i.requestId===e.id));
});
test('пересечения отклоняются, причины не раскрываются автору',async()=>{
 const api=provider(),a=await api.createRequest(request({limit:null})),b=await api.createRequest(request({limit:null}));
 await api.decideGroup(`${a.id}-g1`,'approved');await api.decideGroup(`${b.id}-g1`,'approved');
 await api.setActor('s2');await api.respondInvitation(`${a.id}-s2`,'accept');
 assert.equal((await api.getWorkspace()).invitations.find(i=>i.requestId===b.id).response,'declined');
 const c=await (async()=>{await api.setActor('t1');const c=await api.createRequest(request({limit:null}));await api.decideGroup(`${c.id}-g1`,'approved');return c;})();
 await api.setActor('s2');await assert.rejects(api.respondInvitation(`${c.id}-s2`,'accept'),{code:'TIME_CONFLICT'});
 await api.setActor('t1');const report=await api.getRequest(b.id);const row=report.responses.find(r=>r.userId==='s2');
 assert.deepEqual(Object.keys(row).sort(),['groupId','id','name','reservationPosition','response','userId']);assert.equal(row.response,'declined');
});
test('валидирует даты, нулевой/дробный лимит, группы и расписание',async()=>{
 const api=provider();for(const input of [request({limit:0}),request({limit:1.5}),request({groupIds:[]}),request({endsAt:'2026-11-15T10:00:00+11:00'})])assert.throws(()=>validateRequest(input),{code:'VALIDATION_ERROR'});
 assert.equal(validateRequest(request({limit:null})).limit,null);
 await assert.rejects(api.createRequest(request({audience:'free'})),{code:'SCHEDULE_UNAVAILABLE'});
 assert.deepEqual((await api.createRequest(request({audience:'free',demoSchedule:true}))).groupIds,['g1','g3']);
 assert.equal(overlap(request(),request({startsAt:'2026-11-16T12:00:00+11:00',endsAt:'2026-11-16T13:00:00+11:00'})),false);
});
test('отменённая заявка блокирует новые ответы',async()=>{
 const api=provider();await api.setActor('s2');await assert.rejects(api.respondInvitation('e5-s2','accept'),{code:'STATE_CHANGED'});
});
test('администратор редактирует пользователей, роли и группы',async()=>{
 const api=provider();await api.setActor('a1');const group=await api.saveGroup({name:'ТЕСТ-26',faculty:'Демо',curatorId:null,leaderId:null});
 const u=await api.saveUser({name:'Тестовый Студент',email:'test@example.test',groupId:group.id,roles:['student','leader']});
 await api.saveGroup({...group,leaderId:u.id});
 await assert.rejects(api.saveUser({...u,roles:['leader']}),{code:'VALIDATION_ERROR'});
 await assert.rejects(api.saveUser({...u,groupId:null}),{code:'VALIDATION_ERROR'});
 assert.equal((await api.getWorkspace()).groups.find(g=>g.id===group.id).leaderId,u.id);
});
test('ошибка HTTP не заменяется демоданными',async()=>{
 const original=globalThis.fetch;globalThis.fetch=async()=>({ok:false,json:async()=>({error:{code:'CAPACITY_FULL',message:'Мест нет'}})});
 try{await assert.rejects(new HttpProvider('/api/v1').respondInvitation('1','accept'),{code:'CAPACITY_FULL'});}finally{globalThis.fetch=original;}
});
test('экраны пустых данных, ошибки и имитации гонки доступны явно',async()=>{
 const api=provider();await api.setScenario('empty');assert.equal((await api.getWorkspace()).requests.length,0);
 await api.setScenario('error');await assert.rejects(api.getWorkspace(),{code:'NETWORK_ERROR'});assert((await api.getWorkspace()).requests.length);
 await api.setActor('s2');await api.setScenario('last_place');await assert.rejects(api.respondInvitation('e1-s2','accept'),{code:'CAPACITY_FULL'});
 assert.equal((await api.getWorkspace()).invitations.find(i=>i.id==='e1-s2').response,'pending');
});
test('HTTP повтор после разрыва использует тот же ключ логической операции',async()=>{
 const original=globalThis.fetch,keys=[];let fail=true;
 globalThis.fetch=async(url,options)=>{if(url.endsWith('/auth/session'))return {ok:true,status:200,json:async()=>({data:{csrfToken:'test-csrf'}})};keys.push(options.headers['Idempotency-Key']);if(fail){fail=false;throw Error('offline');}return {ok:true,status:200,json:async()=>({data:{id:'new'}})};};
 try{const api=new HttpProvider('/api/v1');await assert.rejects(api.createRequest(request()),{code:'NETWORK_ERROR'});await api.createRequest(request());assert.equal(keys.length,2);assert.ok(keys[0]);assert.equal(keys[0],keys[1]);}finally{globalThis.fetch=original;}
});
test('пользовательская разметка экранируется как текст',()=>{
 assert.equal(esc('<img src=x onerror="alert(1)">'), '&lt;img src=x onerror=&quot;alert(1)&quot;&gt;');
});

test('административный HTTP адаптер использует id только в адресе',async()=>{
 const original=globalThis.fetch,requests=[];
 globalThis.fetch=async(url,options)=>{
  if(url.endsWith('/auth/session'))return {ok:true,status:200,json:async()=>({data:{csrfToken:'csrf'}})};
  requests.push({url,method:options.method,body:JSON.parse(options.body),csrf:options.headers['X-CSRF-Token']});
  return {ok:true,status:200,json:async()=>({data:{id:'saved'}})};
 };
 try{
  const api=new HttpProvider('/api/v1');
  await api.saveUser({id:'u/1',name:'Имя',roles:['teacher']});
  await api.saveGroup({id:'g1',status:'draft',name:'Группа',leaderId:null});
  await api.saveUser({name:'Новый',roles:['admin']});
  assert.deepEqual(requests,[
   {url:'/api/v1/admin/users/u%2F1',method:'PATCH',body:{name:'Имя',roles:['teacher']},csrf:'csrf'},
   {url:'/api/v1/admin/groups/g1',method:'PATCH',body:{name:'Группа',leaderId:null},csrf:'csrf'},
   {url:'/api/v1/admin/users',method:'POST',body:{name:'Новый',roles:['admin']},csrf:'csrf'},
  ]);
 }finally{globalThis.fetch=original;}
});

test('одновременные команды получают CSRF одной сессии, повтор после CSRF_FAILED обновляет токен',async()=>{
 const original=globalThis.fetch;let sessions=0,attempts=0;const headers=[];
 globalThis.fetch=async(url,options)=>{
  if(url.endsWith('/auth/session')){sessions++;await Promise.resolve();return {ok:true,status:200,json:async()=>({data:{csrfToken:'csrf-'+sessions}})};}
  headers.push(options.headers['X-CSRF-Token']);attempts++;
  if(attempts===3)return {ok:false,status:403,json:async()=>({error:{code:'CSRF_FAILED',message:'Обновите токен'}})};
  return {ok:true,status:200,json:async()=>({data:{id:'saved'}})};
 };
 try{
  const api=new HttpProvider('/api/v1');
  await Promise.all([api.saveUser({name:'Первый'}),api.saveUser({name:'Второй'})]);
  assert.equal(sessions,1);assert.deepEqual(headers,['csrf-1','csrf-1']);
  await assert.rejects(api.saveUser({name:'Третий'}),{code:'CSRF_FAILED'});
  await api.saveUser({name:'Третий'});
  assert.equal(sessions,2);assert.equal(headers.at(-1),'csrf-2');
 }finally{globalThis.fetch=original;}
});

test('успешный HTTP статус без data не считается успешной операцией',async()=>{
 const original=globalThis.fetch;
 globalThis.fetch=async()=>({ok:true,status:200,json:async()=>({})});
 try{await assert.rejects(new HttpProvider('/api/v1').getWorkspace(),{code:'INVALID_RESPONSE'});}finally{globalThis.fetch=original;}
});

test('черновик группы не участвует в аудитории, назначение старосты активирует группу',async()=>{
 const api=provider();await api.setActor('a1');
 const draft=await api.saveGroup({name:'НОВАЯ-26',faculty:'',curatorId:null,leaderId:null});
 assert.equal(draft.status,'draft');
 const all=await api.createRequest(request({audience:'all'}));
 assert(!all.groupIds.includes(draft.id));
 await assert.rejects(api.createRequest(request({groupIds:[draft.id]})),{code:'VALIDATION_ERROR'});
 const student=await api.saveUser({name:'Новый староста',email:'new-leader@example.test',roles:['student','leader'],groupId:draft.id});
 const group=await api.saveGroup({id:draft.id,leaderId:student.id});
 assert.equal(group.status,'active');
 await assert.rejects(api.saveGroup({id:group.id,leaderId:null}),{code:'VALIDATION_ERROR'});
 const event=await api.createRequest(request({groupIds:[group.id]}));
 assert.deepEqual(event.groupIds,[group.id]);
 await api.setActor(student.id);await api.decideGroup(`${event.id}-${group.id}`,'approved');
 assert((await api.getWorkspace()).invitations.some(i=>i.requestId===event.id));
});

test('демо сохраняет ограничения ролей, назначений и частичные изменения пользователя',async()=>{
 const api=provider();await api.setActor('a1');
 await assert.rejects(api.saveUser({name:'Смешанные роли',email:'mixed@example.test',roles:['student','teacher'],groupId:'g1'}),{code:'VALIDATION_ERROR'});
 await assert.rejects(api.saveUser({name:'Без группы',email:'no-group@example.test',roles:['student'],groupId:null}),{code:'VALIDATION_ERROR'});
 await assert.rejects(api.saveUser({id:'t1',roles:['teacher']}),{code:'VALIDATION_ERROR'});
 await assert.rejects(api.saveUser({id:'s3',groupId:'g3'}),{code:'VALIDATION_ERROR'});
 const updated=await api.saveUser({id:'s2',name:'Новое имя'});
 assert.equal(updated.groupId,'g1');assert.deepEqual(updated.roles,['student']);assert.equal(updated.name,'Новое имя');
 await api.saveGroup({id:'g1',curatorId:null});
 const teacher=await api.saveUser({id:'t1',roles:['teacher']});
 assert.deepEqual(teacher.roles,['teacher']);
});

async function reserveEvent(api,extra={}){
 await api.setActor('a1');
 await api.saveUser({id:'s4',roles:['student','leader']});
 await api.saveGroup({id:'g2',leaderId:'s4'});
 await api.setActor('t1');
 const event=await api.createRequest(request({groupIds:['g1','g2'],...extra}));
 await api.decideGroup(`${event.id}-g1`,'approved');
 await api.setActor('t2');await api.decideGroup(`${event.id}-g2`,'approved');
 return event;
}

test('participation closes exactly at the start, while an undecided invitation can still be declined until the end',async()=>{
 const start=Date.parse('2031-05-10T10:00:00+11:00'),end=start+2*60*60*1000;
 let now=start-60*1000;
 const api=new DemoProvider({storage:null,delay:0,now:()=>now});
 const event=await reserveEvent(api,{startsAt:new Date(start).toISOString(),endsAt:new Date(end).toISOString()});
 await api.setActor('s2');await api.respondInvitation(`${event.id}-s2`,'accept');
 await api.setActor('s3');await api.respondInvitation(`${event.id}-s3`,'reserve');
 now=start;
 for(const user of ['s2','s3','s4']){
  await api.setActor(user);
  const view=(await api.getWorkspace()).invitations.find(item=>item.requestId===event.id);
  assert.deepEqual(view.allowedActions,user==='s4'?['decline']:[]);
  for(const action of ['accept','reserve','withdraw'])await assert.rejects(api.respondInvitation(view.id,action),{code:'EVENT_STARTED'});
 }
 await api.setActor('t1');await api.updateRequest(event.id,{limit:2});
 const report=await api.getRequest(event.id);
 assert.equal(report.request.participantCount,1,'a limit increase cannot promote reserve after the event has started');
 assert.equal(report.request.reservedCount,1);
 await api.setActor('s3');assert.equal((await api.getWorkspace()).invitations.find(item=>item.requestId===event.id).response,'reserved');
 await api.setActor('s4');assert.equal((await api.respondInvitation(`${event.id}-s4`,'decline')).response,'declined');
 now=end;
 assert.deepEqual((await api.getWorkspace()).invitations.find(item=>item.requestId===event.id).allowedActions,[]);
 for(const action of ['accept','reserve','withdraw','decline'])await assert.rejects(api.respondInvitation(`${event.id}-s4`,action),{code:'EVENT_ENDED'});
});

test('a withdrawal one millisecond before the start still promotes the next reserve',async()=>{
 const start=Date.parse('2031-05-10T10:00:00+11:00');
 let now=start-60*1000;
 const api=new DemoProvider({storage:null,delay:0,now:()=>now});
 const event=await reserveEvent(api,{startsAt:new Date(start).toISOString(),endsAt:new Date(start+7200000).toISOString()});
 await api.setActor('s2');await api.respondInvitation(`${event.id}-s2`,'accept');
 await api.setActor('s3');await api.respondInvitation(`${event.id}-s3`,'reserve');
 now=start-1;
 await api.setActor('s2');assert.equal((await api.respondInvitation(`${event.id}-s2`,'withdraw')).response,'withdrawn');
 await api.setActor('s3');const promoted=(await api.getWorkspace()).invitations.find(item=>item.requestId===event.id);
 assert.equal(promoted.response,'accepted');assert.equal(promoted.request.participantCount,1);assert.equal(promoted.request.reservedCount,0);
 now=start;
 assert.deepEqual((await api.getWorkspace()).invitations.find(item=>item.requestId===event.id).allowedActions,[]);
 await assert.rejects(api.respondInvitation(promoted.id,'withdraw'),{code:'EVENT_STARTED'});
});

test('reserve is explicit FIFO, promotion notifies the participant and removes only the main vacancy',async()=>{
 const api=provider(),event=await reserveEvent(api);
 await api.setActor('s2');await api.respondInvitation(`${event.id}-s2`,'accept');
 await api.setActor('s3');
 await assert.rejects(api.respondInvitation(`${event.id}-s3`,'accept'),{code:'CAPACITY_FULL'});
 let view=(await api.getWorkspace()).invitations.find(item=>item.requestId===event.id);
 assert.equal(view.response,'pending');assert.deepEqual(view.allowedActions,['reserve','decline']);
 assert.equal((await api.respondInvitation(view.id,'reserve')).reservationPosition,1);
 await api.setActor('s4');assert.equal((await api.respondInvitation(`${event.id}-s4`,'reserve')).reservationPosition,2);
 await api.setActor('s2');await api.respondInvitation(`${event.id}-s2`,'withdraw');
 await api.setActor('s3');view=(await api.getWorkspace()).invitations.find(item=>item.requestId===event.id);
 assert.equal(view.response,'accepted');assert.equal(view.reservationPosition,null);assert.equal(view.reservedAt,null);
 assert.equal(view.request.participantCount,1);assert.equal(view.request.reservedCount,1);assert.equal(view.request.needsRefill,false);
 assert((await api.getWorkspace()).notifications.some(item=>item.requestId===event.id&&item.title==='Место освободилось'));
 await api.setActor('s4');view=(await api.getWorkspace()).invitations.find(item=>item.requestId===event.id);
 assert.equal(view.response,'reserved');assert.equal(view.reservationPosition,1);assert.deepEqual((await api.getRequest(event.id)).responses,[],'student has no list of other participants');
 await api.respondInvitation(view.id,'withdraw');
 for(const action of ['accept','reserve'])await assert.rejects(api.respondInvitation(view.id,action),{code:'STATE_CHANGED'});
 await api.setActor('t1');const report=await api.getRequest(event.id);
 assert.equal(report.request.reservedCount,0);assert.equal(report.responses.find(item=>item.userId==='s4').response,'declined');
});

test('leaving the head of the reserve queue advances the next student without allowing the withdrawn student to rejoin',async()=>{
 const api=provider(),event=await reserveEvent(api);
 await api.setActor('s2');await api.respondInvitation(`${event.id}-s2`,'accept');
 await api.setActor('s3');assert.equal((await api.respondInvitation(`${event.id}-s3`,'reserve')).reservationPosition,1);
 await api.setActor('s4');assert.equal((await api.respondInvitation(`${event.id}-s4`,'reserve')).reservationPosition,2);
 await api.setActor('t1');let report=await api.getRequest(event.id);
 assert.equal(report.request.participantCount,1);assert.equal(report.request.reservedCount,2);
 assert.deepEqual(report.responses.map(({userId,response,reservationPosition})=>({userId,response,reservationPosition})),[
  {userId:'s2',response:'accepted',reservationPosition:null},
  {userId:'s3',response:'reserved',reservationPosition:1},
  {userId:'s4',response:'reserved',reservationPosition:2},
 ]);
 await api.setActor('s3');const withdrawn=await api.respondInvitation(`${event.id}-s3`,'withdraw');
 assert.equal(withdrawn.response,'withdrawn');assert.equal(withdrawn.reservationPosition,null);assert.equal(withdrawn.reservedAt,null);assert.deepEqual(withdrawn.allowedActions,[]);
 assert.equal(withdrawn.request.participantCount,1);assert.equal(withdrawn.request.reservedCount,1);
 for(const action of ['accept','reserve'])await assert.rejects(api.respondInvitation(withdrawn.id,action),{code:'STATE_CHANGED'});
 await api.setActor('s4');let view=(await api.getWorkspace()).invitations.find(item=>item.requestId===event.id);
 assert.equal(view.response,'reserved');assert.equal(view.reservationPosition,1,'the remaining student moves to the front immediately');
 await api.setActor('t1');report=await api.getRequest(event.id);
 assert.deepEqual(report.responses.map(({userId,response,reservationPosition})=>({userId,response,reservationPosition})),[
  {userId:'s2',response:'accepted',reservationPosition:null},
  {userId:'s3',response:'declined',reservationPosition:null},
  {userId:'s4',response:'reserved',reservationPosition:1},
 ]);
 await api.setActor('s2');await api.respondInvitation(`${event.id}-s2`,'withdraw');
 await api.setActor('s4');view=(await api.getWorkspace()).invitations.find(item=>item.requestId===event.id);
 assert.equal(view.response,'accepted','the remaining reserve, rather than the withdrawn head, receives the vacancy');
 assert.equal(view.reservationPosition,null);assert.equal(view.reservedAt,null);
 assert.equal(view.request.participantCount,1);assert.equal(view.request.reservedCount,0);assert.equal(view.request.needsRefill,false);assert.equal(view.request.recruitment,'full');
 await api.setActor('s3');view=(await api.getWorkspace()).invitations.find(item=>item.requestId===event.id);
 assert.equal(view.response,'withdrawn');assert.deepEqual(view.allowedActions,[]);
 for(const action of ['accept','reserve'])await assert.rejects(api.respondInvitation(view.id,action),{code:'STATE_CHANGED'});
 await api.setActor('t1');report=await api.getRequest(event.id);
 assert.equal(report.request.participantCount,1);assert.equal(report.request.reservedCount,0);
 assert.deepEqual(report.responses.map(({userId,response,reservationPosition})=>({userId,response,reservationPosition})),[
  {userId:'s2',response:'declined',reservationPosition:null},
  {userId:'s3',response:'declined',reservationPosition:null},
  {userId:'s4',response:'accepted',reservationPosition:null},
 ]);
});

test('reserve promotion skips a participant whose current permissions no longer allow participation',async()=>{
 const api=provider(),event=await reserveEvent(api);
 await api.setActor('s2');await api.respondInvitation(`${event.id}-s2`,'accept');
 await api.setActor('s3');await api.respondInvitation(`${event.id}-s3`,'reserve');
 await api.setActor('s4');await api.respondInvitation(`${event.id}-s4`,'reserve');
 api.state.users.find(item=>item.id==='s3').active=false;
 await api.setActor('s2');await api.respondInvitation(`${event.id}-s2`,'withdraw');
 assert.equal(api.state.invitations.find(item=>item.id===`${event.id}-s3`).response,'declined');
 await api.setActor('s4');assert.equal((await api.getWorkspace()).invitations.find(item=>item.requestId===event.id).response,'accepted');
});

test('overlapping reserves can coexist until one becomes accepted and closes the other invitation',async()=>{
 const api=provider(),a=await reserveEvent(api),b=await reserveEvent(api);
 await api.setActor('s2');await api.respondInvitation(`${a.id}-s2`,'accept');
 await api.setActor('s4');await api.respondInvitation(`${b.id}-s4`,'accept');
 await api.setActor('s3');await api.respondInvitation(`${a.id}-s3`,'reserve');await api.respondInvitation(`${b.id}-s3`,'reserve');
 await api.setActor('s2');await api.respondInvitation(`${a.id}-s2`,'withdraw');
 await api.setActor('s3');const invitations=(await api.getWorkspace()).invitations;
 assert.equal(invitations.find(item=>item.requestId===a.id).response,'accepted');
 assert.equal(invitations.find(item=>item.requestId===b.id).response,'declined');
 await assert.rejects(api.respondInvitation(`${b.id}-s3`,'reserve'),{code:'STATE_CHANGED'});
});

test('increasing the limit promotes FIFO while an already freed place can be accepted on explicit reserve consent',async()=>{
 const api=provider(),event=await reserveEvent(api);
 await api.setActor('s2');await api.respondInvitation(`${event.id}-s2`,'accept');
 await api.setActor('s3');await api.respondInvitation(`${event.id}-s3`,'reserve');
 await api.setActor('s4');await api.respondInvitation(`${event.id}-s4`,'reserve');
 await api.setActor('t1');const updated=await api.updateRequest(event.id,{limit:3});
 assert.equal(updated.participantCount,3);assert.equal(updated.reservedCount,0);
 const other=await reserveEvent(api,{startsAt:'2026-11-18T10:00:00+11:00',endsAt:'2026-11-18T12:00:00+11:00'});
 await api.setActor('s2');const result=await api.respondInvitation(`${other.id}-s2`,'reserve');
 assert.equal(result.response,'accepted');assert.equal(result.reservationPosition,null);
});
