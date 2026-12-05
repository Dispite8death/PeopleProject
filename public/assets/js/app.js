import {createDataSource} from './data-source.js';
import {roleNames,statusNames,responseNames} from './domain.js';
import {esc,icon,initials,date,time,localDateTime,groupName,emptyState,badge,toast,openModal,closeModal,requestCloseModal} from './ui.js';
import {readAccessFragment,createAccessUrl,passwordError} from './account-access.js';
import {renderReportOverview,renderGroupsReport,renderResponsesReport,renderAnalytics,renderCompactGroupDecisions,organizerSummary} from './reports-ui.js';
import {renderInvitationParticipation,reservationConfirmation,declineConfirmation,invitationCommand} from './invitation-ui.js';
import {ScheduleManager,renderAvailability} from './schedule-ui.js';
import {EmailQueueManager} from './email-queue-ui.js';
import {ParticipationProfilesManager} from './participation-profiles-ui.js';
import {renderRequestGroupPicker,filterRequestGroups} from './request-groups-ui.js';

const config=JSON.parse(document.querySelector('meta[name="app-config"]').content);
const app=document.querySelector('#app');
let api,workspace,actors=[],page='requests',tab='all',search='',status='',dateFilter='',detail=null,detailTab='overview',busy=false;
let responseGroup='',responseFilter='',responseSearch='',maxCode=null,feedbackItems=[];
const defaultAnalyticsFilters={lifecycle:'all',type:'all',from:'',to:'',page:1,perPage:25};
let analyticsFilters={...defaultAnalyticsFilters},analyticsData=null,analyticsLoading=false,analyticsError=null,detailIsAnalytics=false;
let detailAnalyticsOrigin='analytics';
let refreshedAt=null;
let accessToken=null,issuedAccess=null,authView=false;
let availabilitySequence=0;
const scheduleManager=new ScheduleManager({getApi:()=>api,getGroups:()=>workspace?.groups||[],paint,isActive:()=>page==='schedules'&&!authView,onGroupsChanged:async()=>{workspace=await api.getWorkspace();},onUnauthorized:error=>renderLogin(error.message)});
const emailQueueManager=new EmailQueueManager({getApi:()=>api,paint,isActive:()=>page==='mailqueue'&&!authView,onUnauthorized:error=>renderLogin(error.message)});
const participationProfiles=new ParticipationProfilesManager({getApi:()=>api,paint,isActive:()=>page==='profiles'&&!authView,onUnauthorized:error=>renderLogin(error.message),onOpenRequest:id=>loadAnalyticsDetail(id,'profiles')});
document.querySelector('#modal').addEventListener('close',()=>{if(!document.querySelector('#modal').open)issuedAccess=null;});
const navigation=[['requests','file','Мои заявки','teacher'],['approvals','check','Согласования','representative'],['invitations','mail','Приглашения','student'],['participation','calendar','Мои мероприятия','student'],['users','users','Пользователи','admin'],['groups','book','Группы','admin'],['schedules','calendar','Расписание','admin'],['mailqueue','mail','Почта','admin'],['feedback','file','Отзывы','admin'],['analytics','grid','Аналитика','admin'],['profiles','users','Профили','admin']];
const allowedNavigation=()=>navigation.filter(n=>!(config.mode==='demo'&&['feedback','analytics','schedules','mailqueue','profiles'].includes(n[0]))).filter(n=>n[3]==='representative'?workspace.viewer.roles.some(r=>['curator','leader'].includes(r)):(n[3]==='teacher'?workspace.viewer.roles.some(r=>['teacher','admin'].includes(r)):workspace.viewer.roles.includes(n[3])));
const nameOfGroup=id=>groupName(workspace.groups,id);
const button=(text,action,cls='button secondary',extra='')=>`<button class="${cls}" data-action="${action}" ${extra}>${text}</button>`;
function shell(){
 authView=false;
 const u=workspace.viewer,nav=allowedNavigation();
 if(!nav.some(n=>n[0]===page)&&!['detail','profile','notifications','help'].includes(page))page=nav[0]?.[0]||'profile';
 app.innerHTML=`<aside class="sidebar" id="sidebar"><a class="brand" href="#" data-action="home"><span class="brand-symbol">П<span></span></span><span>ПОКЕМОН<small>университет вместе</small></span></a>
 <div class="workspace-label">РАБОЧЕЕ ПРОСТРАНСТВО</div><nav aria-label="Основная навигация">${nav.map(n=>`<button class="nav-item ${page===n[0]||(page==='detail'&&n[0]===(detailIsAnalytics?detailAnalyticsOrigin:'requests'))?'active':''}" data-page="${n[0]}">${icon(n[1])}<span>${n[2]}</span>${n[0]==='approvals'?`<span class="nav-count">${workspace.approvals.filter(a=>a.decision==='pending').length}</span>`:''}</button>`).join('')}</nav>
 <div class="sidebar-bottom"><div class="together-card">${icon('spark')}<strong>Хорошие дела начинаются<br>с небольшой команды</strong><p>Находите людей для того,<br>что важно университету.</p></div><button class="nav-item" data-page="help">${icon('info')}<span>Как это работает</span></button><button class="profile-button" data-page="profile"><span class="avatar">${esc(initials(u.name))}</span><span><strong>${esc(u.name)}</strong><small>${u.roles.map(r=>roleNames[r]).join(' · ')}</small></span>${icon('chevron')}</button></div></aside>
 <div class="main-shell"><header class="topbar"><button class="icon-button mobile-menu" data-action="menu" aria-label="Открыть навигацию" aria-controls="sidebar" aria-expanded="false">${icon('menu')}</button><div class="breadcrumb">Университет <span>/</span> <strong>${esc(page==='detail'?'Карточка заявки':navigation.find(n=>n[0]===page)?.[2]||({profile:'Профиль',notifications:'Уведомления',help:'Как это работает'}[page]))}</strong></div><div class="topbar-actions"><span class="timezone">${icon('clock')} Магадан, UTC+11</span><button class="icon-button notification-button" data-page="notifications" aria-label="Уведомления">${icon('bell')}</button><button class="avatar small" data-page="profile" aria-label="Открыть профиль">${esc(initials(u.name))}</button></div></header>
 ${config.mode==='demo'?`<div class="demo-bar"><div><span class="demo-dot"></span><strong>Демонстрационный режим</strong><span class="demo-explanation">Вымышленные данные · изменения сохраняются в этом браузере</span></div><button data-action="demo-settings">Сменить пользователя ${icon('settings')}</button></div>`:`<div class="live-bar"><span role="status">${refreshedAt?`Обновлено в ${esc(time(refreshedAt))}`:''}</span><div class="live-actions">${button('Обновить','refresh-workspace','button secondary')}${button('Выйти','logout','button secondary')}</div></div>`}
 <main id="main" tabindex="-1">${content()}</main><footer class="page-footer"><span>ПОКЕМОН · платформа университетских инициатив</span><span>Время указано по Магадану</span></footer></div>`;
}
function pageHeader(eyebrow,title,description,actions=''){return `<div class="page-heading"><div><div class="eyebrow">${eyebrow}</div><h1>${title}</h1><p>${description}</p></div><div class="heading-actions">${actions}</div></div>`;}
function content(){
 if(page==='requests')return requestsPage();if(page==='approvals')return approvalsPage();
 if(page==='invitations'||page==='participation')return invitationsPage();if(page==='detail')return detailPage();
 if(page==='feedback')return feedbackPage();
 if(page==='analytics')return renderAnalytics(analyticsData,{filters:analyticsFilters,loading:analyticsLoading,error:analyticsError});
 if(page==='schedules')return scheduleManager.render();
 if(page==='mailqueue')return emailQueueManager.render();
 if(page==='profiles')return participationProfiles.render();
 if(page==='users'||page==='groups')return adminPage();if(page==='profile')return profilePage();
 if(page==='notifications')return `${pageHeader('ЛИЧНЫЙ КАБИНЕТ','Уведомления','Важное о ваших заявках и участии')}<section class="panel notification-list">${!workspace.notifications.length?emptyState('Уведомлений пока нет','Здесь появятся сообщения о ваших заявках и участии.'):''}${workspace.notifications.map(n=>`<article>${icon('bell')}<div><h3>${esc(n.title)}</h3>${n.createdAt?`<time class="field-note" datetime="${esc(n.createdAt)}">${esc(date(n.createdAt,{year:'numeric',hour:'2-digit',minute:'2-digit'}))}</time>`:''}<p>${esc(n.text)}</p>${n.requestId?`<button class="text-button" data-detail="${esc(n.requestId)}">Открыть заявку ${icon('arrow')}</button>`:''}</div></article>`).join('')}</section>`;
 return helpPage();
}
function requestsPage(){
 const list=workspace.requests,totals=organizerSummary(list);
 return `${pageHeader('КАБИНЕТ ОРГАНИЗАТОРА','Мои заявки','Собирайте команды для мероприятий и находите помощь в делах университета.',button(icon('plus')+' Создать заявку','create','button primary'))}
 <section class="stats-grid organizer-stats" aria-label="Обзор заявок">${[[totals.active,'Активные заявки','file','В работе прямо сейчас'],[totals.open,'Открытый набор','users','Ждём новых участников'],[totals.awaitingApprovals,'На согласовании','clock','У представителей групп'],[totals.accepted,'Участий подтверждено','check','В активных заявках'],[totals.reserved,'В резерве','clock','В активных заявках · без основного места']].map(([n,label,i,note])=>`<article class="stat"><div class="stat-top"><span>${label}</span><span class="stat-icon ${i}">${icon(i)}</span></div><strong>${n.toString().padStart(2,'0')}</strong><small>${note}</small></article>`).join('')}</section>
 <div class="section-title"><h2>Ваши инициативы <span>${list.length}</span></h2><span class="muted">Всё важное — в одном месте</span></div>
 <div class="toolbar"><div class="tabs" role="group" aria-label="Состояние заявок">${[['all','Все заявки'],['active','Активные'],['archive','Архив']].map(([id,label])=>`<button class="${tab===id?'selected':''}" data-tab="${id}" aria-pressed="${tab===id}">${label}${id==='all'?` <span>${list.length}</span>`:''}</button>`).join('')}</div><div class="filters"><label class="search-field">${icon('search')}<input id="search" placeholder="Поиск по названию" value="${esc(search)}" aria-label="Поиск заявок"></label><select id="status-filter" aria-label="Статус заявки"><option value="">Все статусы</option>${Object.entries(statusNames).map(([id,label])=>`<option value="${id}" ${status===id?'selected':''}>${label}</option>`).join('')}</select><label class="date-filter"><span class="sr-only">Начиная с даты</span><input id="date-filter" type="date" value="${esc(dateFilter)}" aria-label="Начиная с даты"></label></div></div>
 <section class="request-grid" id="results" aria-label="Список заявок">${requestResults()}</section>
 <div class="bottom-note">${icon('info')} Согласие представителя группы разрешает рассылку. Каждый студент решает об участии самостоятельно.</div>`;
}
function requestResults(){
 const list=workspace.requests.filter(e=>(tab==='all'||(tab==='active'?e.lifecycle==='active':e.lifecycle!=='active'))&&(!status||e.status===status)&&e.title.toLowerCase().includes(search.toLowerCase())&&(!dateFilter||localDateTime(e.startsAt).slice(0,10)>=dateFilter));
 return list.length?list.map(requestCard).join(''):emptyState('Пока нет заявок','Создайте первую заявку или измените условия поиска.',button(icon('plus')+' Создать заявку','create','button primary'));
}
function requestCard(e){
 const ratio=e.limit?Math.min(100,e.participantCount/e.limit*100):Math.min(100,e.participantCount*10);
 return `<article class="request-card ${e.lifecycle!=='active'?'archived':''}"><div class="card-top"><span class="type-label ${e.type}">${icon(e.type==='help'?'spark':'calendar')}${e.type==='help'?'Помощь':'Мероприятие'}</span>${badge(e.status,statusNames[e.status])}</div><h3><button data-detail="${esc(e.id)}">${esc(e.title)}</button></h3><p class="card-description">${esc(e.description)}</p><div class="card-meta"><span>${icon('calendar')}${date(e.startsAt)} <i>·</i> ${time(e.startsAt)}–${time(e.endsAt)}</span><span>${icon('pin')}${esc(e.location||'Место уточняется')}</span></div><div class="participation-line"><span>Участники</span><strong>${e.participantCount}<span>${e.limit===null?' · без ограничения':` / ${e.limit}`}</span></strong></div><p class="field-note">В резерве: <strong>${Number.isInteger(e.reservedCount)?e.reservedCount:0}</strong></p><div class="progress-track"><span class="progress-fill ${e.status==='full'?'full':''}" data-progress="${ratio}"></span></div>${renderCompactGroupDecisions(e)}<div class="card-footer report-card-footer"><button class="text-button" data-detail="${esc(e.id)}" data-report-tab="responses">Ответы студентов</button><button class="text-button" data-detail="${esc(e.id)}">Подробнее ${icon('arrow')}</button></div></article>`;
}
function approvalsPage(){
 const pending=workspace.approvals.filter(a=>a.decision==='pending'&&a.request.lifecycle==='active');
 const history=workspace.approvals.filter(a=>a.decision!=='pending'||a.request.lifecycle!=='active');
 return `${pageHeader('КАБИНЕТ ПРЕДСТАВИТЕЛЯ','Согласования групп','Разрешайте распространение приглашений среди студентов ваших групп.')}
 <div class="notice soft">${icon('info')}<div><strong>Вы разрешаете рассылку, а не записываете группу</strong><p>Студенты получат приглашение после вашего согласия и ответят сами. При наличии куратора решение принимает только он.</p></div></div>
 <div class="tabs section-tabs"><button data-tab="all" class="${tab==='all'?'selected':''}">Входящие <span>${pending.length}</span></button><button data-tab="history" class="${tab==='history'?'selected':''}">История решений <span>${history.length}</span></button></div>
 <div class="approval-list">${(tab==='history'?history:pending).map(a=>`<article class="panel approval-card"><div class="approval-date"><strong>${date(a.request.startsAt,{month:undefined})}</strong><span>${date(a.request.startsAt,{day:undefined,month:'short'})}</span></div><div class="approval-main"><div class="card-top"><span class="type-label ${a.request.type}">${a.request.type==='help'?'Помощь':'Мероприятие'}</span><span class="group-chip">${esc(nameOfGroup(a.groupId))}</span></div><h3><button class="title-button" data-detail="${esc(a.requestId)}">${esc(a.request.title)}</button></h3><p>${esc(a.request.description)}</p><div class="inline-meta"><span>${icon('clock')}${time(a.request.startsAt)}–${time(a.request.endsAt)}</span><span>${icon('pin')}${esc(a.request.location||'Место уточняется')}</span></div>${a.scheduleAvailability&&a.scheduleAvailability.status!=='free'?`<p class="schedule-invitation-note">${icon('calendar')}${esc(a.scheduleAvailability.reason||'Свободное время по расписанию пока не подтверждено.')}</p>`:''}</div><div class="approval-actions">${a.allowedActions.some(action=>['approve','reject'].includes(action))?`${a.allowedActions.includes('approve')?button(icon('check')+' Разрешить рассылку','approve','button primary',`data-id="${esc(a.id)}"`):''}${a.allowedActions.includes('reject')?button('Отклонить','reject','button secondary',`data-id="${esc(a.id)}"`):''}`:badge(a.decision,a.decision==='approved'?'Рассылка разрешена':a.decision==='rejected'?'Рассылка отклонена':'Заявка закрыта')}</div></article>`).join('')||emptyState('Всё разобрано',tab==='history'?'Здесь появятся принятые решения.':'Новых заявок на согласование пока нет.')}</div>`;
}
function invitationsPage(){
 const list=workspace.invitations.filter(i=>page!=='participation'||['accepted','reserved'].includes(i.response));
 return `${pageHeader('КАБИНЕТ СТУДЕНТА',page==='participation'?'Мои мероприятия':'Приглашения',page==='participation'?'Подтверждённые участия и ваши места в резерве.':'Выбирайте университетские дела, в которых хотите участвовать.')}
 <div class="notice soft">${icon('calendar')}<div><strong>Ваше участие — ваше решение</strong><p>Время указано по Магадану. Если основные места заняты, можно отдельно подтвердить резерв. До начала мероприятия подходящий участник очереди займёт освободившееся место автоматически. Записаться, выйти из резерва или отменить участие можно только до начала.</p></div></div>
 <section class="request-grid student-grid">${list.map(i=>`<article class="request-card"><div class="card-top"><span class="type-label ${i.request.type}">${icon(i.request.type==='help'?'spark':'calendar')}${i.request.type==='help'?'Помощь':'Мероприятие'}</span>${badge(i.state,responseNames[i.state])}</div><h3><button data-detail="${esc(i.requestId)}">${esc(i.request.title)}</button></h3><p class="card-description">${esc(i.request.description)}</p><div class="card-meta"><span>${icon('calendar')}${date(i.request.startsAt)} · ${time(i.request.startsAt)}–${time(i.request.endsAt)}</span><span>${icon('pin')}${esc(i.request.location||'Место уточняется')}</span></div>${i.scheduleAvailability&&i.scheduleAvailability.status!=='free'?`<p class="schedule-invitation-note">${icon('calendar')}${esc(i.scheduleAvailability.reason||'Свободное время по расписанию пока не подтверждено.')}</p>`:''}${renderInvitationParticipation(i)}</article>`).join('')||emptyState(page==='participation'?'Планов пока нет':'Новых приглашений нет',page==='participation'?'Здесь появятся подтверждённые участия и записи в резерв.':'Когда представитель группы разрешит рассылку, вы увидите приглашение.')}</section>`;
}
function detailPage(){
 if(!detail)return emptyState('Загружаем заявку…','');
 const e=detail.request,own=e.authorId===workspace.viewer.id,reportVisible=own||detailIsAnalytics,actions=detailIsAnalytics?[]:e.allowedActions;
 const back=detailIsAnalytics?`<button class="back-link" data-action="analytics-back">← ${detailAnalyticsOrigin==='profiles'?'К профилю':'К аналитике'}</button>`:'<button class="back-link" data-action="back">← Назад к списку</button>';
 const tabs=reportVisible?`<div class="tabs section-tabs" role="group" aria-label="Разделы отчёта">${[['overview','Краткий обзор'],['groups','Согласования групп'],['responses','Ответы студентов']].map(([id,label])=>`<button data-detail-tab="${id}" class="${detailTab===id?'selected':''}" aria-pressed="${detailTab===id}">${label}${id==='responses'?` <span>${detail.responses.length}</span>`:''}</button>`).join('')}</div>`:'';
 const overview=`${reportVisible?renderReportOverview(detail,workspace.groups):''}<div class="detail-grid"><section class="panel prose"><h2>О заявке</h2><p class="preserve-lines">${esc(e.description)}</p><div class="detail-facts"><div>${icon('calendar')}<span><small>Когда</small><strong>${date(e.startsAt,{year:'numeric'})}, ${time(e.startsAt)} — ${date(e.endsAt)}, ${time(e.endsAt)}</strong></span></div><div>${icon('pin')}<span><small>Где</small><strong>${esc(e.location||'Место уточняется')}</strong></span></div><div>${icon('users')}<span><small>Аудитория</small><strong>${({all:'Все группы',selected:'Выбранные группы',free:config.mode==='demo'?'Свободные по расписанию · демонстрационные данные':'Свободные по расписанию'})[e.audience]}</strong><span>${e.groupIds.map(id=>detail.approvals.find(a=>a.groupId===id)?.groupName||nameOfGroup(id)).map(esc).join(', ')}</span></span></div></div></section><aside class="panel detail-aside"><h2>Команда заявки</h2><div class="large-count">${e.participantCount}<small>${e.limit===null?'без ограничения':`/ ${e.limit}`}</small></div><p>участий подтверждено</p><p>В резерве: <strong>${Number.isInteger(e.reservedCount)?e.reservedCount:0}</strong></p>${e.needsRefill&&e.lifecycle==='active'&&e.recruitment!=='full'?'<div class="notice compact">Есть свободные места после отмены участия. Подходящие участники резерва записываются автоматически.</div>':''}<div class="aside-divider"></div><strong>${e.approvalsCount} из ${e.groupsCount} групп</strong><p>разрешили распространение</p>${reportVisible?button('Посмотреть ответы '+icon('arrow'),'responses','button secondary'):''}</aside></div>${actions.some(a=>['cancel','complete'].includes(a))?`<div class="lifecycle-actions">${actions.includes('complete')?button('Завершить мероприятие','complete','button secondary',`data-id="${esc(e.id)}"`):''}${actions.includes('cancel')?button('Отменить заявку','cancel','button danger-quiet',`data-id="${esc(e.id)}"`):''}</div>`:''}`;
 return `${back}${pageHeader(e.type==='help'?'ЗАЯВКА О ПОМОЩИ':'МЕРОПРИЯТИЕ',esc(e.title),`Автор: ${esc(detail.author)} · ${esc(date(e.startsAt,{year:'numeric'}))}`,actions.includes('edit')?button('Редактировать','edit','button secondary',`data-id="${esc(e.id)}"`):'')}<div class="detail-summary">${badge(e.status,statusNames[e.status])}<span>${icon('users')}${e.participantCount} ${e.limit===null?'участников · без ограничения':`из ${e.limit} мест`}</span><span>${icon('clock')}${time(e.startsAt)}–${time(e.endsAt)} · UTC+11</span></div>${detailIsAnalytics?'<p class="report-read-only">Административный отчёт · только просмотр. Действия с заявкой доступны её автору в личном кабинете.</p>':''}${tabs}${detailTab==='groups'&&reportVisible?groupsReport():detailTab==='responses'&&reportVisible?responsesReport():overview}`;
}
function groupsReport(){return renderGroupsReport(detail,workspace.groups);}
function responsesReport(){return renderResponsesReport(detail,workspace.groups,{group:responseGroup,status:responseFilter,search:responseSearch});}

function adminPage(){
 const users=page==='users';
 const list=(users?workspace.users:workspace.groups).filter(x=>`${x.name} ${x.email||''}`.toLowerCase().includes(search.toLowerCase()));
 const userRow=u=>`<tr><td><strong>${esc(u.name)}</strong><small>${esc(u.email)}</small></td><td>${u.groupId?esc(nameOfGroup(u.groupId)):'—'}</td><td><div class="role-chips">${u.roles.map(r=>`<span class="group-chip">${roleNames[r]}</span>`).join('')}</div></td><td>${badge(u.active===false?'pending':'approved',u.active===false?'Ожидает активации':'Активна')}</td><td><div class="account-actions">${button('Изменить','edit-user','text-button',`data-id="${esc(u.id)}"`)}${config.mode==='http'?button(u.active===false?'Выдать доступ':'Восстановить доступ','issue-access','text-button',`data-id="${esc(u.id)}"`):''}</div></td></tr>`;
 const groupRow=g=>`<tr><td><strong>${esc(g.name)}</strong><small>${esc(g.faculty)}</small></td><td>${badge(g.status==='draft'?'pending':'approved',g.status==='draft'?'Черновик':'Действующая')}</td><td>${esc(workspace.users.find(u=>u.id===g.curatorId)?.name||'Не назначен')}</td><td>${esc(workspace.users.find(u=>u.id===g.leaderId)?.name||'Не назначен')}</td><td>${g.status==='draft'?'Сначала назначьте старосту':badge('approved',g.curatorId?'Куратор':'Староста')}</td><td>${button('Изменить','edit-group','text-button',`data-id="${esc(g.id)}"`)}</td></tr>`;
 return `${pageHeader('АДМИНИСТРИРОВАНИЕ',users?'Пользователи':'Учебные группы',users?'Участники платформы, их роли и связи с группами.':'Действующие группы имеют старосту. Новая группа остаётся черновиком до его назначения.',button(icon('plus')+(users?' Добавить пользователя':' Добавить группу'),users?'new-user':'new-group','button primary'))}<section class="panel"><div class="panel-heading"><label class="search-field">${icon('search')}<input id="admin-search" placeholder="${users?'Имя или email':'Название группы'}" value="${esc(search)}" aria-label="Поиск"></label></div><div class="table-scroll"><table><thead><tr>${users?'<th>Пользователь</th><th>Группа</th><th>Роли</th><th>Учётная запись</th>':'<th>Группа</th><th>Состояние</th><th>Куратор</th><th>Староста</th><th>Ответственный за приглашения</th>'}<th><span class="sr-only">Действия</span></th></tr></thead><tbody>${list.map(users?userRow:groupRow).join('')}</tbody></table>${!list.length?emptyState('Ничего не найдено','Измените поиск или добавьте запись.'):''}</div></section>`;
}
function issueAccessPrompt(user){
 if(!user)return;
 openModal(`<h2 id="dialog-title">${user.active===false?'Выдать доступ':'Восстановить доступ'}</h2><div class="form-error" role="alert" tabindex="-1" hidden></div><p class="modal-intro"><strong>${esc(user.name)}</strong><br>${esc(user.email)}</p><p>Создайте одноразовую ссылку и лично передайте её владельцу учётной записи. По ней пользователь сам установит пароль.</p><p class="field-note">Ссылка действует ${user.active===false?'24 часа':'один час'}. Новый выпуск отменит предыдущую ссылку.${user.active===false?' Учётная запись активируется после установки пароля.':' Текущий пароль продолжит работать до установки нового; после этого прежние сеансы завершатся.'}</p><div class="form-footer">${button('Отмена','close-modal','button secondary')}${button('Создать ссылку','confirm-issue-access','button primary',`data-id="${esc(user.id)}"`)}</div>`);
}
function showAccessLink(user,result){
 issuedAccess=createAccessUrl(location.href,result.token);
 openModal(`<h2 id="dialog-title">Ссылка для ${result.purpose==='activation'?'первого входа':'восстановления доступа'}</h2><p class="modal-intro">${esc(user.name)}<br>${esc(user.email)}</p><label>Одноразовая ссылка<textarea class="access-link" readonly rows="4" spellcheck="false" autocomplete="off">${esc(issuedAccess)}</textarea></label><p class="field-note">Действует до ${esc(date(result.expiresAt,{hour:'2-digit',minute:'2-digit'}))}. Скопируйте и передайте лично владельцу. Не публикуйте ссылку в общих чатах.</p><p class="field-note">После закрытия этого окна ссылка больше не показывается. Если потеряете её, создайте новую.</p><div class="form-footer">${button('Готово','close-modal','button secondary')}${button('Скопировать ссылку','copy-access-link','button primary')}</div>`);
}

function notificationPanel(){
 if(config.mode==='demo')return '<h3>Уведомления</h3><p>В демонстрации сообщения доступны только в кабинете. Настройка почты и MAX доступна в серверном режиме.</p>';
 const state=workspace.notificationDelivery;
 if(!state)return '<h3>Уведомления</h3><p>Не удалось получить настройки доставки. Нажмите «Обновить», чтобы проверить выбранный способ.</p>';
 const channelNames={email:'Электронная почта',max:'MAX',none:'Только на сайте'};
 const notice=state.channel==='email'&&!state.emailAvailable
  ? '<div class="notice compact"><p>Выбрана электронная почта. Отправка писем пока не настроена администратором; новые сообщения доступны в кабинете.</p></div>'
  :state.channel==='max'&&(!state.maxAvailable||!state.maxLinked)
   ? '<div class="notice compact"><p>Доставка в MAX сейчас недоступна. Уведомления сохраняются в кабинете; почта автоматически не включается.</p></div>':'';
 return `<h3>Способ получения уведомлений</h3><p>Выбрано: <strong>${esc(channelNames[state.channel]||'Только на сайте')}</strong>.</p><p>Электронная почта: <strong>${esc(state.email||workspace.viewer.email)}</strong></p>${notice}<div class="max-actions">${button('Получать по почте','notification-channel','button secondary',`data-channel="email" aria-pressed="${state.channel==='email'}" ${state.channel==='email'?'disabled':''}`)}${state.maxLinked?button('Получать в MAX','notification-channel','button secondary',`data-channel="max" aria-pressed="${state.channel==='max'}" ${state.channel==='max'||!state.maxAvailable?'disabled':''}`):''}${button('Только на сайте','notification-channel','button secondary',`data-channel="none" aria-pressed="${state.channel==='none'}" ${state.channel==='none'?'disabled':''}`)}</div><p class="field-note">Письма и MAX заменяют друг друга. История всегда доступна в кабинете. Смена способа действует для новых событий; прежние сообщения повторно не рассылаются.</p><p class="field-note">Чтобы изменить адрес почты, обратитесь к администратору.${!state.maxLinked?' Для уведомлений в MAX сначала привяжите профиль.':''}</p>`;
}
function maxPanel(){
 const state=workspace.max;
 if(config.mode==='demo')return '<h2>Уведомления в MAX</h2><p>Привязка доступна в серверном режиме. Демонстрация не отправляет сообщения.</p>';
 if(!state?.available)return `<h2>Уведомления в MAX</h2><p>Подключение мессенджера пока недоступно. Выбранный способ доставки указан в настройках уведомлений.</p>${state?.linked?`<p>Привязка профиля сохранена.</p>${button('Удалить привязку','max-unlink','text-button')}`:''}`;
 const code=maxCode&&new Date(maxCode.expiresAt)>new Date()?maxCode:null;
 return `<h2>Уведомления в MAX</h2><p>Делодруг присылает личные уведомления вместо электронной почты. В сообщениях можно отвечать на приглашения и согласовывать рассылку своей группе. Подключение добровольное.</p>${state.linked?`<p><strong>Профиль привязан.</strong> Доставка в MAX ${state.notificationsEnabled?'включена':'отключена'}.</p><div class="max-actions">${button(state.notificationsEnabled?'Отключить MAX':'Получать в MAX','max-toggle','button secondary')}${button('Удалить привязку','max-unlink','text-button')}</div>`:`${code?`<div class="notice compact"><p>Введите этот одноразовый код в личном чате с ботом:</p><strong class="max-link-code">${esc(code.code)}</strong><p>Действует до ${esc(new Date(code.expiresAt).toLocaleTimeString('ru-RU',{hour:'2-digit',minute:'2-digit'}))}. Не передавайте код другим людям.</p></div>`:''}${button(code?'Получить новый код':'Привязать MAX','max-link','button primary')}`}<p>${state.botUrl?`<a href="${esc(state.botUrl)}" target="_blank" rel="noopener noreferrer">Открыть Делодруга в MAX</a>`:''}</p>${button('Обновить состояние','max-refresh','button secondary')}<p class="field-note">Отключение уведомлений сохраняет привязку: вы можете отвечать кнопками в уже полученных сообщениях. Чтобы прекратить связь с профилем, удалите привязку. Почту можно выбрать отдельно в настройках. Пароль от сайта боту не нужен.</p>`;
}
function maxConsent(){
 openModal(`<h2 id="dialog-title">Привязка профиля к MAX</h2><form id="max-link-form"><div class="form-error" role="alert" tabindex="-1" hidden></div><p>После получения кода откройте личный чат с Делодругом и отправьте код туда. Будет сохранена связь вашего профиля с идентификатором MAX. После привязки новые уведомления будут приходить в MAX вместо электронной почты. Кнопками в боте можно отвечать на свои приглашения и согласовывать рассылку группе, если у вас есть такое право.</p><label class="check-option"><input name="consent" type="checkbox" required><span>Хочу привязать профиль, получать личные уведомления в MAX вместо почты и отвечать на приглашения и согласования кнопками бота. Я смогу отключить уведомления, выбрать почту или удалить привязку в любой момент.</span></label><div class="form-footer"><button type="button" class="button secondary" data-action="close-modal">Отмена</button><button class="button primary" type="submit">Получить код</button></div></form>`);
}
function profilePage(){const u=workspace.viewer;return `${pageHeader('ЛИЧНЫЙ КАБИНЕТ','Мой профиль','Ваши роли и способы получения уведомлений.')}<div class="detail-grid"><section class="panel prose"><div class="profile-heading"><span class="avatar large">${esc(initials(u.name))}</span><div><h2>${esc(u.name)}</h2><p>${esc(u.email)}</p></div></div><h3>Доступные роли</h3><div class="role-chips">${u.roles.map(r=>`<span class="group-chip">${roleNames[r]}</span>`).join('')}</div>${u.groupId?`<p>Учебная группа: <strong>${esc(nameOfGroup(u.groupId))}</strong></p>`:''}<hr>${notificationPanel()}</section><section class="panel prose">${maxPanel()}</section></div>`;}

const feedbackKinds={issue:'Ошибка',suggestion:'Предложение',review:'Отзыв'};
function feedbackForm(){
 openModal(`<h2 id="dialog-title">Оставить отзыв</h2><form id="feedback-form"><div class="form-error" role="alert" tabindex="-1" hidden></div><label>Тип сообщения<select name="kind"><option value="review">Отзыв</option><option value="issue">Ошибка</option><option value="suggestion">Предложение</option></select></label><label>Раздел<select name="context"><option value="general">Платформа в целом</option><option value="requests">Заявки</option><option value="approvals">Согласования</option><option value="invitations">Приглашения и участие</option><option value="profile">Профиль и уведомления</option><option value="admin">Администрирование</option></select></label><label>Оценка удобства<select name="rating"><option value="">Без оценки</option>${[1,2,3,4,5].map(n=>`<option value="${n}">${n} из 5</option>`).join('')}</select></label><label>Что получилось и что можно улучшить<textarea name="message" required minlength="10" maxlength="2000" rows="6" placeholder="Какую задачу выполняли? Что произошло? Какого результата ожидали?"></textarea></label><p class="field-note">От 10 до 2000 символов. Не указывайте пароли, коды привязки и другие секретные данные. Администратор увидит отзыв вместе с вашим именем.</p><div class="form-footer"><button type="button" class="button secondary" data-action="close-modal">Отмена</button><button type="submit" class="button primary">Отправить отзыв</button></div></form>`);
}
function feedbackPage(){
 const contexts={general:'Платформа',requests:'Заявки',approvals:'Согласования',invitations:'Участие',profile:'Профиль',admin:'Администрирование'};
 return `${pageHeader('ПОЛЬЗОВАТЕЛЬСКОЕ ТЕСТИРОВАНИЕ','Отзывы участников','Последние 100 сообщений пользователей. Только фактически отправленные отзывы.',button('Обновить','feedback-refresh','button secondary'))}<section class="panel notification-list">${feedbackItems.length?feedbackItems.map(item=>`<article><div><h3>${esc(feedbackKinds[item.kind]||item.kind)} · ${esc(item.name)}</h3><p class="field-note">${esc(date(item.createdAt,{year:'numeric'}))} · ${esc(contexts[item.context]||item.context||'Без раздела')}${item.rating===null?'':` · ${esc(item.rating)} из 5`}</p><p class="preserve-lines">${esc(item.message)}</p></div></article>`).join(''):emptyState('Отзывов пока нет','Пользователи могут отправить отзыв в разделе «Как это работает».')}</section>`;
}
async function loadFeedback(){feedbackItems=await api.getFeedback();page='feedback';paint();}
function helpPage(){return `${pageHeader('О ПЛАТФОРМЕ','Дела, которые объединяют','От идеи преподавателя — к команде студентов.')}<section class="panel prose help-content"><ol class="steps"><li><span>01</span><div><h2>Преподаватель создаёт заявку</h2><p>Описывает задачу, время, аудиторию и при необходимости число мест.</p></div></li><li><span>02</span><div><h2>Представитель разрешает рассылку</h2><p>Решает куратор. Только при его отсутствии — староста группы.</p></div></li><li><span>03</span><div><h2>Студент отвечает самостоятельно</h2><p>До начала мероприятия принимает приглашение, встаёт в резерв при заполненном лимите или отменяет своё участие. Запасной участник может выйти из очереди только до начала. После начала запись и отмена участия закрыты; от ещё не принятого приглашения можно отказаться до окончания.</p></div></li><li><span>04</span><div><h2>Автор видит собранную команду</h2><p>Согласования групп и ответы студентов показаны отдельно.</p></div></li></ol><div class="notice soft">${workspace.schedule?.connected?'Свободное время проверяется по опубликованному расписанию с действующим сроком. Неизвестные дни исключаются из подбора.':'Для подбора по свободному времени администратор должен опубликовать расписания групп. Отсутствие данных не означает, что у студентов нет пар.'}</div><hr><h2>Помогите улучшить платформу</h2><p>Расскажите, что удалось сделать, где возникла трудность и что стоит изменить. Отзыв увидит администратор.</p>${config.mode==='demo'?'<p class="field-note">В демонстрационном режиме отзывы не сохраняются. Откройте серверную версию, чтобы оставить настоящий отзыв.</p><button class="button secondary" disabled>Оставить отзыв</button>':button('Оставить отзыв','feedback-open','button primary')}</section>`;}
function paint(){shell();for(const el of document.querySelectorAll('[data-progress]'))el.style.width=`${el.dataset.progress}%`;}
async function reload(){workspace=await api.getWorkspace();refreshedAt=new Date().toISOString();paint();}
async function refreshCurrentPage(background=false){
 const targetPage=page,requestId=targetPage==='detail'?detail?.request.id:null;
 const nextWorkspace=await api.getWorkspace();
 let nextDetail=null,nextFeedback=null,nextAnalytics=null,detailUnavailable=false;
 if(requestId){if(detailIsAnalytics&&!nextWorkspace.viewer.roles.includes('admin'))detailUnavailable=true;else try{nextDetail=await (detailIsAnalytics?api.getAnalyticsRequest(requestId):api.getRequest(requestId));}catch(error){if(error.code==='NOT_FOUND')detailUnavailable=true;else throw error;}}
 if(targetPage==='feedback'&&nextWorkspace.viewer.roles.includes('admin'))nextFeedback=await api.getFeedback();
 if(targetPage==='analytics'&&nextWorkspace.viewer.roles.includes('admin'))nextAnalytics=await fetchAnalytics(analyticsFilters);
 if(background&&(document.querySelector('#modal').open||document.activeElement?.matches('input,textarea,select,[contenteditable]')))return;
 workspace=nextWorkspace;refreshedAt=new Date().toISOString();
 if(page===targetPage){
  if(nextDetail&&detail?.request.id===requestId)detail=nextDetail;
  if(detailUnavailable){detail=null;page=allowedNavigation()[0]?.[0]||'profile';}
  if(nextFeedback)feedbackItems=nextFeedback;
  if(nextAnalytics){analyticsData=nextAnalytics;analyticsFilters={...nextAnalytics.filters};analyticsError=null;}
 }
 if(workspace.max?.linked)maxCode=null;
 paint();if(detailUnavailable)toast('Заявка больше недоступна вашему профилю.');
}
function refreshOnReturn(){
 if(config.mode!=='http'||authView||!workspace||busy||document.visibilityState!=='visible'||document.querySelector('#login-form')||document.querySelector('#modal').open)return;
 const focused=document.activeElement;
 if(focused?.matches('input,textarea,select,[contenteditable]'))return;
 if(page==='schedules'&&scheduleManager.dirty)return;
 if(refreshedAt&&Date.now()-Date.parse(refreshedAt)<5000)return;
 void run(()=>refreshCurrentPage(true));
}
document.addEventListener('visibilitychange',refreshOnReturn);
window.addEventListener('focus',refreshOnReturn);
function focusReportStart(id='main'){const target=document.getElementById(id);if(target){target.focus({preventScroll:true});target.scrollIntoView({block:'start',behavior:'auto'});}}
async function loadDetail(id,initialTab='overview'){detail=await api.getRequest(id);detailIsAnalytics=false;page='detail';detailTab=initialTab;responseGroup='';responseFilter='';responseSearch='';paint();focusReportStart();}
async function fetchAnalytics(filters){
 const data=await api.getAnalytics(filters),lastPage=Math.max(1,data.pagination.pages);
 return data.pagination.page>lastPage?api.getAnalytics({...filters,page:lastPage}):data;
}
async function loadAnalytics(filters=analyticsFilters){
 analyticsFilters={...defaultAnalyticsFilters,...filters,perPage:25};analyticsData=null;analyticsError=null;analyticsLoading=true;detailIsAnalytics=false;page='analytics';paint();
 try{analyticsData=await fetchAnalytics(analyticsFilters);analyticsFilters={...analyticsData.filters};}
 catch(error){if(error.code==='UNAUTHORIZED')throw error;analyticsError=error;}
 finally{analyticsLoading=false;if(page==='analytics')paint();}
}
async function loadAnalyticsDetail(id,origin='analytics'){detail=await api.getAnalyticsRequest(id);detailIsAnalytics=true;detailAnalyticsOrigin=origin;page='detail';detailTab='overview';responseGroup='';responseFilter='';responseSearch='';paint();focusReportStart();}
function showError(error,inModal=false){
 const holder=inModal?document.querySelector('#modal .form-error'):null;
 const labels={title:'Название',description:'Описание',location:'Место',limit:'Лимит',name:'Имя / название',email:'Email',roles:'Роли',groupId:'Группа',groupIds:'Группы',curatorId:'Куратор',leaderId:'Староста',startsAt:'Начало',endsAt:'Окончание',kind:'Тип сообщения',rating:'Оценка',message:'Текст отзыва',context:'Раздел'};
 const fieldMessages=Object.entries(error.fields||{}).flatMap(([field,value])=>(Array.isArray(value)?value:[value]).map(item=>({field,message:typeof item==='string'?item:item?.message}))).filter(item=>item.message).map(({field,message})=>`${labels[field]||field}: ${message}`);
 const messages=fieldMessages.length?fieldMessages:[error.message||'Не удалось выполнить действие.'];
 const text=[...new Set(messages)].join(' ');
 if(holder){holder.textContent=text;holder.hidden=false;holder.focus();}else toast(text);
}
async function run(action,element){if(busy)return;busy=true;if(element)element.disabled=true;try{await action();}catch(error){if(error.code==='UNAUTHORIZED'&&config.mode==='http'){closeModal();renderLogin(error.message);}else showError(error,document.querySelector('#modal').open);}finally{busy=false;if(element?.isConnected)element.disabled=false;}}

function requestForm(e){const editing=!!e;const start=new Date();start.setMinutes(0,0,0);start.setHours(start.getHours()+1);const end=new Date(start.getTime()+2*60*60*1000);
 openModal(`<div class="eyebrow">${editing?'РЕДАКТИРОВАНИЕ':'НОВАЯ ИНИЦИАТИВА'}</div><h2 id="dialog-title">${editing?'Изменить заявку':'Соберём команду'}</h2><p class="modal-intro">Расскажите, что планируете и кто может помочь.</p><form id="request-form" data-id="${esc(e?.id||'')}"><div class="form-error" role="alert" tabindex="-1" hidden></div><label>Название заявки <span>*</span><input name="title" required maxlength="160" placeholder="Например, день открытых дверей" value="${esc(e?.title||'')}"></label><div class="form-columns"><label>Тип заявки<select name="type" ${editing?'disabled':''}><option value="event">Мероприятие</option><option value="help" ${e?.type==='help'?'selected':''}>Помощь</option></select></label><label>Место проведения<input name="location" maxlength="255" placeholder="Корпус, аудитория или адрес" value="${esc(e?.location||'')}"></label></div><label>Описание <span>*</span><textarea name="description" rows="4" required maxlength="5000" placeholder="Что предстоит делать? Нужен ли опыт?">${esc(e?.description||'')}</textarea></label><div class="form-columns"><label>Начало · Магадан <span>*</span><input name="startsAt" type="datetime-local" required value="${e?localDateTime(e.startsAt):localDateTime(start)}" ${editing?'disabled':''}></label><label>Окончание · Магадан <span>*</span><input name="endsAt" type="datetime-local" required value="${e?localDateTime(e.endsAt):localDateTime(end)}" ${editing?'disabled':''}></label></div>${editing?'<p class="field-note">После создания время и состав приглашённых групп не меняются.</p>':''}<fieldset ${editing?'disabled':''}><legend>Кого приглашаем</legend><div class="audience-options">${[['selected','Выбранные группы','Выберите группы вручную'],['all','Все группы','Только действующие группы · расписание не учитывается'],['free','Свободные по расписанию',config.mode==='demo'?'Учебный пример выборки':'Только подтверждённое свободное время']].map(([id,title,note])=>`<label class="radio-option"><input type="radio" name="audience" value="${id}" ${(e?.audience||'selected')===id?'checked':''}><span><strong>${title}</strong><small>${note}</small></span></label>`).join('')}</div>${renderRequestGroupPicker(workspace.groups,e?.groupIds||[])}<div id="schedule-warning" class="notice compact" hidden>${config.mode==='demo'?'<strong>Демонстрационная выборка</strong><p>Отсутствие данных не означает отсутствие пар.</p><label class="check-option"><input type="checkbox" name="demoSchedule"><span>Показать демонстрационную выборку групп</span></label>':'<strong>Подбор по расписанию</strong><p>Проверяются обе недели, занятия по датам и срок действия. Неизвестное время не считается свободным.</p><button type="button" class="button secondary" data-action="schedule-availability">Проверить доступность групп</button><div id="schedule-availability-result" aria-live="polite"><p class="field-note">Укажите время и нажмите кнопку проверки.</p></div>'}</div></fieldset><label>Лимит участников<input name="limit" type="number" min="1" step="1" placeholder="Без ограничения" value="${e?.limit??''}"><small>Оставьте пустым, если готовы принять всех желающих. Ноль не означает отсутствие лимита.</small></label><div class="form-footer"><button class="button secondary" type="button" data-action="close-modal">Отмена</button><button type="submit" class="button primary">${editing?'Сохранить изменения':'Создать заявку'} ${icon('arrow')}</button></div></form>`);updateAudience();
}
function updateAudience(){const value=document.querySelector('input[name="audience"]:checked')?.value;const groups=document.querySelector('#group-picker'),warning=document.querySelector('#schedule-warning');if(groups)groups.hidden=value!=='selected';if(warning)warning.hidden=value!=='free';if(value==='free'&&config.mode==='http'&&!document.querySelector('#request-form')?.dataset.id)void checkRequestAvailability();}
function demoSettings(){openModal(`<div class="eyebrow">ТОЛЬКО ДЛЯ ДЕМОНСТРАЦИИ</div><h2 id="dialog-title">Посмотреть с другой стороны</h2><p class="modal-intro">Переключатель не является авторизацией. Все данные вымышлены.</p><div class="form-error" role="alert" tabindex="-1" hidden></div><label>Демонстрационный пользователь<select id="demo-actor">${actors.map(u=>`<option value="${esc(u.id)}" ${u.id===workspace.viewer.id?'selected':''}>${esc(u.name)} · ${u.roles.map(r=>roleNames[r]).join(', ')}</option>`).join('')}</select></label><label>Сценарий проверки<select id="demo-scenario"><option value="normal">Обычные данные</option><option value="empty">Пустые списки</option><option value="error">Ошибка загрузки (один раз)</option><option value="last_place">Последнее место заняли (при принятии)</option><option value="conflict">Пересечение по времени (при принятии)</option></select></label><div class="form-footer">${button('Макет входа','login','button secondary')}${button('Применить','apply-demo','button primary')}</div><hr><p class="field-note">Сброс удаляет только изменения демонстрации в этом браузере.</p>${button('Сбросить демонстрационные данные','reset-demo','text-button danger-quiet')}`);}
async function checkRequestAvailability(){
 const form=document.querySelector('#request-form'),target=form?.querySelector('#schedule-availability-result'),control=form?.querySelector('[data-action="schedule-availability"]');if(!form||!target||config.mode!=='http'||form.dataset.id)return;
 const start=form.elements.startsAt.value,end=form.elements.endsAt.value,sequence=++availabilitySequence;
 if(!start||!end||end<=start){target.innerHTML='<p class="field-note">Укажите начало и окончание; окончание должно быть позже начала.</p>';return;}
 target.innerHTML='<p class="field-note" role="status">Проверяем расписание групп…</p>';if(control)control.disabled=true;
 try{const result=await api.getRequestAvailability({startsAt:start+':00+11:00',endsAt:end+':00+11:00'});if(sequence===availabilitySequence&&target.isConnected)target.innerHTML=renderAvailability(result);}
 catch(error){if(sequence===availabilitySequence&&target.isConnected)target.innerHTML=`<p class="schedule-availability-error" role="alert">${esc(error.message||'Не удалось проверить расписание. Повторите попытку.')}</p>`;}
 finally{if(control?.isConnected)control.disabled=false;}
}
function confirmDialog(title,text,action,id,label='Подтвердить'){openModal(`<h2 id="dialog-title">${esc(title)}</h2><p class="modal-intro">${esc(text)}</p><div class="form-error" role="alert" tabindex="-1" hidden></div><div class="form-footer">${button('Назад','close-modal','button secondary')}${button(label,action,'button primary',`data-id="${esc(id||'')}"`)}</div>`);}
function userForm(u){
 const accountNote=config.mode==='demo'?'Демо: пользователи доступны сразу, вход и пароли не создаются.':u?.active===false?'Учётная запись ожидает активации. В списке пользователей нажмите «Выдать доступ» и передайте владельцу одноразовую ссылку.':'После создания пользователя вы сможете выдать ссылку для установки пароля и первого входа.';
 openModal(`<h2 id="dialog-title">${u?'Изменить пользователя':'Новый пользователь'}</h2><form id="user-form" data-id="${esc(u?.id||'')}"><div class="form-error" role="alert" tabindex="-1" hidden></div><label>Имя<input name="name" required maxlength="120" value="${esc(u?.name||'')}"></label><label>Email<input name="email" type="email" required maxlength="254" value="${esc(u?.email||'')}" placeholder="name@example.test"></label><label>Учебная группа<select name="groupId"><option value="">Без группы</option>${workspace.groups.map(g=>`<option value="${esc(g.id)}" ${u?.groupId===g.id?'selected':''}>${esc(g.name)}${g.status==='draft'?' · черновик':''}</option>`).join('')}</select></label><fieldset><legend>Роли пользователя</legend><div class="group-options">${Object.entries(roleNames).map(([id,label])=>`<label class="check-option"><input type="checkbox" name="roles" value="${id}" ${u?.roles.includes(id)?'checked':''}>${label}</label>`).join('')}</div></fieldset><p class="field-note">Студенту нужна группа. Староста также имеет роль студента; студент не совмещает роли преподавателя и куратора. Перед снятием роли назначенного ответственного измените назначение в группе.</p>${!u||u.active===false?`<p class="field-note">${accountNote}</p>`:''}<div class="form-footer"><button type="button" class="button secondary" data-action="close-modal">Отмена</button><button type="submit" class="button primary">Сохранить</button></div></form>`);
}
function groupForm(g){
 const active=g?.status==='active';
 const curators=workspace.users.filter(u=>u.active!==false&&u.roles.includes('curator'));
 const leaders=workspace.users.filter(u=>u.active!==false&&u.roles.includes('leader')&&u.roles.includes('student')&&u.groupId===g?.id);
 openModal(`<h2 id="dialog-title">${g?'Изменить группу':'Новая группа'}</h2><form id="group-form" data-id="${esc(g?.id||'')}"><div class="form-error" role="alert" tabindex="-1" hidden></div><label>Название группы<input name="name" required maxlength="60" value="${esc(g?.name||'')}"></label><label>Направление / факультет<input name="faculty" maxlength="160" value="${esc(g?.faculty||'')}"></label><label>Куратор<select name="curatorId"><option value="">Без куратора</option>${curators.map(u=>`<option value="${esc(u.id)}" ${g?.curatorId===u.id?'selected':''}>${esc(u.name)}</option>`).join('')}</select></label><label>Староста<select name="leaderId" ${active?'required':''} ${!g?'disabled':''}><option value="">${active?'Выберите замену':'Не назначен'}</option>${leaders.map(u=>`<option value="${esc(u.id)}" ${g?.leaderId===u.id?'selected':''}>${esc(u.name)}</option>`).join('')}</select></label><p class="field-note">${!g?'Сначала создайте черновик группы. Затем добавьте в неё студента с ролью старосты, активируйте его учётку и назначьте здесь.':active?'У действующей группы староста обязателен: назначение можно только заменить.':'Группа станет действующей после назначения активного студента этой группы с ролями «Студент» и «Староста».'} Куратор необязателен. При наличии куратора согласует он, иначе староста.</p><div class="form-footer"><button type="button" class="button secondary" data-action="close-modal">Отмена</button><button type="submit" class="button primary">${!g?'Создать черновик':'Сохранить'}</button></div></form>`);
}

document.addEventListener('click',event=>{const el=event.target.closest('button,[data-action]');if(!el)return;
 if(scheduleManager.handleClick(event,el))return;
 if(emailQueueManager.handleClick(event,el))return;
 if(participationProfiles.handleClick(event,el))return;
 if(page==='schedules'&&(el.dataset.page||['home','back','logout','refresh-workspace'].includes(el.dataset.action))&&!el.dataset.scheduleLeaveApproved){event.preventDefault();scheduleManager.guard(()=>{el.dataset.scheduleLeaveApproved='true';el.click();delete el.dataset.scheduleLeaveApproved;});return;}
 if(el.dataset.page==='schedules'){if(config.mode!=='http'||!workspace.viewer.roles.includes('admin'))return;run(async()=>{page='schedules';await scheduleManager.load();},el);return;}
 if(el.dataset.page==='mailqueue'){if(config.mode!=='http'||!workspace.viewer.roles.includes('admin'))return;run(async()=>{page='mailqueue';await emailQueueManager.load();},el);return;}
 if(el.dataset.page==='profiles'){if(config.mode!=='http'||!workspace.viewer.roles.includes('admin'))return;run(async()=>{page='profiles';await participationProfiles.load();},el);return;}
 if(page==='schedules'&&el.dataset.action==='refresh-workspace'){run(async()=>{workspace=await api.getWorkspace();await scheduleManager.load();toast('Расписание обновлено');},el);return;}
 if(page==='mailqueue'&&el.dataset.action==='refresh-workspace'){run(async()=>{workspace=await api.getWorkspace();await emailQueueManager.load();},el);return;}
 if(page==='profiles'&&el.dataset.action==='refresh-workspace'){run(async()=>{workspace=await api.getWorkspace();await participationProfiles.refresh();},el);return;}
 if(el.dataset.action==='schedule-availability'){void checkRequestAvailability();return;}
 if(el.dataset.page==='analytics'){run(async()=>{await loadAnalytics();if(!analyticsError)focusReportStart();},el);return;}
 if(el.dataset.page==='feedback'){run(async()=>{page='feedback';await refreshCurrentPage();},el);return;}
 if(el.dataset.page){if(busy)return;page=el.dataset.page;tab='all';search='';paint();if(config.mode==='http')void run(refreshCurrentPage);return;}
 if(el.dataset.tab){tab=el.dataset.tab;paint();return;}
 if(el.dataset.detailTab){detailTab=el.dataset.detailTab;paint();return;}
 if(el.dataset.detail){run(()=>loadDetail(el.dataset.detail,el.dataset.reportTab==='responses'?'responses':'overview'),el);return;}
 const action=el.dataset.action,id=el.dataset.id;if(!action)return;event.preventDefault();
 if(action==='analytics-detail'){run(()=>loadAnalyticsDetail(id),el);return;}
 if(action==='analytics-back'){page=detailAnalyticsOrigin==='profiles'?'profiles':'analytics';detailIsAnalytics=false;paint();focusReportStart();return;}
 if(action==='analytics-reset'){run(()=>loadAnalytics({...defaultAnalyticsFilters}),el);return;}
 if(action==='analytics-retry'){run(()=>loadAnalytics(),el);return;}
 if(action==='analytics-page'){run(async()=>{await loadAnalytics({...analyticsFilters,page:Number(el.dataset.reportPage)});if(!analyticsError)focusReportStart('analytics-requests');},el);return;}
 if(action==='feedback-open'){feedbackForm();return;}
 if(action==='close-modal'){requestCloseModal();return;}if(action==='menu'){const open=document.querySelector('.sidebar').classList.toggle('mobile-open');el.setAttribute('aria-expanded',String(open));return;}
 if(action==='access-login'){if(!busy){accessToken=null;renderLogin();}return;}
 if(action==='access-help'){openModal(`<h2 id="dialog-title">Как получить доступ</h2><p>Для первого входа или восстановления пароля обратитесь к администратору платформы. Он выдаст вам одноразовую ссылку, по которой вы сами установите пароль.</p><p class="field-note">Если срок ссылки истёк, попросите новую. Пароль сообщать администратору не нужно.</p><div class="form-footer">${button('Понятно','close-modal','button primary')}</div>`);return;}
 if(action==='issue-access'){issueAccessPrompt(workspace.users.find(u=>u.id===id));return;}
 if(action==='home'||action==='back'){page=allowedNavigation()[0]?.[0]||'profile';paint();return;}
 if(action==='create'){requestForm();return;}if(action==='edit'){requestForm(detail.request);return;}
 if(action==='responses'){detailTab='responses';paint();return;}
 if(action==='max-link'){maxConsent();return;}
 if(action==='max-unlink'){confirmDialog('Удалить привязку MAX?',workspace.notificationDelivery?.channel==='email'?'Доставка в MAX остановится. Выбранные уведомления по почте продолжат приходить. История в кабинете сохранится.':'Доставка в MAX остановится. Новые уведомления останутся на сайте; почта автоматически не включится. Её можно выбрать отдельно в профиле.','confirm-max-unlink');return;}
 if(action==='demo-settings'){demoSettings();return;}
 if(action==='logout'){run(async()=>{await api.logout();feedbackItems=[];renderLogin();},el);return;}
 if(action==='login'){openModal(`<h2 id="dialog-title">Вход в ПОКЕМОН</h2><p class="modal-intro">Макет формы. Настоящая авторизация пока не подключена.</p><form id="login-form"><label>Email<input type="email" name="email" placeholder="name@university.ru" required autocomplete="off"></label><label>Пароль<input type="password" name="password" required autocomplete="off"></label><div class="form-footer"><button class="button primary" type="submit">Войти</button></div></form>`);return;}
 if(action==='reserve'){confirmDialog(reservationConfirmation.title,reservationConfirmation.text,'confirm-reserve',id,reservationConfirmation.button);return;}
 if(action==='decline'){confirmDialog(declineConfirmation.title,declineConfirmation.text,'confirm-decline',id,declineConfirmation.button);return;}
 if(action==='withdraw'){const reserved=workspace.invitations.find(item=>item.id===id)?.response==='reserved';confirmDialog(reserved?'Выйти из резерва?':'Отменить своё участие?',reserved?'Вы выйдете из очереди запасных. После выхода повторно записаться на эту заявку нельзя.':'Ваше место освободится. После отмены повторно записаться на эту заявку нельзя.','confirm-withdraw',id);return;}
 if(action==='cancel'||action==='complete'){confirmDialog(action==='cancel'?'Отменить заявку?':'Завершить мероприятие?',action==='cancel'?'Набор остановится, приглашения получат статус отмены.':'Мероприятие будет перенесено в архив. Заполненный лимит сам по себе не завершает мероприятие.',`confirm-${action}`,id);return;}
 if(action==='reject'){confirmDialog('Отклонить распространение?','Студенты этой группы не получат приглашение. Решение не перенаправляется другому представителю.','confirm-reject',id);return;}
 if(action==='reset-demo'){confirmDialog('Сбросить демонстрацию?','Все внесённые в этом браузере демонстрационные изменения будут заменены исходными примерами.','confirm-reset');return;}
 if(action==='new-user'||action==='edit-user'){userForm(workspace.users.find(u=>u.id===id));return;}if(action==='new-group'||action==='edit-group'){groupForm(workspace.groups.find(g=>g.id===id));return;}
 run(async()=>{
  if(action==='confirm-issue-access'){const user=workspace.users.find(u=>u.id===id);const result=await api.issueAccess(id);showAccessLink(user,result);return;}
  if(action==='copy-access-link'){if(issuedAccess){try{await navigator.clipboard.writeText(issuedAccess);toast('Ссылка скопирована');}catch{toast('Выделите ссылку в поле и скопируйте её вручную.');}}return;}
  if(action==='refresh-workspace'){await refreshCurrentPage();toast('Данные обновлены');return;}
  if(action==='feedback-refresh'){await loadFeedback();return;}
  if(action==='max-refresh'){workspace=await api.getWorkspace();if(workspace.max.linked)maxCode=null;paint();return;}
  if(action==='notification-channel'){await api.setNotificationChannel(el.dataset.channel);workspace=await api.getWorkspace();paint();toast('Способ получения уведомлений сохранён');return;}
  if(action==='max-toggle'){await api.setMaxNotifications(!workspace.max.notificationsEnabled);workspace=await api.getWorkspace();paint();toast('Настройки уведомлений сохранены');return;}
  if(action==='confirm-max-unlink'){await api.unlinkMax();workspace=await api.getWorkspace();maxCode=null;closeModal();paint();toast('Привязка удалена');return;}
  if(action==='apply-demo'){await api.setActor(document.querySelector('#demo-actor').value);await api.setScenario(document.querySelector('#demo-scenario').value);closeModal();page='requests';tab='all';search='';try{await reload();}catch(e){renderLoadError(e);}return;}
  if(action==='confirm-reset'){await api.reset();actors=await api.getDemoActors();page='requests';closeModal();await reload();toast('Демонстрационные данные восстановлены');return;}
  if(action==='retry'){try{await reload();}catch(e){renderLoadError(e);}return;}
  if(['approve','confirm-reject'].includes(action)){await api.decideGroup(id,action==='approve'?'approved':'rejected');closeModal();await reload();toast(action==='approve'?'Рассылка группе разрешена':'Рассылка группе отклонена');return;}
  const participationCommand=invitationCommand(action);
  if(participationCommand){
   let result;
   try{result=await api.respondInvitation(id,participationCommand);}
   catch(error){
    if(['EVENT_STARTED','EVENT_ENDED'].includes(error.code)){
     closeModal();await reload();toast(error.code==='EVENT_STARTED'?'Мероприятие уже началось. Запись и отмена участия закрыты.':'Мероприятие уже закончилось. Ответы больше не принимаются.');return;
    }
    if(action!=='accept'||error.code!=='CAPACITY_FULL')throw error;
    closeModal();await reload();
    if(workspace.invitations.find(item=>item.id===id)?.allowedActions.includes('reserve'))confirmDialog(reservationConfirmation.title,reservationConfirmation.text,'confirm-reserve',id,reservationConfirmation.button);
    else toast('Список приглашений обновлён. Проверьте доступные действия.');
    return;
   }
   closeModal();await reload();
   toast(result.response==='reserved'?`Вы в резерве${Number.isInteger(result.reservationPosition)?`. Место в очереди: ${result.reservationPosition}`:''}.`:result.response==='accepted'?'Ваше участие подтверждено':participationCommand==='decline'?'Отказ сохранён. Повторная запись на эту заявку недоступна.':'Вы вышли из заявки. Повторная запись недоступна.');return;
  }
  if(action==='confirm-cancel'||action==='confirm-complete'){await api.changeLifecycle(id,action==='confirm-cancel'?'cancel':'complete');closeModal();workspace=await api.getWorkspace();await loadDetail(id);toast('Состояние заявки обновлено');}
 },el);
});
document.addEventListener('change',event=>{if(scheduleManager.handleChange(event))return;const el=event.target;if(el.name==='audience')updateAudience();if(['startsAt','endsAt'].includes(el.name)){availabilitySequence++;const target=document.querySelector('#schedule-availability-result');if(target)target.innerHTML='<p class="field-note">Время изменено. Проверьте доступность заново.</p>';}if(el.id==='status-filter'){status=el.value;document.querySelector('#results').innerHTML=requestResults();setProgress();}if(el.id==='date-filter'){dateFilter=el.value;document.querySelector('#results').innerHTML=requestResults();setProgress();}if(el.id==='response-group'){responseGroup=el.value;paint();}if(el.id==='response-filter'){responseFilter=el.value;paint();}});
function setProgress(){for(const el of document.querySelectorAll('[data-progress]'))el.style.width=`${el.dataset.progress}%`;}
document.addEventListener('input',event=>{if(scheduleManager.handleInput(event))return;const el=event.target;if(el.id==='response-search'){const pos=el.selectionStart;responseSearch=el.value;paint();const field=document.querySelector('#response-search');field.focus();field.setSelectionRange(pos,pos);return;}if(el.id==='search'){search=el.value;document.querySelector('#results').innerHTML=requestResults();setProgress();}if(el.id==='group-search')filterRequestGroups(el.closest('#group-picker'),el.value);if(el.id==='admin-search'){const pos=el.selectionStart;search=el.value;paint();const field=document.querySelector('#admin-search');field.focus();field.setSelectionRange(pos,pos);}});
document.addEventListener('submit',event=>{if(scheduleManager.handleSubmit(event)||emailQueueManager.handleSubmit(event)||participationProfiles.handleSubmit(event))return;event.preventDefault();const form=event.target,submit=form.querySelector('[type="submit"]');if(form.id==='analytics-filter-form'){const filters=Object.fromEntries(new FormData(form));run(()=>loadAnalytics({...filters,page:1}),submit);return;}if(form.id==='access-form'){void submitAccess(form);return;}if(form.id==='login-form'&&config.mode==='http'){void submitLogin(form);return;}if(form.id==='login-form'){form.reset();toast('Это макет. Для просмотра кабинетов используйте переключатель демонстрационных пользователей.');closeModal();return;}
 run(async()=>{const f=new FormData(form),id=form.dataset.id;
  if(form.id==='feedback-form'){await api.submitFeedback({kind:f.get('kind'),rating:f.get('rating')===''?null:Number(f.get('rating')),message:f.get('message'),context:f.get('context')});closeModal();toast('Спасибо! Ваш отзыв сохранён и доступен администратору.');return;}
  if(form.id==='max-link-form'){maxCode=await api.createMaxCode(f.has('consent'));closeModal();page='profile';paint();return;}
  if(form.id==='request-form'){
    const data={title:f.get('title'),description:f.get('description'),location:f.get('location'),limit:f.get('limit')===''?null:Number(f.get('limit'))};
    let result;if(id)result=await api.updateRequest(id,data);else result=await api.createRequest({...data,type:f.get('type'),startsAt:f.get('startsAt')+':00+11:00',endsAt:f.get('endsAt')+':00+11:00',audience:f.get('audience'),groupIds:f.getAll('groupIds'),demoSchedule:f.has('demoSchedule')});
    closeModal();workspace=await api.getWorkspace();await loadDetail(result.id);toast(id?'Изменения сохранены':'Заявка создана и ожидает согласований');
  }else if(form.id==='user-form'){const saved=await api.saveUser({id:id||undefined,name:f.get('name'),email:f.get('email'),groupId:f.get('groupId')||null,roles:f.getAll('roles')});if(config.mode==='demo')actors=await api.getDemoActors();closeModal();await reload();toast('Пользователь сохранён');if(!id&&config.mode==='http')issueAccessPrompt(saved);}
  else if(form.id==='group-form'){await api.saveGroup({id:id||undefined,name:f.get('name'),faculty:f.get('faculty'),curatorId:f.get('curatorId')||null,leaderId:f.get('leaderId')||null});closeModal();await reload();toast(id?'Группа сохранена':'Черновик группы создан. Добавьте студентов и назначьте старосту.');}
 },submit);
});
function renderLoadError(error){if(error.code==='UNAUTHORIZED'){renderLogin();return;}app.innerHTML=`<main class="initial-loading"><div class="error-symbol">${icon('info')}</div><h1>Не удалось загрузить кабинет</h1><p>${esc(error.message)}</p>${button('Повторить попытку','retry','button primary')}</main>`;}
function takeAccessFromAddress(){
 const incoming=readAccessFragment(location.hash);
 if(incoming.present)history.replaceState(null,'',location.pathname+location.search);
 return incoming;
}
async function initialize(){
 try {
  const incomingAccess=takeAccessFromAddress();
  api=await createDataSource(config);
  if(incomingAccess.present){accessToken=incomingAccess.token;renderAccessPage();}
  else{if(config.mode==='demo')actors=await api.getDemoActors();await reload();}
 }catch(error){renderLoadError(error);}
 window.dispatchEvent(new Event('pokemon:ready'));
}
window.addEventListener('hashchange',()=>{
 const incoming=takeAccessFromAddress();if(!incoming.present)return;
 if(busy){toast('Дождитесь завершения текущего действия, затем откройте ссылку доступа ещё раз.');return;}
 if(document.querySelector('#modal').open){toast('Сначала закройте текущую форму, затем откройте ссылку доступа ещё раз.');return;}
 accessToken=incoming.token;renderAccessPage();
});

// Серверный вход использует ту же сессию, что и все запросы API.
function renderAuthScreen(content){
 authView=true;maxCode=null;
 app.innerHTML=`<main class="auth-page" id="main" tabindex="-1">
  <section class="auth-identity" aria-labelledby="auth-intro-title">
   <div class="brand auth-brand"><span class="brand-symbol" aria-hidden="true">П<span></span></span><span>ПОКЕМОН<small>университет вместе</small></span></div>
   <div class="auth-intro"><p class="auth-eyebrow">ЗАЯВКИ И МЕРОПРИЯТИЯ</p><h2 id="auth-intro-title">Общее дело начинается с людей.</h2><p class="auth-description">Находите помощь, собирайте участников и следите за ответами в одном пространстве.</p>
    <ol class="auth-journey"><li><span>01</span>Заявка о помощи или мероприятии</li><li><span>02</span>Согласование с представителем группы</li><li><span>03</span>Добровольное участие студентов</li></ol>
   </div>
   <p class="auth-tagline">Для тех, кто организует.<br>И тех, кто готов помочь.</p>
  </section>
  <section class="auth-access" aria-labelledby="auth-login-title"><div class="auth-form-wrap">${content}</div></section>
 </main>`;
}
function renderLogin(message='',email=''){
 accessToken=null;
 renderAuthScreen(`<p class="auth-eyebrow">ЛИЧНЫЙ КАБИНЕТ</p><h1 id="auth-login-title">Вход в платформу</h1><p class="auth-form-intro">Войдите, чтобы увидеть свои заявки и приглашения.</p>
   <form id="login-form" class="auth-form" aria-describedby="auth-access-note${message?' login-error':''}">
    <p class="auth-error" id="login-error" role="alert" aria-live="polite" aria-atomic="true" ${message?'':'hidden'}>${esc(message)}</p>
    <label for="login-email">Email<input id="login-email" name="email" type="email" required autocomplete="username" autocapitalize="none" spellcheck="false" placeholder="name@example.ru" value="${esc(email)}"></label>
    <label for="login-password">Пароль<input id="login-password" name="password" type="password" required autocomplete="current-password" placeholder="Введите пароль"></label>
    <button class="button primary auth-submit" type="submit">Войти</button>
   </form>
   ${button('Не получается войти?','access-help','text-button auth-help')}
   <p class="auth-access-note" id="auth-access-note">Доступ предоставляет администратор платформы.</p>
 `);
}
function renderAccessPage(){
 if(!accessToken||config.mode!=='http'){
  accessToken=null;
  renderAuthScreen(`<p class="auth-eyebrow">ДОСТУП К ПЛАТФОРМЕ</p><h1 id="auth-login-title">Ссылка недействительна</h1><p class="auth-form-intro">Проверьте, что скопировали ссылку целиком. Если срок действия истёк, попросите администратора выдать новую.</p><div class="auth-form">${button('Перейти ко входу','access-login','button primary auth-submit')}</div>`);return;
 }
 renderAuthScreen(`<p class="auth-eyebrow">ПЕРВЫЙ ВХОД И ВОССТАНОВЛЕНИЕ</p><h1 id="auth-login-title">Установите пароль</h1><p class="auth-form-intro">Задайте пароль для своей учётной записи. После сохранения войдите с ним и своим email.</p><form id="access-form" class="auth-form" aria-describedby="access-note"><p id="access-error" class="auth-error" role="alert" tabindex="-1" hidden></p><label for="access-password">Новый пароль<input id="access-password" name="password" type="password" required minlength="12" maxlength="72" autocomplete="new-password" aria-describedby="access-note"></label><label for="access-password-repeat">Повторите пароль<input id="access-password-repeat" name="confirmation" type="password" required minlength="12" maxlength="72" autocomplete="new-password"></label><p class="field-note" id="access-note">Не менее 12 символов. Можно использовать длинную фразу, которую легко запомнить.</p><button class="button primary auth-submit" type="submit">Сохранить пароль</button></form>${button('Вернуться ко входу','access-login','text-button auth-help')}<p class="auth-access-note">Ссылка одноразовая. После установки пароля прежние сеансы этой учётной записи завершатся.</p>`);
}
async function submitAccess(form){
 if(busy)return;
 const values=new FormData(form),password=values.get('password'),problem=passwordError(password,values.get('confirmation'));
 const holder=form.querySelector('#access-error');
 const report=message=>{holder.textContent=message;holder.hidden=false;holder.focus();};
 if(problem){report(problem);return;}
 const submit=form.querySelector('[type="submit"]');busy=true;submit.disabled=true;
 try{
  await api.completeAccess(accessToken,password);accessToken=null;workspace=null;detail=null;feedbackItems=[];
  renderAuthScreen(`<p class="auth-eyebrow">ДОСТУП ГОТОВ</p><h1 id="auth-login-title">Пароль установлен</h1><p class="auth-form-intro">Теперь войдите в платформу со своим email и новым паролем.</p><div class="auth-form">${button('Перейти ко входу','access-login','button primary auth-submit')}</div>`);
 }catch(error){
  const fields=Object.values(error.fields||{}).flat().filter(value=>typeof value==='string');
  report(fields.length?fields.join(' '):error.message||'Не удалось сохранить пароль.');
  if(error.code==='NETWORK_ERROR')report('Сохранение не подтверждено. Попробуйте войти с новым паролем; если не получится, используйте ссылку ещё раз или попросите новую.');
 }finally{busy=false;if(submit.isConnected)submit.disabled=false;}
}
async function submitLogin(form){
 const submit=form.querySelector('[type="submit"]');submit.disabled=true;
 const values=new FormData(form);
 try{
  await api.login(values.get('email'),values.get('password'));
  page='requests';tab='all';search='';status='';dateFilter='';detail=null;await reload();
 }catch(error){
  if(error.code==='INVALID_CREDENTIALS'||error.code==='CSRF_FAILED'||error.code==='TOO_MANY_ATTEMPTS')renderLogin(error.message,values.get('email'));
  else renderLoadError(error);
 }finally{submit.disabled=false;}
}

void initialize();
