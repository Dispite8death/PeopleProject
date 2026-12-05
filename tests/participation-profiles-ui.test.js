import test from 'node:test';
import assert from 'node:assert/strict';
import {ParticipationProfilesManager,renderParticipationCounts,renderParticipationDecisions,renderParticipationCard,renderParticipationEvent} from '../public/assets/js/participation-profiles-ui.js';
import {HttpProvider} from '../public/assets/js/http-provider.js';

const counts={total:8,accepted:3,declined:3,declinedOnly:2,withdrawn:1,pending:1,reserved:1};
const pagination={page:1,perPage:20,total:1,pages:1};
const student={id:'student-1',name:'Анна Иванова',active:true,currentGroup:{id:'group-1',name:'ПиБ-51'},summary:counts};
const group={id:'group-1',name:'ПиБ-51',faculty:'Политехнический институт',status:'active',summary:{students:counts,decisions:{total:4,approved:2,rejected:1,pending:1}}};
const event={requestId:'request-1',title:'Книжная ярмарка',type:'event',startsAt:'2026-12-02T00:00:00Z',endsAt:'2026-12-02T02:00:00Z',response:'accepted',group:{id:'group-1',name:'ПиБ-51'},lifecycle:'completed'};
const manager=()=>new ParticipationProfilesManager({getApi:()=>({}),paint:()=>{},isActive:()=>false});

test('response summary keeps reserve and no response separate and explains withdrawn within declines',()=>{
 const html=renderParticipationCounts(counts);assert(html.includes('Согласия'));assert(html.includes('Отказы'));assert(html.includes('Без ответа'));assert(html.includes('Резерв'));assert(html.includes('из них отменили участие: 1'));assert(html.includes('Всего приглашений на завершённые заявки: <strong>8</strong>'));assert(html.includes('Резерв учитывается отдельно'));
 const malformed=renderParticipationCounts({total:-1,accepted:NaN,declined:'4',pending:-2,reserved:Infinity});assert(!malformed.includes('NaN'));assert(!malformed.includes('Infinity'));assert(!malformed.includes('<strong>-'));
});

test('student and group cards show different decision contexts rather than treating group approval as attendance',()=>{
 const person=renderParticipationCard(student,'students');assert(person.includes('Анна Иванова'));assert(person.includes('8 приглашений'));assert(!person.includes('Решения представителя'));assert(person.includes('data-kind="students"'));
 const cohort=renderParticipationCard(group,'groups');assert(cohort.includes('Ответы студентов'));assert(cohort.includes('Решения представителя'));assert(cohort.includes('Разрешено'));assert(cohort.includes('Отклонено'));assert(cohort.includes('Без решения'));assert(cohort.includes('data-kind="groups"'));
 assert(renderParticipationCard({...student,active:false},'students').includes('Учётная запись выключена'));
 assert(renderParticipationCard({...group,status:'draft'},'groups').includes('Группа-черновик'));
});

test('untrusted names, identity, faculty, request text and deciders are escaped',()=>{
 const attack='<img src=x onerror="alert(1)">';
 for(const html of [renderParticipationCard({...student,id:attack,name:attack,currentGroup:{id:attack,name:attack}},'students'),renderParticipationCard({...group,id:attack,name:attack,faculty:attack},'groups'),renderParticipationEvent({...event,title:attack,requestId:attack,group:{id:attack,name:attack}},'students'),renderParticipationEvent({...event,title:attack,decision:'approved',students:counts,decidedBy:{id:attack,name:attack}},'groups')]){
  assert(!html.includes('<img'));assert(html.includes('&lt;img'));
 }
});

test('event response and group approval remain separate with explicit legacy missing-decision state',()=>{
 const accepted=renderParticipationEvent(event,'students');assert(accepted.includes('Подтверждено участие'));assert(!accepted.includes('посетил'));assert(accepted.includes('data-participation-action="request"'));assert(accepted.includes('data-kind="groups"'));
 const pending=renderParticipationEvent({...event,response:'pending'},'students');assert(pending.includes('Нет ответа'));
 const reserved=renderParticipationEvent({...event,response:'reserved'},'students');assert(reserved.includes('Остался в резерве'));
 const missing=renderParticipationEvent({...event,decision:null,students:{total:0}},'groups');assert(missing.includes('Нет сохранённого согласования'));assert(!missing.includes('Решение не принято'));
 assert(renderParticipationDecisions({approved:2,rejected:1,pending:0}).includes('Решения представителей групп'));
});

test('manager list is server-paginated, has no client-side slicing, and displays completed-only caveat',async()=>{
 const ui=manager(),calls=[];ui.getApi=()=>({getParticipationProfiles:async filters=>{calls.push(filters);return {kind:'students',items:[student],pagination:{page:2,perPage:20,total:35,pages:2},scope:{lifecycle:'completed',attendanceConfirmed:false}};}});
 await ui.load({kind:'students',search:'Анна',page:2,perPage:100});assert.equal(calls[0].perPage,20);assert.equal(ui.data.items.length,1);
 const html=ui.render();assert(html.includes('Страница 2 из 2'));assert(html.includes('Найдено: <strong>35</strong>'));assert(html.includes('Только статус «Завершено»'));assert(html.includes('Действующие и отменённые заявки не участвуют'));assert(html.includes('а не подтверждённое посещение'));assert(html.includes('автоматические из-за пересечения'));assert(html.includes('name="search"'));
});

test('student detail preserves historical event group and group detail explains decisions and counting units',async()=>{
 const ui=manager();ui.getApi=()=>({getParticipationProfile:async(kind,id)=>kind==='students'?{kind:'student',student:{...student,currentGroup:{id:'new-group',name:'Новая группа'}},summary:counts,events:[event],pagination}:{kind:'group',group,summary:group.summary,events:[{...event,decision:'approved',decidedBy:{id:'teacher',name:'Куратор',role:'curator'},students:counts}],pagination}});
 await ui.open('students','student-1');const person=ui.render();assert(person.includes('Новая группа'));assert(person.includes('ПиБ-51'));assert(person.includes('Перевод в другую группу'));assert(person.includes('8</strong>'));
 await ui.open('groups','group-1');const cohort=ui.render();assert(cohort.includes('Решения куратора или старосты'));assert(cohort.includes('не согласия студентов'));assert(cohort.includes('Один студент может учитываться в нескольких'));assert(cohort.includes('История относится к группе, указанной в приглашении'));
});

test('profile load failures offer retry and never replace a list with invented zeros',async()=>{
 const ui=manager();ui.getApi=()=>({getParticipationProfiles:async()=>{throw Object.assign(new Error('Ошибка загрузки'),{code:'NETWORK_ERROR'});}});
 await ui.load();const html=ui.render();assert(html.includes('Не удалось загрузить отчёт'));assert(html.includes('Ошибка загрузки'));assert(html.includes('Повторить загрузку'));assert(!html.includes('Профилей по этому поиску нет'));
});

test('stale response after switching list type cannot replace newer profile data',async()=>{
 const ui=manager();let resolveOld;ui.getApi=()=>({getParticipationProfiles:filters=>filters.kind==='students'?new Promise(resolve=>{resolveOld=resolve;}):Promise.resolve({kind:'groups',items:[group],pagination})});
 const old=ui.load({kind:'students'});await ui.load({kind:'groups'});resolveOld({kind:'students',items:[student],pagination});await old;
 assert.equal(ui.filters.kind,'groups');assert.equal(ui.data.kind,'groups');assert.equal(ui.data.items[0].id,'group-1');
});

test('provider uses read-only encoded list/detail queries and refuses unknown profile type',async()=>{
 const provider=new HttpProvider('/api/v1'),calls=[];provider.call=async(...args)=>{calls.push(args);return {};};
 await provider.getParticipationProfiles({kind:'students',search:'Анна + ПиБ',page:2,perPage:20});await provider.getParticipationProfile('groups','id/unsafe?',{page:3,perPage:20});
 assert.match(calls[0][0],/kind=students/);assert.match(calls[0][0],/page=2/);assert(!calls[0][0].includes('Анна +'));assert.equal(calls[0][1],undefined);
 assert.equal(calls[1][0],'/admin/analytics/profiles/groups/id%2Funsafe%3F?page=3&perPage=20');assert.equal(calls[1][1],undefined);
 assert.throws(()=>provider.getParticipationProfile('teacher','id'),/Неизвестный тип профиля/);
});
