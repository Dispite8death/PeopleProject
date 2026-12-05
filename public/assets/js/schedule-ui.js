import {esc,icon,openModal,closeModal,toast} from './ui.js';
import {formSnapshot} from './form-guard.js';

export const WEEKDAYS=['Понедельник','Вторник','Среда','Четверг','Пятница','Суббота','Воскресенье'];
const clone=value=>JSON.parse(JSON.stringify(value));
const labelType=type=>type==='numerator'?'Числитель':'Знаменатель';
const valueText=value=>value??'';
const checked=value=>value?' checked':'';
const selected=value=>value?' selected':'';
const field=(name,value,extra='')=>`<input data-schedule-field="${name}" value="${esc(value)}" ${extra}>`;
const action=(name,text,extra='',primary=false)=>{const custom=extra.match(/\bclass="([^"]*)"/)?.[1]||'';return `<button type="button" class="button ${primary?'primary':'secondary'} ${custom}" data-schedule-action="${name}" ${extra.replace(/\bclass="[^"]*"/,'')}>${text}</button>`;};
const messageList=items=>items.length?`<ul>${items.map(item=>`<li>${esc(item)}</li>`).join('')}</ul>`:'';

export function scheduleSnapshot(value){return formSnapshot([['schedule',JSON.stringify(value)]]);}
export function normalizeSchedule(source={}){
 const result={...clone(source),revision:source.revision??0,status:source.status||'draft',validFrom:source.validFrom||'2026-12-05',validTo:source.validTo||'2026-12-31',reviewNotes:[...(source.reviewNotes||[])],reviewConfirmed:Boolean(source.reviewConfirmed),datedLessons:clone(source.datedLessons||[])};
 result.days=WEEKDAYS.map((_,index)=>{
  const day=source.days?.find(item=>Number(item.weekday)===index+1);
  const sundayDefault=!day&&index===6;
  return {weekday:index+1,known:sundayDefault||Boolean(day?.known),dayOff:{numerator:sundayDefault||Boolean(day?.dayOff?.numerator),denominator:sundayDefault||Boolean(day?.dayOff?.denominator)},lessons:clone(day?.lessons||[])};
 });
 return result;
}

export function schedulePayload(schedule){
 const {revision,status,validFrom,validTo,reviewNotes,reviewConfirmed}=schedule;
 return {revision,status,validFrom,validTo,source:schedule.source||null,reviewNotes:[...reviewNotes],reviewConfirmed,
  days:schedule.days.map(day=>({weekday:day.weekday,known:day.known,dayOff:{...day.dayOff},lessons:day.lessons.filter(cell=>cell.split?(String(cell.numerator??'').trim()||String(cell.denominator??'').trim()):String(cell.subject??'').trim()).map(cell=>cell.split?{period:Number(cell.period),split:true,numerator:cell.numerator?.trim()||null,denominator:cell.denominator?.trim()||null}:{period:Number(cell.period),split:false,subject:String(cell.subject??'').trim()})})),
  datedLessons:schedule.datedLessons.map(row=>{const data={date:row.date,subject:String(row.subject??'').trim()};return row.period!==undefined&&row.period!==null&&row.period!==''?{...data,period:Number(row.period)}:{...data,startTime:row.startTime||null,endTime:row.endTime||null};}),
 };
}

/** A split cell never loses a differing half without an explicit decision. */
export function mergeScheduleCell(cell,choice,commonText=''){
 const top=String(cell.numerator??''),bottom=String(cell.denominator??'');
 if(!cell.split)return {...cell};
 if(top===bottom)return {period:cell.period,split:false,subject:top};
 if(choice==='cancel'||!choice)return null;
 if(!['numerator','denominator','common'].includes(choice))throw new Error('Неизвестный способ объединения ячейки');
 return {period:cell.period,split:false,subject:choice==='common'?commonText:choice==='numerator'?top:bottom};
}
export function changeScheduleDay(day,key,value,allowDiscard=false){
 const next=clone(day),hasText=cell=>cell.split?(String(cell.numerator??'').trim()||String(cell.denominator??'').trim()):String(cell.subject??'').trim();
 if(key==='known'){
  if(!value&&(next.lessons.some(hasText)||next.dayOff.numerator||next.dayOff.denominator)&&!allowDiscard)return null;
  next.known=value;if(!value){next.lessons=[];next.dayOff={numerator:false,denominator:false};}return next;
 }
 const types=key==='off-both'?['numerator','denominator']:[key.slice(4)];
 const conflicts=value&&next.lessons.some(cell=>types.some(type=>String((cell.split?cell[type]:cell.subject)??'').trim()));
 if(conflicts&&!allowDiscard)return null;
 if(conflicts){next.lessons=next.lessons.map(cell=>{const copy=cell.split?{...cell}:{period:cell.period,split:true,numerator:cell.subject,denominator:cell.subject};for(const type of types)copy[type]=null;return copy;}).filter(hasText);}
 for(const type of types)next.dayOff[type]=value;return next;
}

function isoDate(value){return /^\d{4}-\d{2}-\d{2}$/.test(value||'')&&!Number.isNaN(Date.parse(value))&&new Date(value+'T00:00:00Z').toISOString().slice(0,10)===value;}
const minutes=value=>/^([01]\d|2[0-3]):[0-5]\d$/.test(value||'')?Number(value.slice(0,2))*60+Number(value.slice(3)):null;
export function validateBells(bells){
 const errors=[],periods=new Set(),valid=[];
 if(!bells.length)errors.push('Добавьте хотя бы одну пару.');
 for(const [index,row] of bells.entries()){
  const n=index+1,period=Number(row.period),start=minutes(row.start),end=minutes(row.end);
  if(!Number.isInteger(period)||period<1||period>20)errors.push(`Строка ${n}: номер пары должен быть целым от 1 до 20.`);
  if(periods.has(period))errors.push(`Номер пары ${period} указан несколько раз.`);periods.add(period);
  if(start===null||end===null)errors.push(`Пара ${period||n}: укажите начало и конец в формате ЧЧ:ММ.`);
  else if(start>=end)errors.push(`Пара ${period}: конец должен быть позже начала в тот же день.`);
  else valid.push({period,start,end});
 }
 valid.sort((a,b)=>a.start-b.start);
 for(let i=1;i<valid.length;i++)if(valid[i].start<valid[i-1].end)errors.push(`Пары ${valid[i-1].period} и ${valid[i].period} пересекаются по времени.`);
 const byPeriod=[...valid].sort((a,b)=>a.period-b.period);for(let i=1;i<byPeriod.length;i++)if(byPeriod[i].start<byPeriod[i-1].start)errors.push('Время должно возрастать вместе с номером пары.');
 return [...new Set(errors)];
}
export function validateCalendar(settings){
 const errors=[];
 if(!['single','alternating'].includes(settings.weekMode))errors.push('Выберите режим недель.');
 if(!settings.timezone?.trim())errors.push('Укажите часовой пояс.');
 else try{new Intl.DateTimeFormat('ru-RU',{timeZone:settings.timezone});}catch{errors.push('Неизвестный часовой пояс. Например: Asia/Magadan.');}
 if(settings.weekMode==='alternating'){
  if(!isoDate(settings.anchorDate)||new Date(settings.anchorDate+'T00:00:00Z').getUTCDay()!==1)errors.push('Начало опорной недели должно быть действительной датой понедельника.');
  if(!['numerator','denominator'].includes(settings.anchorType))errors.push('Выберите тип опорной недели.');
 }
 return errors;
}
export function validateGroupSchedule(schedule,bells){
 const errors=[],periods=new Set(bells.map(row=>Number(row.period)));
 if(!isoDate(schedule.validFrom)||!isoDate(schedule.validTo))errors.push('Укажите действительные даты начала и окончания расписания.');
 else if(schedule.validFrom>schedule.validTo)errors.push('Окончание расписания не может быть раньше начала.');
 if(schedule.status==='published'&&!schedule.days.some(day=>day.known)&&!schedule.datedLessons.length)errors.push('Нельзя опубликовать расписание без известных дней или занятий по датам.');
 if(schedule.status==='published'&&schedule.reviewNotes.length&&!schedule.reviewConfirmed)errors.push('Проверьте замечания и подтвердите ручную проверку перед публикацией.');
 if(String(schedule.source??'').length>500)errors.push('Источник расписания должен быть не длиннее 500 символов.');
 for(const day of schedule.days){
  for(const cell of day.lessons){
   if(!periods.has(Number(cell.period)))errors.push(`${WEEKDAYS[day.weekday-1]}: для пары ${cell.period} не настроены звонки.`);
   const halves=cell.split?[cell.numerator,cell.denominator]:[cell.subject,cell.subject];
   for(const value of halves)if(String(value??'').length>500)errors.push(`${WEEKDAYS[day.weekday-1]}, пара ${cell.period}: описание длиннее 500 символов.`);
   if(!day.known&&halves.some(value=>String(value??'').trim()))errors.push(`${WEEKDAYS[day.weekday-1]}: у неизвестного дня не должно быть подтверждённых занятий.`);
   if((day.dayOff.numerator&&String(halves[0]??'').trim())||(day.dayOff.denominator&&String(halves[1]??'').trim()))errors.push(`${WEEKDAYS[day.weekday-1]}, пара ${cell.period}: выходной противоречит указанным занятиям.`);
  }
  if(!day.known&&(day.dayOff.numerator||day.dayOff.denominator))errors.push(`${WEEKDAYS[day.weekday-1]}: неизвестный день нельзя объявить выходным.`);
 }
 for(const [i,row] of schedule.datedLessons.entries()){
  if(!isoDate(row.date))errors.push(`Занятие по дате ${i+1}: укажите действительную дату.`);
  else if(row.date<schedule.validFrom||row.date>schedule.validTo)errors.push(`Занятие по дате ${i+1} выходит за срок действия расписания.`);
  if(!String(row.subject??'').trim())errors.push(`Занятие по дате ${i+1}: укажите предмет или вид аттестации.`);
  if(String(row.subject??'').length>500)errors.push(`Занятие по дате ${i+1}: описание длиннее 500 символов.`);
  if(row.period!==undefined&&row.period!==null&&row.period!==''){
   if(!periods.has(Number(row.period)))errors.push(`Занятие по дате ${i+1}: выберите существующую пару.`);
  }else if(minutes(row.startTime)===null||(!(schedule.status==='draft'&&!row.endTime)&&(minutes(row.endTime)===null||minutes(row.startTime)>=minutes(row.endTime))))errors.push(`Занятие по дате ${i+1}: укажите время начала и окончания в тот же день.`);
 }
 return [...new Set(errors)];
}
export function errorMessages(error){
 const messages=[error?.message||'Не удалось выполнить действие.'];
 const labels={validFrom:'Начало срока',validTo:'Окончание срока',anchorDate:'Опорная неделя',anchorType:'Тип недели',timezone:'Часовой пояс',weekMode:'Режим недель',bells:'Звонки',reviewConfirmed:'Ручная проверка',reviewNotes:'Замечания',source:'Источник',revision:'Версия',previewToken:'Предварительная проверка'};
 for(const [name,values] of Object.entries(error?.fields||{})){
  if(name==='groupId'&&error?.fields?.conflicts)continue;
  for(const value of Array.isArray(values)?values:[values]){
   if(name==='conflicts'&&value?.groupName){const details=Object.values(value.fields||{}).flatMap(items=>(Array.isArray(items)?items:[items]).map(item=>typeof item==='string'?item:item?.message)).filter(Boolean);messages.push(`Группа «${value.groupName}»: ${details.join(' ')||'Исправьте расписание перед изменением общих настроек.'}`);continue;}
   const text=typeof value==='string'?value:value?.message;if(text)messages.push(`${labels[name]||name}: ${text}`);
  }
 }
 return [...new Set(messages)];
}
export function importCanApply(preview,currentFingerprint,previewFingerprint){return Boolean(preview?.canApply&&preview?.previewToken&&currentFingerprint===previewFingerprint);}
export function renderAvailability(result){
 const labels={free:'Свободны',busy:'Есть занятия',unknown:'Нет надёжных данных'},groups=result.groups||[],free=groups.filter(group=>group.status==='free'&&Number(group.availableStudents)>0);
 return `<div class="schedule-availability-summary"><strong>${free.length?`Подходящих групп: ${free.length}`:'Подходящих групп не найдено'}</strong><p>В подбор попадают только группы с подтверждённым свободным временем. Проверка не создаёт заявку и не отправляет уведомления.</p></div>${['free','busy','unknown'].map(status=>{const rows=groups.filter(group=>group.status===status);return rows.length?`<details class="schedule-availability-group ${status}" ${status==='free'?'open':''}><summary>${labels[status]} · ${rows.length}</summary><ul>${rows.map(group=>`<li><strong>${esc(group.name)}</strong><span>${status==='free'?`Доступно студентов: ${esc(group.availableStudents??0)} из ${esc(group.totalStudents??0)}`:esc(group.reason||labels[status])}</span></li>`).join('')}</ul></details>`:'';}).join('')}${!groups.length?'<p class="field-note">Нет действующих групп для проверки.</p>':''}`;
}

export class ScheduleManager{
 constructor({getApi,getGroups,paint,isActive,onGroupsChanged,onUnauthorized}){
  Object.assign(this,{getApi,getGroups,paint,isActive,onGroupsChanged,onUnauthorized});
  this.tab='groups';this.groupId='';this.overview=null;this.settings=null;this.settingsBaseline=null;this.schedule=null;this.scheduleBaseline=null;this.loading=false;this.saving=false;this.errors=[];this.generation=0;
  this.importState={text:'',filename:'',validFrom:'2026-12-05',validTo:'2026-12-31',missingGroups:'error',mappings:Object.create(null),replaceExisting:false,importSettings:false,preview:null,fingerprint:null};
  if(typeof window!=='undefined')window.addEventListener('beforeunload',event=>{if(this.isActive()&&this.dirty){event.preventDefault();event.returnValue='';}});
 }
 get dirty(){return Boolean((this.schedule&&this.scheduleBaseline&&scheduleSnapshot(this.schedule)!==scheduleSnapshot(this.scheduleBaseline))||(this.settings&&this.settingsBaseline&&scheduleSnapshot(this.settings)!==scheduleSnapshot(this.settingsBaseline))||this.importState.text);}
 get groups(){return this.overview?.groups||this.getGroups();}
 repaint(){if(this.isActive())this.paint();}
 async perform(task){if(this.saving||this.loading)return;this.saving=true;this.errors=[];this.repaint();try{await task();}catch(error){if(error.code==='UNAUTHORIZED'){this.onUnauthorized?.(error);return;}this.errors=errorMessages(error);}finally{this.saving=false;this.repaint();if(this.errors.length)document.querySelector('#schedule-errors')?.focus();}}
 async load(){
  if(this.loading)return;const generation=++this.generation;this.loading=true;this.errors=[];this.repaint();
  try{
   const [overview,quota]=await Promise.all([this.getApi().getScheduleOverview(),this.getApi().getNotificationQuota?.().catch(()=>null)]);if(generation!==this.generation)return;
   this.quota=quota;
   this.overview=overview;this.settings=clone(overview.settings);this.settingsBaseline=clone(this.settings);
   if(!this.groups.some(group=>group.id===this.groupId))this.groupId=this.groups[0]?.id||'';
   this.schedule=this.groupId?normalizeSchedule(await this.getApi().getGroupSchedule(this.groupId)):null;this.scheduleBaseline=clone(this.schedule);
  }catch(error){if(error.code==='UNAUTHORIZED')this.onUnauthorized?.(error);else this.errors=errorMessages(error);}finally{if(generation===this.generation){this.loading=false;this.repaint();}}
 }
 discard(){this.schedule=clone(this.scheduleBaseline);this.settings=clone(this.settingsBaseline);this.importState={...this.importState,text:'',filename:'',preview:null,fingerprint:null,mappings:Object.create(null)};this.errors=[];}
 guard(proceed){
  if(!this.dirty){proceed();return false;}
  this.pendingLeave=proceed;
  openModal(`<h2 id="dialog-title">Перейти без сохранения?</h2><p>В расписании, настройках или импорте есть несохранённые изменения. Сохраните их перед переходом или явно отмените.</p><div class="form-footer">${action('stay','Продолжить редактирование','',true)}${action('discard-leave','Перейти без сохранения','class="danger-quiet"')}</div>`);
  return true;
 }
 render(){
  return `<div class="schedule-manager" aria-busy="${this.loading||this.saving}"><div class="page-heading"><div><div class="eyebrow">УЧЕБНОЕ ВРЕМЯ</div><h1>Расписание</h1><p>Занятость групп, звонки и календарь недель. Воскресенье по умолчанию — выходной; занятия по датам учитываются отдельно.</p></div><div class="heading-actions">${action('export',icon('file')+' Экспорт JSON',this.loading||this.saving?'disabled':'')}</div></div>
   <div class="schedule-notice">${icon('info')}<p>Импорт и правки не запускают массовую рассылку. Если после публикации запасной участник займёт доступное место, он получит уведомление. Неизвестный день или истёкший срок расписания не считаются свободным временем.</p></div>
   <div class="tabs schedule-tabs" role="group" aria-label="Настройки расписания">${[['groups','Расписания групп'],['bells','Звонки'],['calendar','Чередование недель']].map(([id,text])=>action('tab',text,`data-tab-id="${id}" aria-pressed="${this.tab===id}" class="${this.tab===id?'selected':''}"`)).join('')}</div>
   ${this.errors.length?`<div class="schedule-errors" id="schedule-errors" role="alert" tabindex="-1"><strong>Не удалось сохранить изменения</strong>${messageList(this.errors)}${action('reload','Загрузить данные заново')}</div>`:''}
   ${this.quota?this.renderQuota():''}${this.loading?'<section class="panel schedule-loading" role="status">Загружаем расписание…</section>':!this.overview?`<section class="panel schedule-loading"><p>Не удалось загрузить настройки расписания.</p>${action('reload','Повторить')}</section>`:this.tab==='bells'?this.renderBells():this.tab==='calendar'?this.renderCalendar():this.renderGroups()}
  </div>`;
 }
 renderQuota(){const q=this.quota;return `<details class="schedule-quota"><summary>Почтовые уведомления: ${esc(q.used)} из ${esc(q.limit)} за последние ${esc(q.windowHours??24)} часа</summary><p>Осталось отправок: <strong>${esc(q.remaining)}</strong>. В очереди: <strong>${esc(q.pending)}</strong>${q.deferred?`, отложено из-за лимита: <strong>${esc(q.deferred)}</strong>`:''}. Лишние письма остаются в очереди.${q.nextAvailableAt?` Ближайшее освобождение лимита: ${esc(new Intl.DateTimeFormat('ru-RU',{timeZone:'Asia/Magadan',day:'numeric',month:'short',hour:'2-digit',minute:'2-digit'}).format(new Date(q.nextAvailableAt)))}.`:''}</p></details>`;}
 renderGroups(){
  const counts=this.overview.counts||{};
  return `<div class="schedule-summary" aria-label="Состояние расписаний">${[['published','Опубликовано'],['draft','Черновиков'],['missing','Без расписания']].map(([key,text])=>`<div><strong>${esc(counts[key]??0)}</strong><span>${text}</span></div>`).join('')}</div><section class="panel schedule-selector"><label>Учебная группа<select data-schedule-field="group" ${this.saving?'disabled':''}><option value="">Выберите группу</option>${this.groups.map(group=>`<option value="${esc(group.id)}"${selected(group.id===this.groupId)}>${esc(group.name)}${group.scheduleStatus==='published'?' · опубликовано':group.hasSchedule?' · черновик':' · нет расписания'}${group.status==='draft'?' · группа-черновик':''}</option>`).join('')}</select></label><div><p>Группы создаются отдельно: сначала черновик, затем студенты и староста.</p><button type="button" class="text-button" data-page="groups">Открыть группы ${icon('arrow')}</button></div></section>
   ${this.schedule?this.renderSchedule():`<section class="panel schedule-loading"><h2>${this.groups.length?'Выберите группу':'Сначала создайте группу'}</h2><p>Расписание привязывается к существующей учебной группе.</p><button type="button" class="button secondary" data-page="groups">Перейти к группам</button></section>`}${this.renderImport()}`;
 }
 renderSchedule(){
  const s=this.schedule,settings=this.settings,alternating=settings.weekMode==='alternating';
  const periods=[...new Set([...settings.bells.map(row=>Number(row.period)),...s.days.flatMap(day=>day.lessons.map(row=>Number(row.period)))])].sort((a,b)=>a-b);
  return `<form class="panel schedule-editor" data-schedule-form="group" novalidate><div class="schedule-section-heading"><div><h2>${esc(s.groupName||this.groups.find(group=>group.id===this.groupId)?.name||'Расписание группы')}</h2><p>Версия ${esc(s.revision)} · ${s.exists===false?'расписание ещё не сохранено':s.status==='published'?'опубликовано':'черновик'}</p></div>${this.scheduleDirty()?'<span class="schedule-unsaved" role="status">Есть несохранённые изменения</span>':''}</div>
   <div class="schedule-fields"><label>Действует с${field('validFrom',s.validFrom,'type="date" required')}</label><label>Действует по, включительно${field('validTo',s.validTo,'type="date" required')}</label><label>Состояние<select data-schedule-field="status"><option value="draft"${selected(s.status==='draft')}>Черновик — не участвует в подборе</option><option value="published"${selected(s.status==='published')}>Опубликовано — для активной группы</option></select></label></div>
   ${this.groups.find(group=>group.id===this.groupId)?.status==='draft'?'<p class="notice compact">Группа пока черновая. Подбор по этому расписанию начнётся после добавления студентов, назначения старосты и активации группы.</p>':''}
   <label>Источник расписания${field('source',s.source||'','maxlength="500" placeholder="Например: PDF кафедры, страница и дата обновления"')}</label>
   <div class="schedule-legend"><span><i class="schedule-legend-known"></i>Известный день: пустая ячейка означает отсутствие пары</span><span><i class="schedule-legend-unknown"></i>Неизвестный день: свободность не подтверждена</span></div>
   ${alternating?'<p class="field-note">Над пунктиром — числитель, под пунктиром — знаменатель. Пустая половина в известный день означает отсутствие пары этой недели.</p>':'<p class="field-note">Включён режим без чередования недель. Общая ячейка действует каждую неделю.</p>'}
   <p class="schedule-scroll-hint">Таблица прокручивается вбок. Укажите, какие дни действительно проверены.</p>
   <div class="schedule-grid-scroll" tabindex="0" role="region" aria-label="Недельное расписание, прокрутка по горизонтали"><table class="schedule-grid"><thead><tr><th scope="col">Пара</th>${s.days.map(day=>`<th scope="col" class="${day.known?'':'schedule-unknown'}"><strong>${WEEKDAYS[day.weekday-1]}</strong><label class="schedule-check"><input type="checkbox" data-schedule-day="${day.weekday}" data-day-field="known"${checked(day.known)}>День известен</label><span class="schedule-day-status">${day.known?'Пусто = нет занятия':'Нет надёжных данных'}</span>${day.known?`<div class="schedule-dayoff">${(alternating?['numerator','denominator']:['both']).map(type=>`<label class="schedule-check"><input type="checkbox" data-schedule-day="${day.weekday}" data-day-field="off-${type}"${checked(type==='both'?day.dayOff.numerator&&day.dayOff.denominator:day.dayOff[type])}>${type==='both'?'Выходной':`Выходной: ${labelType(type).toLowerCase()}`}</label>`).join('')}</div>`:''}</th>`).join('')}</tr></thead><tbody>${periods.map(period=>{const bell=settings.bells.find(row=>Number(row.period)===period);return `<tr><th scope="row"><strong>${period}</strong><small>${bell?`${esc(bell.start)}<br>${esc(bell.end)}`:'Нет звонка'}</small></th>${s.days.map(day=>this.renderCell(day,period,alternating)).join('')}</tr>`;}).join('')}</tbody></table></div>
   <section class="schedule-dated"><div class="schedule-section-heading"><div><h3>Занятия и аттестации по датам</h3><p>Дополняют недельное расписание и тоже занимают время группы.</p></div>${action('dated-add',icon('plus')+' Добавить')}</div>${s.datedLessons.length?s.datedLessons.map((row,index)=>this.renderDated(row,index)).join(''):'<p class="field-note">Дополнительных занятий по датам нет.</p>'}</section>
   <section class="schedule-review"><h3>Ручная проверка</h3><label>Замечания, по одному на строку<textarea data-schedule-field="reviewNotes" rows="3" placeholder="Неоднозначности источника или что ещё нужно проверить">${esc(s.reviewNotes.join('\n'))}</textarea></label><label class="schedule-check"><input type="checkbox" data-schedule-field="reviewConfirmed"${checked(s.reviewConfirmed)}>Сверено с источником: названия группы, дни, обе недели и срок действия проверены</label><p class="field-note">При наличии замечаний публикация требует подтверждения. Любое изменение содержимого снимает это подтверждение.</p></section>
   <div class="schedule-savebar"><p>Черновик сохраняет работу, но не подтверждает свободное время студентов.</p><div>${action('group-reset','Отменить правки',!this.scheduleDirty()?'disabled':'')}<button type="submit" class="button primary" ${this.saving?'disabled':''}>${this.saving?'Сохраняем…':'Сохранить расписание'}</button></div></div></form>`;
 }
 renderCell(day,period,alternating){
  const cell=day.lessons.find(row=>Number(row.period)===period)||{period,split:false,subject:''};
  const attrs=`data-weekday="${day.weekday}" data-period="${period}"`;
  return `<td class="${day.known?'':'schedule-unknown'}"><div class="schedule-cell"><span class="schedule-cell-context">${WEEKDAYS[day.weekday-1]}, пара ${period}</span>${cell.split?`<div class="schedule-halves">${['numerator','denominator'].map(type=>`<label><span>${labelType(type)}</span><textarea data-schedule-cell="${type}" ${attrs} rows="3" maxlength="500" ${!day.known?'disabled':''} aria-label="${WEEKDAYS[day.weekday-1]}, пара ${period}, ${labelType(type).toLowerCase()}" placeholder="Нет пары">${esc(cell[type])}</textarea></label>`).join('')}</div>`:`<label class="schedule-common"><span class="sr-only">${WEEKDAYS[day.weekday-1]}, пара ${period}</span><textarea data-schedule-cell="subject" ${attrs} rows="4" maxlength="500" ${!day.known?'disabled':''} placeholder="${day.known?'Нет пары':'День не проверен'}">${esc(cell.subject)}</textarea></label>`}<button type="button" class="schedule-split-button" data-schedule-action="cell-split" ${attrs} ${!day.known||(!alternating&&!cell.split)?'disabled':''}>${cell.split?'Объединить ячейку':'Разделить: числ. / знам.'}</button></div></td>`;
 }
 renderDated(row,index){
  const periodMode=row.period!==undefined&&row.period!==null&&row.period!=='';
  const input=(key,value,type='text',extra='')=>`<input data-schedule-dated="${index}" data-dated-field="${key}" value="${esc(value)}" type="${type}" ${extra}>`;
  return `<div class="schedule-dated-row"><label>Дата${input('date',row.date,'date')}</label><label>Время<select data-schedule-dated="${index}" data-dated-field="mode"><option value="period"${selected(periodMode)}>По номеру пары</option><option value="time"${selected(!periodMode)}>Своё время</option></select></label>${periodMode?`<label>Пара<select data-schedule-dated="${index}" data-dated-field="period"><option value="">Выберите пару</option>${this.settings.bells.map(bell=>`<option value="${bell.period}"${selected(Number(row.period)===Number(bell.period))}>${bell.period} · ${esc(bell.start)}–${esc(bell.end)}</option>`).join('')}</select></label>`:`<label>Начало${input('startTime',row.startTime,'time')}</label><label>Окончание${input('endTime',row.endTime,'time')}</label>`}<label class="schedule-dated-subject">Предмет / аттестация${input('subject',row.subject,'text','maxlength="500"')}</label>${action('dated-remove','Удалить',`data-index="${index}" aria-label="Удалить занятие по дате ${index+1}"`)}</div>`;
 }
 renderBells(){
  return `<form class="panel schedule-settings" data-schedule-form="bells" novalidate><div class="schedule-section-heading"><div><h2>Звонки учебных пар</h2><p>Единая сетка времени. Время указано в ${esc(this.settings.timezone)}.</p></div>${action('bell-add',icon('plus')+' Добавить пару')}</div><div class="schedule-bells-head" aria-hidden="true"><span>Номер пары</span><span>Начало</span><span>Окончание</span><span></span></div>${this.settings.bells.map((bell,index)=>`<div class="schedule-bell-row"><label><span class="sr-only">Номер пары, строка ${index+1}</span><input type="number" min="1" max="20" step="1" value="${esc(bell.period)}" data-schedule-bell="${index}" data-bell-field="period"></label><label><span class="sr-only">Начало ${Number.isInteger(Number(bell.period))&&Number(bell.period)>0?'пары '+esc(bell.period):'пары в строке '+(index+1)}</span><input type="time" value="${esc(bell.start)}" data-schedule-bell="${index}" data-bell-field="start"></label><label><span class="sr-only">Окончание ${Number.isInteger(Number(bell.period))&&Number(bell.period)>0?'пары '+esc(bell.period):'пары в строке '+(index+1)}</span><input type="time" value="${esc(bell.end)}" data-schedule-bell="${index}" data-bell-field="end"></label>${action('bell-remove','Удалить',`data-index="${index}" aria-label="Удалить пару ${esc(bell.period)}"`)}</div>`).join('')}<p class="field-note">Пары не должны пересекаться; номер каждой пары уникален. Сервер не даст удалить звонок, на который ссылаются расписания.</p><div class="schedule-savebar"><p>Изменение времени влияет на подбор для всех групп. Массовая рассылка не запускается.</p><div>${action('settings-reset','Отменить правки')}<button class="button primary" type="submit" ${this.saving?'disabled':''}>Сохранить звонки</button></div></div></form>`;
 }
 renderCalendar(){
  const settings=this.settings,alternating=settings.weekMode==='alternating';
  return `<form class="panel schedule-settings" data-schedule-form="calendar" novalidate><div class="schedule-section-heading"><div><h2>Календарь учебных недель</h2><p>Одна опорная неделя задаёт непрерывное чередование. Отдельный календарь на каждую дату заполнять не нужно.</p></div></div><div class="schedule-fields"><label>Режим недель<select data-schedule-setting="weekMode"><option value="alternating"${selected(alternating)}>Числитель / знаменатель</option><option value="single"${selected(!alternating)}>Без чередования</option></select></label><label>Часовой пояс${field('timezone',settings.timezone,'placeholder="Asia/Magadan"')}</label></div>${alternating?`<div class="schedule-fields"><label>Понедельник опорной недели${field('anchorDate',settings.anchorDate||'','type="date" required')}</label><label>Тип опорной недели<select data-schedule-setting="anchorType"><option value="numerator"${selected(settings.anchorType==='numerator')}>Числитель</option><option value="denominator"${selected(settings.anchorType==='denominator')}>Знаменатель</option></select></label></div><div class="schedule-week-example">${this.renderWeekExample()}</div>`:'<div class="schedule-notice"><p>Все недели одинаковы. Если где-то сохранены разные половины ячеек, сервер предложит сначала объединить их вручную в расписаниях групп. Содержимое не удаляется автоматически.</p></div>'}<div class="schedule-savebar"><p>Срок действия занятий задаётся отдельно в расписании каждой группы.</p><div>${action('settings-reset','Отменить правки')}<button class="button primary" type="submit" ${this.saving?'disabled':''}>Сохранить календарь</button></div></div></form>`;
 }
 renderWeekExample(){
  if(validateCalendar(this.settings).length)return '<p>Выберите понедельник, чтобы увидеть чередование.</p>';
  const date=new Date(this.settings.anchorDate+'T00:00:00Z');return [0,1,2,3].map(index=>{const start=new Date(date.getTime()+index*7*86400000);const type=index%2?(this.settings.anchorType==='numerator'?'denominator':'numerator'):this.settings.anchorType;return `<div><span>С ${esc(new Intl.DateTimeFormat('ru-RU',{timeZone:'UTC',day:'numeric',month:'short'}).format(start))}</span><strong>${labelType(type)}</strong></div>`;}).join('');
 }
 renderImport(){
  const state=this.importState,preview=state.preview;
  return `<section class="panel schedule-import"><details ${state.text||preview?'open':''}><summary>Импорт расписаний из JSON</summary><p>Можно загрузить согласованный формат экспорта или исходные JSON расписаний СВГУ. Сначала проверьте план импорта; сохранение выполняется отдельной кнопкой.</p><label>Файл JSON<input type="file" data-schedule-import-file accept=".json,application/json" ${this.saving?'disabled':''}></label><label>Или содержимое JSON<textarea data-schedule-import="text" rows="5" spellcheck="false" placeholder='{"schemaVersion":1,…}'>${esc(state.text)}</textarea></label>${state.filename?`<p class="field-note">Файл: ${esc(state.filename)}</p>`:''}<div class="schedule-fields"><label>Действует с${field('import-validFrom',state.validFrom,'type="date"')}</label><label>Действует по, включительно${field('import-validTo',state.validTo,'type="date"')}</label><label>Если группа не найдена<select data-schedule-import="missingGroups"><option value="error"${selected(state.missingGroups==='error')}>Остановить импорт и показать ошибки</option><option value="skip"${selected(state.missingGroups==='skip')}>Пропустить отсутствующие группы</option><option value="createDrafts"${selected(state.missingGroups==='createDrafts')}>Создать группы-черновики</option></select></label></div><label class="schedule-check"><input type="checkbox" data-schedule-import="replaceExisting"${checked(state.replaceExisting)}>Разрешить замену уже сохранённых расписаний</label><label class="schedule-check"><input type="checkbox" data-schedule-import="importSettings"${checked(state.importSettings)}>Применить также звонки и календарь недель из файла экспорта</label><p class="field-note">Обычно глобальные настройки сохраняются. Включайте их импорт только для согласованного файла экспорта. Группы-черновики не активируются автоматически: позднее добавьте студентов и старосту. Подозрительные названия сопоставьте с группами явно.</p><div class="schedule-import-actions">${action('import-preview','Проверить импорт',!state.text.trim()||this.saving?'disabled':'',true)}${action('import-clear','Очистить')}</div>${preview?this.renderPreview(preview):''}</details></section>`;
 }
 renderPreview(preview){
  const labels={total:'Всего',matched:'Сопоставлено',missing:'Нет группы',createDrafts:'Новых черновиков',replace:'Замен',skip:'Пропущено',reviewRequired:'Нужна проверка'};
  const actions={createDraft:'Группа-черновик',create:'Новое расписание',replace:'Замена',skip:'Пропуск',blocked:'Требует исправления'};
  return `<div class="schedule-preview"><h3>План импорта</h3>${this.importState.fingerprint===null?'<p class="schedule-stale" role="status">Параметры изменены. Проверьте план заново перед применением.</p>':''}<div class="schedule-preview-counts">${Object.entries(labels).map(([key,label])=>`<span>${label}: <strong>${esc(preview.summary?.[key]??0)}</strong></span>`).join('')}</div>${this.renderIssues(preview.issues||[])}<div class="schedule-import-items">${(preview.items||[]).map((item,index)=>`<article><div><h4>${esc(item.sourceName)}</h4><p>${esc(actions[item.action]||item.action)}${item.requiresReview?' · только после ручной проверки':''}</p></div><label>Соответствие группе<select data-schedule-mapping="${index}"><option value="">По исходному названию</option>${this.groups.map(group=>`<option value="${esc(group.id)}"${selected((this.importState.mappings[item.sourceName]||item.groupId)===group.id)}>${esc(group.name)}</option>`).join('')}</select></label>${this.renderIssues(item.issues||[])}</article>`).join('')}</div><p class="field-note">После изменения сопоставлений нажмите «Проверить импорт» заново. Публикация с непроверенными данными запрещена.</p>${action('import-apply',this.saving?'Применяем…':'Применить этот план',!importCanApply(preview,this.importFingerprint(),this.importState.fingerprint)||this.saving?'disabled':'',true)}</div>`;
 }
 renderIssues(issues){return issues.length?`<ul class="schedule-issues">${issues.map(issue=>`<li class="${issue.severity==='error'?'error':'warning'}"><strong>${issue.severity==='error'?'Ошибка':'Проверить'}${issue.group?` · ${esc(issue.group)}`:''}:</strong> ${esc(issue.message)}${issue.path?` <small>(${esc(issue.path)})</small>`:''}</li>`).join('')}</ul>`:'';}
 scheduleDirty(){return this.schedule&&scheduleSnapshot(this.schedule)!==scheduleSnapshot(this.scheduleBaseline);}
 importFingerprint(){const {text,validFrom,validTo,missingGroups,mappings,replaceExisting,importSettings}=this.importState;return JSON.stringify({text,validFrom,validTo,missingGroups,mappings,replaceExisting,importSettings});}
 invalidatePreview(){this.importState.fingerprint=null;}
 async switchGroup(id){
  const load=async()=>{this.groupId=id;this.schedule=null;this.scheduleBaseline=null;this.errors=[];this.loading=true;this.repaint();try{this.schedule=id?normalizeSchedule(await this.getApi().getGroupSchedule(id)):null;this.scheduleBaseline=clone(this.schedule);}catch(error){if(error.code==='UNAUTHORIZED')this.onUnauthorized?.(error);else this.errors=errorMessages(error);}finally{this.loading=false;this.repaint();}};
  this.guard(()=>{this.discard();void load();});
 }
 cell(weekday,period){const day=this.schedule.days.find(row=>row.weekday===Number(weekday));let cell=day.lessons.find(row=>Number(row.period)===Number(period));if(!cell){cell={period:Number(period),split:false,subject:''};day.lessons.push(cell);}return cell;}
 changed(){this.errors=[];if(this.schedule)this.schedule.reviewConfirmed=false;}
 handleInput(event){
  const el=event.target;if(!el.closest('.schedule-manager'))return false;
  if(el.dataset.scheduleCell){this.cell(el.dataset.weekday,el.dataset.period)[el.dataset.scheduleCell]=el.value;this.changed();}
  else if(el.dataset.scheduleBell!==undefined){const bell=this.settings.bells[Number(el.dataset.scheduleBell)];bell[el.dataset.bellField]=el.dataset.bellField==='period'?Number(el.value):el.value;this.errors=[];}
  else if(el.dataset.scheduleDated!==undefined&&el.dataset.datedField!=='mode'){const row=this.schedule.datedLessons[Number(el.dataset.scheduleDated)];row[el.dataset.datedField]=el.dataset.datedField==='period'?Number(el.value):el.value;this.changed();}
  else if(el.dataset.scheduleImport){const key=el.dataset.scheduleImport;this.importState[key]=['replaceExisting','importSettings'].includes(key)?el.checked:el.value;this.invalidatePreview();this.errors=[];}
  else if(el.dataset.scheduleField){
   const key=el.dataset.scheduleField;
   if(key==='group')return false;
   if(key.startsWith('import-')){this.importState[key.slice(7)]=el.value;this.invalidatePreview();}
   else if(['timezone','anchorDate'].includes(key)){this.settings[key]=el.value;this.errors=[];}
   else {this.schedule[key]=key==='reviewNotes'?el.value.split('\n').filter(line=>line.trim()):key==='reviewConfirmed'?el.checked:el.value;if(key!=='reviewConfirmed')this.changed();}
  }else return false;
  this.updateDirtyIndicator();return true;
 }
 updateDirtyIndicator(){
  const root=document.querySelector('.schedule-editor .schedule-section-heading');
  if(root){let marker=root.querySelector('.schedule-unsaved');if(this.scheduleDirty()&&!marker){marker=document.createElement('span');marker.className='schedule-unsaved';marker.setAttribute('role','status');marker.textContent='Есть несохранённые изменения';root.append(marker);}else if(!this.scheduleDirty())marker?.remove();}
  const reset=document.querySelector('[data-schedule-action="group-reset"]');if(reset)reset.disabled=!this.scheduleDirty();
  const apply=document.querySelector('[data-schedule-action="import-apply"]');if(apply)apply.disabled=!importCanApply(this.importState.preview,this.importFingerprint(),this.importState.fingerprint)||this.saving;
  const preview=document.querySelector('[data-schedule-action="import-preview"]');if(preview)preview.disabled=!this.importState.text.trim()||this.saving;
  const reviewed=document.querySelector('[data-schedule-field="reviewConfirmed"]');if(reviewed)reviewed.checked=this.schedule.reviewConfirmed;
 }
 handleChange(event){
  const el=event.target;if(!el.closest('.schedule-manager'))return false;
  if(el.dataset.scheduleField==='group'){const id=el.value;el.value=this.groupId;void this.switchGroup(id);return true;}
  if(el.dataset.scheduleDay){const index=Number(el.dataset.scheduleDay)-1,day=this.schedule.days[index],key=el.dataset.dayField,value=el.checked,next=changeScheduleDay(day,key,value);if(next){this.schedule.days[index]=next;this.changed();this.repaint();}else{el.checked=!value;this.pendingDayChange=()=>{this.schedule.days[index]=changeScheduleDay(day,key,value,true);this.changed();this.repaint();};openModal(`<h2 id="dialog-title">В этот день уже указаны занятия</h2><p>${WEEKDAYS[index]}. ${key==='known'?'Чтобы пометить день неизвестным, нужно удалить его подтверждённые занятия и отметки выходного.':'Выходной противоречит указанным занятиям. Можно удалить занятия только выбранной недели, сохранив вторую половину.'}</p><div class="form-footer">${action('stay','Сохранить занятия','',true)}${action('day-clear-confirm','Очистить и применить','class="danger-quiet"')}</div>`);}return true;}
  if(el.dataset.scheduleSetting){this.settings[el.dataset.scheduleSetting]=el.value;this.errors=[];this.repaint();return true;}
  if(el.dataset.datedField==='mode'){const row=this.schedule.datedLessons[Number(el.dataset.scheduleDated)];if(el.value==='period'){delete row.startTime;delete row.endTime;row.period=this.settings.bells[0]?.period||1;}else{delete row.period;row.startTime='';row.endTime='';}this.changed();this.repaint();return true;}
  if(el.hasAttribute('data-schedule-import-file')){const file=el.files?.[0];if(!file)return true;void this.perform(async()=>{if(file.size>700000)throw new Error('Файл больше 700 КБ. Разделите импорт на несколько файлов.');const text=await file.text();JSON.parse(text);this.importState.text=text;this.importState.filename=file.name;this.importState.preview=null;this.invalidatePreview();});return true;}
  if(el.dataset.scheduleMapping!==undefined){const item=this.importState.preview.items[Number(el.dataset.scheduleMapping)];if(el.value)this.importState.mappings[item.sourceName]=el.value;else delete this.importState.mappings[item.sourceName];this.invalidatePreview();this.repaint();return true;}
  const handled=this.handleInput(event);if(handled&&(el.tagName==='SELECT'||el.type==='checkbox'))this.repaint();return handled;
 }
 handleClick(event,el){
  const name=el.dataset.scheduleAction;if(!name)return false;event.preventDefault();
  if(name==='stay'){this.pendingLeave=null;this.pendingDayChange=null;closeModal();return true;}
  if(name==='day-clear-confirm'){const proceed=this.pendingDayChange;this.pendingDayChange=null;closeModal();proceed?.();return true;}
  if(name==='discard-leave'){const proceed=this.pendingLeave;this.pendingLeave=null;this.discard();closeModal();proceed?.();return true;}
  if(name==='merge-cell'){const cell=this.cell(el.dataset.weekday,el.dataset.period),merged=mergeScheduleCell(cell,el.dataset.choice,document.querySelector('#schedule-common-text')?.value||'');if(merged){Object.keys(cell).forEach(key=>delete cell[key]);Object.assign(cell,merged);this.changed();closeModal();this.repaint();}return true;}
  if(this.saving||this.loading)return true;
  if(name==='tab'){const tab=el.dataset.tabId;if(tab!==this.tab)this.guard(()=>{this.discard();this.tab=tab;this.repaint();});return true;}
  if(name==='reload'){this.guard(()=>{this.discard();void this.load();});return true;}
  if(name==='group-reset'){this.schedule=clone(this.scheduleBaseline);this.errors=[];this.repaint();return true;}
  if(name==='settings-reset'){this.settings=clone(this.settingsBaseline);this.errors=[];this.repaint();return true;}
  if(name==='bell-add'){const next=Math.max(0,...this.settings.bells.map(row=>Number(row.period)||0))+1;this.settings.bells.push({period:next,start:'',end:''});this.repaint();return true;}
  if(name==='bell-remove'){this.settings.bells.splice(Number(el.dataset.index),1);this.repaint();return true;}
  if(name==='dated-add'){this.schedule.datedLessons.push({date:this.schedule.validFrom,period:this.settings.bells[0]?.period||1,subject:''});this.changed();this.repaint();return true;}
  if(name==='dated-remove'){this.schedule.datedLessons.splice(Number(el.dataset.index),1);this.changed();this.repaint();return true;}
  if(name==='cell-split'){
   const cell=this.cell(el.dataset.weekday,el.dataset.period);
   if(!cell.split){const text=cell.subject;delete cell.subject;Object.assign(cell,{split:true,numerator:text||null,denominator:text||null});this.changed();this.repaint();}
   else {const merged=mergeScheduleCell(cell);if(merged){Object.keys(cell).forEach(key=>delete cell[key]);Object.assign(cell,merged);this.changed();this.repaint();}else this.mergePrompt(cell,el.dataset.weekday,el.dataset.period);}
   return true;
  }
  if(name==='export'){void this.perform(async()=>{const document=await this.getApi().exportSchedules();this.download(document);toast('Экспорт JSON подготовлен');});return true;}
  if(name==='import-clear'){this.importState.text='';this.importState.filename='';this.importState.preview=null;this.importState.mappings=Object.create(null);this.invalidatePreview();this.errors=[];this.repaint();return true;}
  if(name==='import-preview'){void this.perform(async()=>{const payload=this.importPayload();const fingerprint=this.importFingerprint();this.importState.preview=await this.getApi().previewScheduleImport(payload);this.importState.fingerprint=fingerprint;});return true;}
  if(name==='import-apply'){
   if(!importCanApply(this.importState.preview,this.importFingerprint(),this.importState.fingerprint))return true;
   void this.perform(async()=>{await this.getApi().applyScheduleImport({...this.importPayload(),previewToken:this.importState.preview.previewToken});this.importState.text='';this.importState.filename='';this.importState.preview=null;this.importState.mappings=Object.create(null);this.invalidatePreview();await this.onGroupsChanged?.();await this.load();toast('Импорт применён. Проверьте черновики и замечания перед публикацией.');});return true;
  }
  return true;
 }
 mergePrompt(cell,weekday,period){
  const attr=`data-weekday="${weekday}" data-period="${period}"`;
  openModal(`<h2 id="dialog-title">Как объединить половины?</h2><p>${WEEKDAYS[Number(weekday)-1]}, пара ${esc(period)}. Половины отличаются: выберите, какое содержимое действует каждую неделю. Скрытого удаления данных не будет.</p><div class="schedule-merge-options">${['numerator','denominator'].map(type=>`<div><strong>${labelType(type)}</strong><p>${esc(cell[type]||'Нет пары')}</p>${action('merge-cell',`Оставить ${labelType(type).toLowerCase()}`,`${attr} data-choice="${type}"`)}</div>`).join('')}</div><label>Или введите общий текст<textarea id="schedule-common-text" rows="3" maxlength="500"></textarea></label><div class="form-footer">${action('stay','Отмена')}${action('merge-cell','Использовать общий текст',`${attr} data-choice="common"`,true)}</div>`);
 }
 importPayload(){const state=this.importState;if(new TextEncoder().encode(state.text).length>700000)throw new Error('JSON больше 700 КБ. Разделите импорт на несколько файлов.');let document;try{document=JSON.parse(state.text);}catch{throw new Error('Некорректный JSON. Проверьте кавычки, запятые и скобки.');}if(!document||typeof document!=='object'||Array.isArray(document))throw new Error('В корне JSON должен быть объект расписания.');if(!isoDate(state.validFrom)||!isoDate(state.validTo)||state.validFrom>state.validTo)throw new Error('Укажите действительный срок импортируемого расписания.');return {document,validFrom:state.validFrom,validTo:state.validTo,missingGroups:state.missingGroups,mappings:{...state.mappings},replaceExisting:state.replaceExisting,importSettings:state.importSettings};}
 handleSubmit(event){
  const form=event.target;if(!form.dataset.scheduleForm)return false;event.preventDefault();if(this.saving||this.loading)return true;
  void this.perform(async()=>{
   const group=form.dataset.scheduleForm==='group',errors=group?validateGroupSchedule(this.schedule,this.settings.bells):[...validateBells(this.settings.bells),...validateCalendar(this.settings)];
   if(errors.length){this.errors=errors;return;}
   if(group){const saved=await this.getApi().saveGroupSchedule(this.groupId,schedulePayload(this.schedule));this.schedule=normalizeSchedule(saved);this.scheduleBaseline=clone(this.schedule);this.overview=await this.getApi().getScheduleOverview();toast('Расписание сохранено');}
   else {const settings=clone(this.settings);settings.bells=settings.bells.map(row=>({...row,period:Number(row.period)}));if(settings.weekMode==='single'){settings.anchorDate=null;settings.anchorType=null;}this.settings=await this.getApi().saveScheduleSettings(settings);this.settingsBaseline=clone(this.settings);this.overview.settings=clone(this.settings);toast('Настройки расписания сохранены');}
  });return true;
 }
 download(value){const url=URL.createObjectURL(new Blob([JSON.stringify(value,null,2)+'\n'],{type:'application/json;charset=utf-8'}));const link=document.createElement('a');link.href=url;link.download='pokémon-schedules.json';document.body.append(link);link.click();link.remove();setTimeout(()=>URL.revokeObjectURL(url),1000);}
}
