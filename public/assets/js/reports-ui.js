import {esc,icon,date,time,initials,emptyState} from './ui.js';

const groupStates=[['pending','Ожидают решения'],['approved','Рассылка разрешена'],['rejected','Рассылка отклонена']];
const studentStates=[['accepted','Согласие'],['reserved','В резерве'],['declined','Отказ'],['pending','Ожидают ответа']];
const requestStates=[['active','Действующие'],['completed','Завершённые'],['cancelled','Отменённые']];
const pendingLabels=(states,active,label)=>active?states:states.map(([key,text])=>[key,key==='pending'?label:text]);
const groupLabels=active=>pendingLabels(groupStates,active,'Без решения');
const studentLabels=(active,historicalReserve=!active)=>pendingLabels(studentStates,active,'Без ответа').map(([key,text])=>[key,historicalReserve&&key==='reserved'?'Остались в резерве':text]);
const historyNote=active=>active?'':'<p class="report-note">Заявка закрыта; ответы сохранены для истории.</p>';
const roleLabel=role=>({curator:'Куратор',leader:'Староста'})[role]||'Роль не зафиксирована';
const number=value=>Number.isFinite(Number(value))?Math.max(0,Number(value)):0;
const countBy=(items,field,states)=>Object.fromEntries(states.map(([key])=>[key,items.filter(item=>item[field]===key).length]));
const percent=(value,total)=>new Intl.NumberFormat('ru-RU',{maximumFractionDigits:1}).format(total?number(value)/total*100:0);
const groupLabel=(detail,groups,id)=>detail.approvals?.find(group=>group.groupId===id)?.groupName||groups.find(group=>group.id===id)?.name||'Группа не найдена';

export function organizerSummary(requests=[]){
 const active=requests.filter(request=>request.lifecycle==='active');
 return {
  active:active.length,
  open:active.filter(request=>['open','refill'].includes(request.status)).length,
  awaitingApprovals:active.filter(request=>request.status==='awaiting_approvals').length,
  accepted:active.reduce((total,request)=>total+number(request.participantCount),0),
  reserved:active.reduce((total,request)=>total+number(request.reservedCount),0),
 };
}

export function reportCounts(detail){
 const approvals=detail.approvals||[],responses=detail.responses||[];
 return {
  groups:detail.summary?.groups||{total:approvals.length,...countBy(approvals,'decision',groupStates)},
  students:detail.summary?.students||{total:responses.length,...countBy(responses,'response',studentStates)},
 };
}

export function renderCompactGroupDecisions(request){
 const counts=request.groupDecisionCounts,active=request.lifecycle==='active';
 if(!counts)return `<p class="report-card-decisions-fallback">Рассылку разрешили ${number(request.approvalsCount)} из ${number(request.groupsCount)} групп. Остальные решения — в подробном отчёте.</p>`;
 return `<div class="report-card-decisions" aria-label="Согласования групп">${[['pending',active?'Ожидают':'Без решения',active?'Группы, которые ещё не приняли решение':'Группы, для которых решение не принято'],['approved','Разрешили','Группы, разрешившие рассылку'],['rejected','Отклонили','Группы, отклонившие рассылку']].map(([key,label,title])=>`<span class="${key}" title="${title}"><strong>${number(counts[key])}</strong><small>${label}</small></span>`).join('')}</div>`;
}

function stackBar(counts,states,label){
 const total=number(counts.total);
 return `<div class="report-stack" role="img" aria-label="${esc(label)}: ${states.map(([key,text])=>`${esc(text)} — ${number(counts[key])}`).join('; ')}">${total?states.map(([key])=>number(counts[key])?`<span class="report-segment ${key}" data-progress="${number(counts[key])/total*100}"></span>`:'').join(''):'<span class="report-segment empty"></span>'}</div>`;
}

function summaryPanel(title,counts,states,note=''){
 return `<section class="report-summary"><div class="report-section-heading"><h2>${esc(title)}</h2><span>Всего: <strong>${number(counts.total)}</strong></span></div><div class="report-kpis ${states.length===4?'four':''}">${states.map(([key,label])=>`<div class="report-kpi ${key}"><span>${esc(label)}</span><strong>${number(counts[key])}</strong><small>${percent(counts[key],number(counts.total))}% от общего числа</small></div>`).join('')}</div>${stackBar(counts,states,title)}${note?`<p class="report-note">${esc(note)}</p>`:''}</section>`;
}

export function renderReportOverview(detail,groups=[]){
 const counts=reportCounts(detail),limit=detail.request.limit,accepted=number(counts.students.accepted),active=detail.request.lifecycle==='active';
 const capacity=limit===null?'Лимит участников не установлен.':`Подтверждено ${accepted} из ${limit} мест. Свободно: ${Math.max(0,limit-accepted)}.`;
 return `${historyNote(active)}<div class="report-summary-grid">${summaryPanel('Согласования групп',counts.groups,groupLabels(active),'Решение представителя разрешает рассылку группе, но не заменяет согласие студентов.')}${summaryPanel('Ответы студентов',counts.students,studentLabels(active),capacity)}</div>`;
}

export function renderGroupsReport(detail,groups=[]){
 const counts=reportCounts(detail).groups,active=detail.request.lifecycle==='active',states=groupLabels(active);
 return `${historyNote(active)}${summaryPanel('Согласования групп',counts,states)}<section class="report-detail-section"><div class="report-section-heading"><h2>Кто отвечает и какое решение принято</h2></div><p class="report-note">Текущий ответственный и человек, принявший решение, показаны отдельно. При наличии куратора решение принимает он, иначе — староста.</p><div class="report-group-grid">${(detail.approvals||[]).map(group=>{
  const label=states.find(([key])=>key===group.decision)?.[1]||group.decision;
  const currentGroup=groups.find(item=>item.id===group.groupId),currentRole=group.responsibleRole||(currentGroup?.curatorId?'curator':currentGroup?.leaderId?'leader':null);
  return `<article class="report-group-card"><div class="report-card-heading"><h3>${esc(group.groupName||groupLabel(detail,groups,group.groupId))}</h3><span class="report-state ${esc(group.decision)}">${esc(label)}</span></div><dl class="report-facts"><div><dt>Сейчас отвечает</dt><dd>${esc(group.responsibleName||'Ответственный не назначен')}<small>${group.responsibleName?esc(roleLabel(currentRole)):'Нужно назначение администратора'}</small></dd></div><div><dt>Решение принял</dt><dd>${group.decision==='pending'?(active?'Решения ещё нет':'Решение не принято'):`${esc(group.decidedByName||'Имя не зафиксировано')}<small>${esc(roleLabel(group.decidedRole))}</small>`}</dd></div><div><dt>Когда принято</dt><dd>${group.decision==='pending'?'—':group.decidedAt?`${date(group.decidedAt,{year:'numeric'})}, ${time(group.decidedAt)}`:'Дата не зафиксирована'}</dd></div></dl></article>`;
 }).join('')}</div>${!detail.approvals?.length?emptyState(active?'Согласований пока нет':'Согласований нет','В этой заявке нет согласований учебных групп.'):''}</section>`;
}

export function renderResponsesReport(detail,groups=[],filters={}){
 const group=filters.group||'',status=filters.status||'',search=filters.search||'',query=search.trim().toLocaleLowerCase('ru'),active=detail.request.lifecycle==='active',states=studentLabels(active);
 const all=detail.responses||[],list=all.filter(item=>(!group||item.groupId===group)&&(!query||item.name.toLocaleLowerCase('ru').includes(query)));
 const selected=status?states.filter(([key])=>key===status):states;
 const groupIds=[...new Set([...(detail.approvals||[]).map(item=>item.groupId),...all.map(item=>item.groupId)])];
 return `${historyNote(active)}${summaryPanel('Ответы студентов',reportCounts(detail).students,states,'Сводка относится ко всей заявке. Фильтры ниже изменяют только списки студентов.')}<section class="report-detail-section"><div class="report-section-heading"><h2>Студенты и их ответы</h2><span>Всего приглашений: <strong>${all.length}</strong></span></div><div class="report-response-filters"><label>Группа<select id="response-group"><option value="">Все группы</option>${groupIds.map(id=>`<option value="${esc(id)}" ${id===group?'selected':''}>${esc(groupLabel(detail,groups,id))}</option>`).join('')}</select></label><label>Ответ<select id="response-filter"><option value="">Все ответы</option>${states.map(([key,label])=>`<option value="${key}" ${key===status?'selected':''}>${label}</option>`).join('')}</select></label><label>Поиск по имени<input type="search" id="response-search" value="${esc(search)}" placeholder="Имя студента" autocomplete="off"></label></div><div class="report-response-columns ${status?'single':'four'}">${selected.map(([key,label])=>{
  const students=list.filter(item=>item.response===key);
  if(key==='reserved')students.sort((a,b)=>(a.reservationPosition??Number.MAX_SAFE_INTEGER)-(b.reservationPosition??Number.MAX_SAFE_INTEGER));
  return `<section class="report-response-column ${key}"><div class="report-column-heading"><h3>${label}</h3><strong>${students.length}</strong></div>${students.length?`<ul class="report-student-list">${students.map(student=>`<li><span class="avatar small" aria-hidden="true">${esc(initials(student.name))}</span><span><strong>${esc(student.name)}</strong><small>${esc(groupLabel(detail,groups,student.groupId))}${key==='reserved'&&Number.isInteger(student.reservationPosition)?` · место в очереди ${student.reservationPosition}`:''}</small></span></li>`).join('')}</ul>`:`<p class="report-column-empty">${group||query?'Нет совпадений с фильтром.':active?'Таких ответов пока нет.':'Таких ответов нет.'}</p>`}</section>`;
 }).join('')}</div>${!all.length?`<p class="report-note">${active?'Приглашений пока нет. Здесь появятся студенты, которым отправлено приглашение после разрешения группы.':'Приглашений по этой заявке нет.'}</p>`:''}</section>`;
}

function requestCard(item){
 const request=item.request,counts=item.summary||{},groups=counts.groups||{},students=counts.students||{},active=request.lifecycle==='active';
 const lifecycle=({active:'Действующая',completed:'Завершена',cancelled:'Отменена'})[request.lifecycle]||request.lifecycle;
 return `<article class="report-request-card"><div class="report-card-heading"><span class="report-type">${request.type==='help'?'Помощь':'Мероприятие'}</span><span class="report-state ${esc(request.lifecycle)}">${esc(lifecycle)}</span></div><h3><button type="button" data-action="analytics-detail" data-id="${esc(request.id)}">${esc(request.title)}</button></h3><p class="report-request-author">${icon('users')} ${esc(typeof item.author==='string'?item.author:item.author?.name||'Имя не указано')}</p><p class="report-request-period">${icon('calendar')} ${date(request.startsAt,{year:'numeric'})}, ${time(request.startsAt)} — ${date(request.endsAt)}, ${time(request.endsAt)}</p><div class="report-request-breakdown"><div><span>Согласования групп</span><strong>${number(groups.approved)} из ${number(groups.total)} разрешены</strong><small>${active?'Ожидают':'Без решения'}: ${number(groups.pending)} · Отклонены: ${number(groups.rejected)}</small></div><div><span>Ответы на приглашения</span><strong>Согласились: ${number(students.accepted)}${request.limit===null?'':` из ${request.limit}`}</strong><small>${active?'Ожидают':'Без ответа'}: ${number(students.pending)} · Отказы: ${number(students.declined)} · В резерве: ${number(students.reserved)}</small></div></div><button type="button" class="text-button report-open" data-action="analytics-detail" data-id="${esc(request.id)}">Открыть подробный отчёт ${icon('arrow')}</button></article>`;
}

function renderInsights(insights){
 if(!insights)return '';
 // Insight groups and their explanation come from all filtered records on the
 // server; no ranking is inferred from the currently visible page of 25 cards.
 const sections=[['successful','Успешный набор'],['attention','Требуют внимания']],thresholds=insights.thresholds||{};
 return `<section class="report-insights"><div class="report-section-heading"><h2>Что получилось и где нужна проверка</h2></div><p class="report-note">Это признаки по данным заявок, а не оценка качества мероприятия или доказательство причины результата.</p><div class="report-insight-grid">${sections.map(([key,label])=>{
  const items=insights[key]||[],total=number(insights.totals?.[key]);
  return `<section class="report-insight-column ${key}"><div class="report-column-heading"><h3>${label}</h3><strong>${total}</strong></div>${items.length?items.map(item=>`<article><h4>${esc(item.request.title)}</h4><p class="report-insight-author">${esc(item.author.name)}</p><ul class="report-reasons">${item.reasons.map(reason=>`<li>${esc(reason.text)}</li>`).join('')}</ul><p class="report-insight-metrics">Согласий: <strong>${number(item.summary.students.accepted)}</strong> · В резерве: <strong>${number(item.summary.students.reserved)}</strong> · Согласий и отказов: <strong>${number(item.metrics.responded)}</strong>${item.metrics.acceptanceRate===null?'':` · Доля согласий: <strong>${Math.round(item.metrics.acceptanceRate*100)}%</strong>`}</p><button type="button" class="text-button" data-action="analytics-detail" data-id="${esc(item.request.id)}">Посмотреть данные ${icon('arrow')}</button></article>`).join(''):`<p class="report-column-empty">По текущим фильтрам таких заявок нет.</p>`}${total>items.length?`<p class="report-note">Показаны ${items.length} из ${total}. Все заявки доступны в списке ниже.</p>`:''}</section>`;
 }).join('')}</div><details class="report-method"><summary>Как рассчитываются признаки</summary><p>${esc(insights.note||'Признаки рассчитаны по всем заявкам, соответствующим фильтрам.')}</p><p>Доли согласий и отказов считаются только по подтверждённым участиям и отказам. Резерв и ожидание ответа учитываются отдельно.</p><ul><li>Успешный набор: заполнен положительный лимит либо доля согласий не ниже ${Math.round(number(thresholds.positiveAcceptanceRate)*100)}% среди как минимум ${number(thresholds.minResponses)} согласий и отказов.</li><li>Требуют внимания: не менее ${Math.round(number(thresholds.highDeclineRate)*100)}% отказов среди как минимум ${number(thresholds.minResponses)} согласий и отказов. Для действующих заявок возрастом не менее ${number(thresholds.staleAfterHours)} часов также учитываются признаки: не ответило большинство групп или не получено ни одного ответа на отправленные приглашения.</li><li>Отменённые заявки исключены из этих двух подборок. Завершение само по себе не означает успешный набор. Разные признаки могут отнести заявку к обеим подборкам.</li></ul><p>При малом числе ответов доли нестабильны. Здесь оцениваются данные набора, а не посещаемость, впечатления участников или причины результата.</p></details></section>`;
}

export function renderAnalytics(data,{filters={},loading=false,error=null}={}){
 const f={lifecycle:'all',type:'all',from:'',to:'',...filters,...data?.filters};
 const heading=`<div class="report-page-heading"><p class="eyebrow">АДМИНИСТРИРОВАНИЕ</p><h1>Аналитика заявок</h1><p>Состояние мероприятий, решения групп и ответы студентов. Подробные отчёты доступны для просмотра.</p></div>`;
 const disabled=loading?'disabled':'';
 const controls=`<form id="analytics-filter-form" class="report-filter-form" aria-busy="${loading}"><div class="report-section-heading"><h2>Параметры отчёта</h2><span>Даты начала · Магадан, UTC+11</span></div><div class="report-admin-filters"><label>Состояние<select name="lifecycle" ${disabled}>${[['all','Все состояния'],['active','Действующие'],['completed','Завершённые'],['cancelled','Отменённые']].map(([key,label])=>`<option value="${key}" ${f.lifecycle===key?'selected':''}>${label}</option>`).join('')}</select></label><label>Тип<select name="type" ${disabled}>${[['all','Все типы'],['help','Помощь'],['event','Мероприятие']].map(([key,label])=>`<option value="${key}" ${f.type===key?'selected':''}>${label}</option>`).join('')}</select></label><label>Начиная с<input type="date" ${disabled} name="from" value="${esc(f.from||'')}"></label><label>По дату включительно<input type="date" ${disabled} name="to" value="${esc(f.to||'')}"></label></div><div class="report-filter-actions"><button type="submit" class="button primary" ${disabled}>Применить фильтры</button><button type="button" class="button secondary" data-action="analytics-reset" ${disabled}>Сбросить</button></div></form>`;
 if(loading)return `${heading}${controls}<div class="report-loading" role="status" aria-live="polite">Собираем отчёт по выбранным параметрам…</div>`;
 if(error)return `${heading}${controls}<section class="report-error" role="alert"><h2>Не удалось загрузить аналитику</h2><p>${esc(error.message||'Повторите попытку.')}</p><button type="button" class="button secondary" data-action="analytics-retry">Повторить загрузку</button></section>`;
 if(!data)return `${heading}${controls}`;
 const summary=data.summary,items=data.items||[],pagination=data.pagination,page=number(pagination.page)||1,pages=number(pagination.pages)||1;
 return `${heading}${controls}${summaryPanel('Заявки по текущим фильтрам',summary.requests,requestStates,'Полный набор мест не означает завершение мероприятия. Состояние меняется отдельным действием автора.')}${renderInsights(data.insights)}<div class="report-summary-grid report-aggregate">${summaryPanel('Согласования групп',summary.groups,groupLabels(f.lifecycle==='active'),'Количество согласований по заявкам. Одна учебная группа может учитываться несколько раз.')}${summaryPanel('Ответы на приглашения',summary.students,studentLabels(f.lifecycle==='active',['completed','cancelled'].includes(f.lifecycle)),'Количество приглашений, а не уникальных студентов. Один студент может ответить на разные заявки.')}</div><section class="report-detail-section" id="analytics-requests" tabindex="-1" aria-labelledby="analytics-requests-title"><div class="report-section-heading"><h2 id="analytics-requests-title">Заявки</h2><span>Найдено: <strong>${number(pagination.total)}</strong>${items.length?` · ${((page-1)*number(pagination.perPage))+1}–${Math.min(page*number(pagination.perPage),number(pagination.total))}`:''}</span></div><div class="report-request-grid">${items.map(requestCard).join('')}</div>${!items.length?emptyState('По этим фильтрам заявок нет','Измените состояние, тип или период и примените фильтры.'):''}<nav class="report-pagination" aria-label="Страницы аналитики"><button type="button" class="button secondary" data-action="analytics-page" data-report-page="${page-1}" ${page<=1?'disabled':''}>← Назад</button><span>Страница ${page} из ${pages}</span><button type="button" class="button secondary" data-action="analytics-page" data-report-page="${page+1}" ${page>=pages?'disabled':''}>Далее →</button></nav></section>`;
}
