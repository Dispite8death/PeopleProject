import test from 'node:test';
import assert from 'node:assert/strict';
import {ScheduleManager,normalizeSchedule,schedulePayload,mergeScheduleCell,changeScheduleDay,validateBells,validateCalendar,validateGroupSchedule,importCanApply,renderAvailability,errorMessages} from '../public/assets/js/schedule-ui.js';
import {HttpProvider} from '../public/assets/js/http-provider.js';

const bells=[{period:1,start:'08:30',end:'10:00'},{period:2,start:'10:10',end:'11:40'}];
const settings={revision:2,timezone:'Asia/Magadan',weekMode:'alternating',anchorDate:'2026-08-31',anchorType:'numerator',bells};
const example=()=>normalizeSchedule({groupId:'group-1',groupName:'ПиБ-51',revision:1,status:'draft',validFrom:'2026-12-05',validTo:'2026-12-31',days:[{weekday:1,known:true,dayOff:{numerator:false,denominator:false},lessons:[{period:1,split:true,numerator:'Математика',denominator:null}]}],reviewNotes:[]});
const manager=()=>new ScheduleManager({getApi:()=>({}),getGroups:()=>[{id:'group-1',name:'ПиБ-51'}],isActive:()=>false,paint:()=>{}});

test('different split halves require an explicit merge choice and never mutate the source',()=>{
 const cell={period:2,split:true,numerator:'Лекция',denominator:'Практика'};
 assert.equal(mergeScheduleCell(cell),null);
 assert.equal(mergeScheduleCell(cell,'cancel'),null);
 assert.deepEqual(mergeScheduleCell(cell,'numerator'),{period:2,split:false,subject:'Лекция'});
 assert.deepEqual(mergeScheduleCell(cell,'denominator'),{period:2,split:false,subject:'Практика'});
 assert.deepEqual(mergeScheduleCell(cell,'common','Общая пара'),{period:2,split:false,subject:'Общая пара'});
 assert.equal(cell.denominator,'Практика');
 assert.deepEqual(mergeScheduleCell({...cell,denominator:'Лекция'}),{period:2,split:false,subject:'Лекция'});
});

test('marking a day unknown or a week off cannot silently destroy lessons',()=>{
 const day={weekday:1,known:true,dayOff:{numerator:false,denominator:false},lessons:[{period:1,split:false,subject:'Общая пара'}]};
 assert.equal(changeScheduleDay(day,'known',false),null);
 assert.equal(changeScheduleDay(day,'off-numerator',true),null);
 const oneWeek=changeScheduleDay(day,'off-numerator',true,true);
 assert.deepEqual(oneWeek.lessons,[{period:1,split:true,numerator:null,denominator:'Общая пара'}]);
 assert.deepEqual(oneWeek.dayOff,{numerator:true,denominator:false});
 assert.equal(day.lessons[0].subject,'Общая пара');
 const unknown=changeScheduleDay(day,'known',false,true);
 assert.equal(unknown.known,false);assert.deepEqual(unknown.lessons,[]);
 assert.deepEqual(changeScheduleDay(day,'off-both',true,true).lessons,[]);
});

test('normalization defaults Sunday off and keeps other missing days unknown',()=>{
 const schedule=example();
 assert.equal(schedule.days.length,7);assert.equal(schedule.days[6].known,true);assert.deepEqual(schedule.days[6].dayOff,{numerator:true,denominator:true});assert.equal(schedule.days[5].known,false);
 assert.equal(schedule.days[0].lessons[0].denominator,null);
 schedule.days[0].lessons.push({period:2,split:true,numerator:' ',denominator:null});
 schedule.updatedAt='not editable';schedule.exists=true; schedule.source='PDF кафедры';
 const payload=schedulePayload(schedule);
 assert.equal(payload.groupId,undefined);assert.equal(payload.groupName,undefined);assert.equal(payload.updatedAt,undefined);assert.equal(payload.exists,undefined);
 assert.equal(payload.revision,1);assert.equal(payload.source,'PDF кафедры');
 assert.deepEqual(payload.days[0].lessons,[{period:1,split:true,numerator:'Математика',denominator:null}]);
 assert.equal(payload.days[6].known,true);
});

test('bell validation rejects duplicate numbers, bad clocks, overlap and inverted period order',()=>{
 assert.deepEqual(validateBells(bells),[]);
 assert.deepEqual(validateBells([{period:1,start:'08:30',end:'10:00'},{period:2,start:'10:00',end:'11:00'}]),[]);
 const errors=validateBells([{period:1,start:'09:00',end:'10:00'},{period:1,start:'09:30',end:'10:30'},{period:3,start:'25:00',end:'26:00'}]);
 assert(errors.some(message=>message.includes('несколько раз')));assert(errors.some(message=>message.includes('пересекаются')));assert(errors.some(message=>message.includes('ЧЧ:ММ')));
 assert(validateBells([{period:2,start:'08:00',end:'09:00'},{period:1,start:'10:00',end:'11:00'}]).some(message=>message.includes('возрастать')));
 assert(validateBells([{period:1,start:'23:00',end:'01:00'}]).some(message=>message.includes('позже начала')));
 assert(validateBells([]).length);
});

test('alternation calendar validates Monday and actual dates; single mode does not require an anchor',()=>{
 assert.deepEqual(validateCalendar(settings),[]);
 assert(validateCalendar({...settings,anchorDate:'2026-09-01'}).some(message=>message.includes('понедельника')));
 assert(validateCalendar({...settings,anchorDate:'2026-02-30'}).length);
 assert(validateCalendar({...settings,timezone:'Invented/Timezone'}).some(message=>message.includes('пояс')));
 assert.deepEqual(validateCalendar({...settings,weekMode:'single',anchorDate:null,anchorType:null}),[]);
});

test('group validation gathers errors, and incomplete attestation time is draft-only',()=>{
 const schedule=example();assert.deepEqual(validateGroupSchedule(schedule,bells),[]);
 schedule.datedLessons=[{date:'2026-12-10',startTime:'11:50',endTime:null,subject:'Экзамен'}];
 assert.deepEqual(validateGroupSchedule(schedule,bells),[]);
 schedule.status='published';assert(validateGroupSchedule(schedule,bells).some(message=>message.includes('окончания')));
 schedule.datedLessons=[];schedule.reviewNotes=['Проверить название'];
 assert(validateGroupSchedule(schedule,bells).some(message=>message.includes('подтвердите')));
 schedule.reviewConfirmed=true;assert.deepEqual(validateGroupSchedule(schedule,bells),[]);
 schedule.validTo='2026-12-01';schedule.days[0].dayOff.numerator=true;schedule.source='x'.repeat(501);
 const errors=validateGroupSchedule(schedule,bells);
 assert(errors.some(message=>message.includes('раньше начала')));assert(errors.some(message=>message.includes('выходной')));assert(errors.some(message=>message.includes('Источник')));
});

test('import apply requires an applicable preview token and exactly unchanged parameters',()=>{
 const preview={canApply:true,previewToken:'preview-1'};
 assert.equal(importCanApply(preview,'A','A'),true);
 assert.equal(importCanApply(preview,'B','A'),false);
 assert.equal(importCanApply({...preview,canApply:false},'A','A'),false);
 assert.equal(importCanApply({canApply:true},'A','A'),false);
 const ui=manager();ui.importState.text='{"groups":[]}';
 const before=ui.importFingerprint();ui.importState.mappings['ПиБ-51']='group-1';assert.notEqual(ui.importFingerprint(),before);
 const mapped=ui.importFingerprint();ui.importState.importSettings=true;assert.notEqual(ui.importFingerprint(),mapped);
 assert.throws(()=>{ui.importState.text='broken';ui.importPayload();},/Некорректный JSON/);
});

test('editor and preview render untrusted data as text and show review/unknown states',()=>{
 const ui=manager(),attack='<img src=x onerror="alert(1)">';
 ui.overview={settings,groups:[{id:'group-1',name:attack,status:'draft'}],counts:{published:0,draft:1,missing:0}};ui.settings=settings;ui.settingsBaseline=structuredClone(settings);ui.groupId='group-1';ui.schedule=example();ui.schedule.groupName=attack;ui.schedule.source=attack;ui.schedule.reviewNotes=[attack];ui.scheduleBaseline=structuredClone(ui.schedule);
 ui.importState.text='{}';ui.importState.preview={canApply:false,items:[{sourceName:attack,action:'blocked'}],issues:[{severity:'error',message:attack,group:attack}],summary:{}};
 const html=ui.render();assert(!html.includes('<img'));assert(html.includes('&lt;img'));assert(html.includes('День известен'));assert(html.includes('Нет надёжных данных'));assert(html.includes('Черновик'));assert.match(html,/data-schedule-action="import-apply"[^>]*\bdisabled/);
 assert(!html.includes('class="button secondary" data-schedule-action="tab" data-tab-id="groups" aria-pressed="true" class='));
});

test('availability separates busy and unknown, escapes labels and preserves conservative explanation',()=>{
 const html=renderAvailability({groups:[{name:'ПиБ-51',status:'free',availableStudents:12,totalStudents:18},{name:'<script>bad</script>',status:'busy',reason:'Идёт пара'},{name:'ПС-31',status:'unknown',reason:'Нет расписания'}]});
 assert(html.includes('Подходящих групп: 1'));assert(html.includes('Доступно студентов: 12 из 18'));assert(html.includes('Нет надёжных данных'));assert(html.includes('подтверждённым свободным временем'));assert(!html.includes('<script>'));assert(html.includes('&lt;script&gt;'));
 assert.deepEqual(errorMessages({message:'Ошибка',fields:{title:['Неверное значение',{message:'Слишком длинно'}]}}),['Ошибка','title: Неверное значение','title: Слишком длинно']);
});

test('provider uses PATCH saves, encodes identity and does not create idempotency for previews',async()=>{
 const provider=new HttpProvider('/api/v1'),calls=[];provider.call=async(...args)=>{calls.push(args);return {};};
 await provider.saveGroupSchedule('group/with?separator',{revision:1});await provider.saveScheduleSettings(settings);await provider.previewScheduleImport({document:{}});await provider.applyScheduleImport({previewToken:'x'});await provider.getRequestAvailability({startsAt:'start',endsAt:'end'});
 assert.equal(calls[0][0],'/admin/schedules/groups/group%2Fwith%3Fseparator');assert.equal(calls[0][1],'PATCH');assert.equal(calls[1][1],'PATCH');assert.deepEqual(calls[2][3],{idempotent:false});assert.equal(calls[3][3],undefined);assert.deepEqual(calls[4][3],{idempotent:false});
});

test('overview load leaves untouched editor clean and detects meaningful local changes',async()=>{
 const ui=manager();ui.getApi=()=>({getScheduleOverview:async()=>({settings,groups:[{id:'group-1',name:'ПиБ-51'}],counts:{}}),getGroupSchedule:async()=>example()});
 await ui.load();assert.equal(ui.dirty,false);ui.schedule.days[0].lessons[0].numerator='Новое название';assert.equal(ui.dirty,true);ui.discard();assert.equal(ui.dirty,false);assert.equal(ui.schedule.days[0].lessons[0].numerator,'Математика');
});

test('bell accessible labels use actual period numbers when the sequence has gaps',()=>{
 const ui=manager();ui.settings={...settings,bells:[...bells,{period:4,start:'13:50',end:'15:20'}]};
 const html=ui.renderBells();assert(html.includes('Начало пары 4'));assert(html.includes('Окончание пары 4'));assert(!html.includes('Начало пары 3'));
});

test('a class-free group without available students is not counted as eligible',()=>{
 const html=renderAvailability({groups:[{name:'Empty',status:'free',availableStudents:0,totalStudents:2}]});
 assert(html.includes('Подходящих групп не найдено'));assert(!html.includes('Подходящих групп: 1'));
});


test('an explicitly unknown Sunday overrides the default day off',()=>{
 const result=normalizeSchedule({days:[{weekday:7,known:false,dayOff:{numerator:false,denominator:false},lessons:[]}]});
 assert.equal(result.days[6].known,false);assert.deepEqual(result.days[6].dayOff,{numerator:false,denominator:false});
});
