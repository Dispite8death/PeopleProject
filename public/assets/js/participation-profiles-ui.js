import {esc,icon,initials} from './ui.js';

const count=value=>Number.isInteger(value)&&value>=0?value:0;
const kinds=new Set(['students','groups']);
const action=(name,label,extra='',primary=false)=>`<button type="button" class="button ${primary?'primary':'secondary'}" data-participation-action="${name}" ${extra}>${label}</button>`;
const plural=kind=>kind==='groups'?'групп':'студентов';
const recordDate=value=>{if(!value||!Number.isFinite(Date.parse(value)))return 'Дата не указана';return new Intl.DateTimeFormat('ru-RU',{timeZone:'Asia/Magadan',day:'numeric',month:'long',year:'numeric',hour:'2-digit',minute:'2-digit'}).format(new Date(value));};
export const PROFILE_RESPONSES={accepted:'Подтверждено участие',declined:'Отказ',withdrawn:'Участие отменено',pending:'Нет ответа',reserved:'Остался в резерве'};
const decisions={approved:'Рассылка разрешена',rejected:'Рассылка отклонена',pending:'Решение не принято'};

export function renderParticipationCounts(summary={},compact=false){
 const total=count(summary.total),withdrawn=count(summary.withdrawn);
 const states=[['accepted','Согласия'],['declined','Отказы'],['pending','Без ответа'],['reserved','Резерв']];
 return `<div class="participation-counts ${compact?'compact':''}" aria-label="Ответы студентов">${states.map(([key,label])=>`<div class="participation-count ${key}"><span>${label}</span><strong>${count(summary[key])}</strong>${key==='declined'?`<small>из них отменили участие: ${withdrawn}</small>`:''}</div>`).join('')}</div>${compact?'':`<p class="participation-count-note">Всего приглашений на завершённые заявки: <strong>${total}</strong>. Резерв учитывается отдельно от согласий и отсутствия ответа.</p>`}`;
}
export function renderParticipationDecisions(summary={},compact=false){
 return `<div class="participation-decisions ${compact?'compact':''}" aria-label="Решения представителей групп">${[['approved','Разрешено'],['rejected','Отклонено'],['pending','Без решения']].map(([key,label])=>`<div class="${key}"><span>${label}</span><strong>${count(summary[key])}</strong></div>`).join('')}</div>`;
}
export function renderParticipationCard(item,kind){
 const group=kind==='groups',summary=item.summary||{},name=String(item.name||'Без имени');
 return `<article class="participation-profile-card"><div class="participation-card-person"><span class="participation-avatar" aria-hidden="true">${group?icon('book'):esc(initials(name))}</span><div><h2><button type="button" data-participation-action="open" data-kind="${kind}" data-id="${esc(item.id)}">${esc(name)}</button></h2><p>${group?esc(item.faculty||'Учебная группа'):esc(item.currentGroup?.name||'Текущая группа не указана')}</p></div>${group&&item.status==='draft'?'<span class="participation-status">Группа-черновик</span>':!group&&item.active===false?'<span class="participation-status">Учётная запись выключена</span>':''}</div>${group?`<p class="participation-card-label">Ответы студентов · ${count(summary.students?.total)} приглашений</p>${renderParticipationCounts(summary.students,true)}<p class="participation-card-label">Решения представителя · ${count(summary.decisions?.total)} заявок</p>${renderParticipationDecisions(summary.decisions,true)}`:`${renderParticipationCounts(summary,true)}<p class="participation-card-total">${count(summary.total)} приглашений на завершённые заявки</p>`}<div class="participation-card-footer">${action('open','Открыть профиль '+icon('arrow'),`data-kind="${kind}" data-id="${esc(item.id)}"`)}</div></article>`;
}
export function renderParticipationEvent(event,kind){
 const student=kind==='students',response=PROFILE_RESPONSES[event.response]||'Неизвестный ответ',decision=event.decision===null?'Нет сохранённого согласования':decisions[event.decision]||'Неизвестное решение';
 return `<article class="participation-event"><div class="participation-event-top"><span class="participation-completed">${icon('check')} Завершено</span><span>${event.type==='help'?'Помощь':'Мероприятие'}</span></div><h3><button type="button" data-participation-action="request" data-id="${esc(event.requestId)}">${esc(event.title||'Без названия')}</button></h3><p class="participation-event-date">${icon('calendar')}${esc(recordDate(event.startsAt))} · Магадан</p>${student?`<div class="participation-event-bottom"><span class="participation-response ${esc(event.response)}">${esc(response)}</span>${event.group?.id?`<button type="button" class="text-button" data-participation-action="open" data-kind="groups" data-id="${esc(event.group.id)}">${esc(event.group.name||'Группа на момент приглашения')}</button>`:'<span>Группа на момент приглашения не указана</span>'}</div>`:`<div class="participation-group-decision"><strong>${esc(decision)}</strong><span>${event.decidedBy?.name?esc(event.decidedBy.name)+(event.decidedBy.role==='curator'?' · куратор':event.decidedBy.role==='leader'?' · староста':''):'Ответственное лицо не указано'}</span></div>${renderParticipationCounts(event.students,true)}`}<div class="participation-event-link">${action('request','Отчёт мероприятия '+icon('arrow'),`data-id="${esc(event.requestId)}"`)}</div></article>`;
}
function errors(error){const messages=[error?.message||'Не удалось загрузить профили.'];for(const value of Object.values(error?.fields||{}))for(const part of Array.isArray(value)?value:[value]){const text=typeof part==='string'?part:part?.message;if(text)messages.push(text);}return [...new Set(messages)];}

export class ParticipationProfilesManager{
 constructor({getApi,paint,isActive,onUnauthorized,onOpenRequest}){
  Object.assign(this,{getApi,paint,isActive,onUnauthorized,onOpenRequest});
  this.filters={kind:'students',search:'',page:1,perPage:20};this.data=null;this.detail=null;this.detailId=null;this.detailKind=null;this.detailPage=1;this.loading=false;this.errors=[];this.sequence=0;
 }
 repaint(){if(this.isActive())this.paint();}
 async load(filters=this.filters){
  const next={...this.filters,...filters,perPage:20};if(!kinds.has(next.kind))return;
  const sequence=++this.sequence;this.filters=next;this.detailId=null;this.detailKind=null;this.detail=null;this.loading=true;this.errors=[];this.repaint();
  try{
   const data=await this.getApi().getParticipationProfiles(next);if(sequence!==this.sequence)return;
   this.data=data;const lastPage=Math.max(1,count(data.pagination?.pages));
   if(count(data.pagination?.page)>lastPage){this.loading=false;await this.load({...next,page:lastPage});return;}
  }catch(error){if(sequence!==this.sequence)return;if(error.code==='UNAUTHORIZED')this.onUnauthorized?.(error);else this.errors=errors(error);}
  finally{if(sequence===this.sequence){this.loading=false;this.repaint();}}
 }
 async open(kind,id,page=1){
  if(!kinds.has(kind)||!id)return;const sequence=++this.sequence;this.detailKind=kind;this.detailId=id;this.detailPage=page;this.detail=null;this.loading=true;this.errors=[];this.repaint();
  try{
   const detail=await this.getApi().getParticipationProfile(kind,id,{page,perPage:20});if(sequence!==this.sequence)return;
   this.detail=detail;const lastPage=Math.max(1,count(detail.pagination?.pages));
   if(count(detail.pagination?.page)>lastPage){this.loading=false;await this.open(kind,id,lastPage);return;}
  }catch(error){if(sequence!==this.sequence)return;if(error.code==='UNAUTHORIZED')this.onUnauthorized?.(error);else this.errors=errors(error);}
  finally{if(sequence===this.sequence){this.loading=false;this.repaint();}}
 }
 async refresh(){return this.detailId?this.open(this.detailKind,this.detailId,this.detailPage):this.load();}
 back(){this.sequence++;this.detail=null;this.detailId=null;this.detailKind=null;this.loading=false;this.errors=[];this.repaint();if(!this.data)void this.load();}
 render(){
  const inDetail=Boolean(this.detailId),kind=inDetail?this.detailKind:this.filters.kind;
  const heading=`<div class="page-heading"><div><div class="eyebrow">ОТЧЁТЫ ОБ УЧАСТИИ</div><h1>Профили студентов и групп</h1><p>История решений по завершённым мероприятиям. Действующие и отменённые заявки не участвуют в расчёте.</p></div><div class="heading-actions">${action('refresh','Обновить',this.loading?'disabled':'')}</div></div>`;
  const scope=`<div class="participation-scope">${icon('info')}<p><strong>Только статус «Завершено».</strong> Согласие означает подтверждение участия, а не подтверждённое посещение. Отказы могут включать автоматические из-за пересечения мероприятий. Резерв и отсутствие ответа показаны отдельно.</p></div>`;
  const tabs=`<div class="tabs participation-tabs" role="group" aria-label="Тип профилей">${[['students','Студенты'],['groups','Группы']].map(([id,label])=>`<button type="button" data-participation-action="kind" data-kind="${id}" class="${kind===id?'selected':''}" aria-pressed="${kind===id}">${label}</button>`).join('')}</div>`;
  const error=this.errors.length?`<section class="participation-error" role="alert"><h2>Не удалось загрузить отчёт</h2><ul>${this.errors.map(message=>`<li>${esc(message)}</li>`).join('')}</ul>${action('refresh','Повторить загрузку')}</section>`:'';
  const loader=this.loading?'<div class="participation-loading" role="status" aria-live="polite">Загружаем историю завершённых мероприятий…</div>':'';
  return `<div class="participation-profiles" aria-busy="${this.loading}">${heading}${scope}${tabs}${inDetail?action('back','← К списку '+plural(this.filters.kind)):this.renderFilters()}${error}${loader}${!this.loading&&!this.errors.length?(inDetail?this.renderDetail():this.renderList()):''}</div>`;
 }
 renderFilters(){return `<form class="panel participation-filters" data-participation-form="search"><label>Найти ${plural(this.filters.kind)}<input type="search" name="search" maxlength="200" value="${esc(this.filters.search)}" placeholder="${this.filters.kind==='students'?'Имя студента или текущая группа':'Название группы или институт'}"></label><button type="submit" class="button primary" ${this.loading?'disabled':''}>Найти</button>${action('reset','Сбросить',this.loading?'disabled':'')}</form>`;}
 renderList(){
  if(!this.data)return '';
  const pagination=this.data.pagination||{},items=this.data.items||[];
  return `<section aria-label="Профили ${plural(this.filters.kind)}"><div class="participation-section-heading"><h2>${this.filters.kind==='students'?'Студенты':'Учебные группы'}</h2><span>Найдено: <strong>${count(pagination.total)}</strong></span></div><div class="participation-profile-grid">${items.map(item=>renderParticipationCard(item,this.filters.kind)).join('')}</div>${!items.length?'<div class="participation-empty"><h3>Профилей по этому поиску нет</h3><p>Измените запрос или сбросьте поиск. У существующего профиля история может быть пока пустой.</p></div>':''}${this.pagination(pagination,false)}</section>`;
 }
 renderDetail(){
  const data=this.detail;if(!data)return '';
  const group=this.detailKind==='groups',subject=group?data.group:data.student,summary=data.summary||{},events=data.events||[],pagination=data.pagination||{};
  if(!subject)return '<p class="participation-empty">Профиль не найден.</p>';
  const metadata=group?`${esc(subject.faculty||'Учебная группа')}${subject.status==='draft'?' · группа-черновик':''}`:`${subject.currentGroup?.id?`Текущая группа: <button type="button" class="text-button" data-participation-action="open" data-kind="groups" data-id="${esc(subject.currentGroup.id)}">${esc(subject.currentGroup.name)}</button>`:'Текущая группа не указана'}${subject.active===false?' · учётная запись выключена':''}`;
  return `<section class="panel participation-profile-heading"><span class="participation-avatar large" aria-hidden="true">${group?icon('book'):esc(initials(String(subject.name||'Без имени')))}</span><div><h2>${esc(subject.name||'Без имени')}</h2><p>${metadata}</p><p class="field-note">${group?'История относится к группе, указанной в приглашении, и сохраняется после перевода студента.':'Перевод в другую группу и изменение роли не удаляют прошлые ответы.'}</p></div></section>${group?`<section class="participation-detail-summary"><h2>Ответы студентов группы</h2>${renderParticipationCounts(summary.students)}<p class="field-note">Один студент может учитываться в нескольких завершённых мероприятиях.</p></section><section class="participation-detail-summary"><h2>Решения куратора или старосты</h2>${renderParticipationDecisions(summary.decisions)}<p class="field-note">Это разрешения на рассылку, а не согласия студентов участвовать.</p></section>`:`<section class="participation-detail-summary"><h2>Ответы на приглашения</h2>${renderParticipationCounts(summary)}</section>`}<section class="participation-event-section"><div class="participation-section-heading"><h2>Завершённые мероприятия</h2><span>В истории: <strong>${count(pagination.total)}</strong></span></div><div class="participation-events">${events.map(event=>renderParticipationEvent(event,this.detailKind)).join('')}</div>${!events.length?'<div class="participation-empty"><h3>Завершённых мероприятий пока нет</h3><p>Счётчики появятся после завершения заявки, по которой есть приглашение или согласование. Отменённые мероприятия сюда не попадут.</p></div>':''}${this.pagination(pagination,true)}</section>`;
 }
 pagination(pagination,detail){const page=Math.max(1,count(pagination.page)),pages=Math.max(1,count(pagination.pages));return `<nav class="participation-pagination" aria-label="Страницы ${detail?'истории':'профилей'}">${action(detail?'detail-page':'page','← Назад',`data-page-number="${page-1}" ${page<=1?'disabled':''}`)}<span>Страница ${page} из ${pages}</span>${action(detail?'detail-page':'page','Далее →',`data-page-number="${page+1}" ${page>=pages?'disabled':''}`)}</nav>`;}
 handleClick(event,control){
  const name=control.dataset.participationAction;if(!name)return false;event.preventDefault();
  if(name==='kind'){void this.load({kind:control.dataset.kind,search:'',page:1});return true;}
  if(name==='refresh'){void this.refresh();return true;}
  if(name==='back'){this.back();return true;}
  if(name==='reset'){void this.load({...this.filters,search:'',page:1});return true;}
  if(name==='open'){void this.open(control.dataset.kind,control.dataset.id);return true;}
  if(name==='page'){void this.load({...this.filters,page:Number(control.dataset.pageNumber)});return true;}
  if(name==='detail-page'){void this.open(this.detailKind,this.detailId,Number(control.dataset.pageNumber));return true;}
  if(name==='request'){void this.openRequest(control.dataset.id);return true;}
  return true;
 }
 async openRequest(id){if(this.loading||!id)return;this.loading=true;this.errors=[];this.repaint();try{await this.onOpenRequest?.(id);}catch(error){if(error.code==='UNAUTHORIZED')this.onUnauthorized?.(error);else this.errors=errors(error);}finally{this.loading=false;this.repaint();}}
 handleSubmit(event){const form=event.target;if(form.dataset.participationForm!=='search')return false;event.preventDefault();const fields=new FormData(form);void this.load({...this.filters,search:String(fields.get('search')||'').trim(),page:1});return true;}
}
