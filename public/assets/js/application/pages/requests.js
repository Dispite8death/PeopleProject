/**
 * Представление раздела кабинета.
 * @module application/pages/requests.js
 */

import { applicationState, application } from "../context.js";
import { organizerSummary, renderCompactGroupDecisions } from "../../reports-ui.js";
import { icon, esc, localDateTime, emptyState, badge, date, time } from "../../ui.js";
import { statusNames, responseNames } from "../../domain.js";
import { renderInvitationParticipation } from "../../invitation-ui.js";
/**
 * Показывает заявки организатора, сводку набора и фильтры.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function requestsPage() {
  const list = applicationState.workspace.requests,
    totals = organizerSummary(list);
  return `${application.pageHeader('КАБИНЕТ ОРГАНИЗАТОРА', 'Мои заявки', 'Собирайте команды для мероприятий и находите помощь в делах университета.', application.button(icon('plus') + ' Создать заявку', 'create', 'button primary'))}

<section class="stats-grid organizer-stats" aria-label="Обзор заявок">${[[totals.active, 'Активные заявки', 'file', 'В работе прямо сейчас'], [totals.open, 'Открытый набор', 'users', 'Ждём новых участников'], [totals.awaitingApprovals, 'На согласовании', 'clock', 'У представителей групп'], [totals.accepted, 'Участий подтверждено', 'check', 'В активных заявках'], [totals.reserved, 'В резерве', 'clock', 'В активных заявках · без основного места']].map(([n, label, i, note]) => `<article class="stat">
<div class="stat-top"><span>${label}</span><span class="stat-icon ${i}">${icon(i)}</span></div><strong>${n.toString().padStart(2, '0')}</strong><small>${note}</small></article>`).join('')}</section>

<div class="section-title">
<h2>Ваши инициативы <span>${list.length}</span></h2><span class="muted">Всё важное — в одном месте</span></div>

<div class="toolbar">
<div class="tabs" role="group" aria-label="Состояние заявок">${[['all', 'Все заявки'], ['active', 'Активные'], ['archive', 'Архив']].map(([id, label]) => `<button class="${applicationState.tab === id ? 'selected' : ''}" data-tab="${id}" aria-pressed="${applicationState.tab === id}">${label}${id === 'all' ? ` <span>${list.length}</span>` : ''}</button>`).join('')}</div>
<div class="filters">
<label class="search-field">${icon('search')}<input id="search" placeholder="Поиск по названию" value="${esc(applicationState.search)}" aria-label="Поиск заявок"></label><select id="status-filter" aria-label="Статус заявки"><option value="">Все статусы</option>${Object.entries(statusNames).map(([id, label]) => `<option value="${id}" ${applicationState.status === id ? 'selected' : ''}>${label}</option>`).join('')}</select>
<label class="date-filter"><span class="sr-only">Начиная с даты</span><input id="date-filter" type="date" value="${esc(applicationState.dateFilter)}" aria-label="Начиная с даты"></label></div></div>

<section class="request-grid" id="results" aria-label="Список заявок">${requestResults()}</section>

<div class="bottom-note">${icon('info')} Согласие представителя группы разрешает рассылку. Каждый студент решает об участии самостоятельно.</div>`;
}
/**
 * Фильтрует заявки по выбранному состоянию, названию и дате.
 * @returns {Object[]} Заявки текущего автора, прошедшие фильтры интерфейса.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function requestResults() {
  const list = applicationState.workspace.requests.filter(e => (applicationState.tab === 'all' || (applicationState.tab === 'active' ? e.lifecycle === 'active' : e.lifecycle !== 'active')) && (!applicationState.status || e.status === applicationState.status) && e.title.toLowerCase().includes(applicationState.search.toLowerCase()) && (!applicationState.dateFilter || localDateTime(e.startsAt).slice(0, 10) >= applicationState.dateFilter));
  return list.length ? list.map(requestCard).join('') : emptyState('Пока нет заявок', 'Создайте первую заявку или измените условия поиска.', application.button(icon('plus') + ' Создать заявку', 'create', 'button primary'));
}
/**
 * Отрисовывает одну заявку, набор, резерв и переход к ответам.
 * @param {Object} e Заявка с временем, набором и разрешёнными действиями.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function requestCard(e) {
  const ratio = e.limit ? Math.min(100, e.participantCount / e.limit * 100) : Math.min(100, e.participantCount * 10);
  return `<article class="request-card ${e.lifecycle !== 'active' ? 'archived' : ''}">
<div class="card-top"><span class="type-label ${e.type}">${icon(e.type === 'help' ? 'spark' : 'calendar')}${e.type === 'help' ? 'Помощь' : 'Мероприятие'}</span>${badge(e.status, statusNames[e.status])}</div>
<h3><button data-detail="${esc(e.id)}">${esc(e.title)}</button></h3>
<p class="card-description">${esc(e.description)}</p>
<div class="card-meta"><span>${icon('calendar')}${date(e.startsAt)} <i>·</i> ${time(e.startsAt)}–${time(e.endsAt)}</span><span>${icon('pin')}${esc(e.location || 'Место уточняется')}</span></div>
<div class="participation-line"><span>Участники</span><strong>${e.participantCount}<span>${e.limit === null ? ' · без ограничения' : ` / ${e.limit}`}</span></strong></div>
<p class="field-note">В резерве: <strong>${Number.isInteger(e.reservedCount) ? e.reservedCount : 0}</strong></p>
<div class="progress-track"><span class="progress-fill ${e.status === 'full' ? 'full' : ''}" data-progress="${ratio}"></span></div>${renderCompactGroupDecisions(e)}<div class="card-footer report-card-footer"><button class="text-button" data-detail="${esc(e.id)}" data-report-tab="responses">Ответы студентов</button><button class="text-button" data-detail="${esc(e.id)}">Подробнее ${icon('arrow')}</button></div></article>`;
}
/**
 * Показывает согласования групп отдельно от решений студентов.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function approvalsPage() {
  const pending = applicationState.workspace.approvals.filter(a => a.decision === 'pending' && a.request.lifecycle === 'active');
  const history = applicationState.workspace.approvals.filter(a => a.decision !== 'pending' || a.request.lifecycle !== 'active');
  return `${application.pageHeader('КАБИНЕТ ПРЕДСТАВИТЕЛЯ', 'Согласования групп', 'Разрешайте распространение приглашений среди студентов ваших групп.')}

<div class="notice soft">${icon('info')}<div><strong>Вы разрешаете рассылку, а не записываете группу</strong>
<p>Студенты получат приглашение после вашего согласия и ответят сами. При наличии куратора решение принимает только он.</p></div></div>

<div class="tabs section-tabs"><button data-tab="all" class="${applicationState.tab === 'all' ? 'selected' : ''}">Входящие <span>${pending.length}</span></button><button data-tab="history" class="${applicationState.tab === 'history' ? 'selected' : ''}">История решений <span>${history.length}</span></button></div>

<div class="approval-list">${(applicationState.tab === 'history' ? history : pending).map(a => `<article class="panel approval-card">
<div class="approval-date"><strong>${date(a.request.startsAt, {
    month: undefined
  })}</strong><span>${date(a.request.startsAt, {
    day: undefined,
    month: 'short'
  })}</span></div>
<div class="approval-main">
<div class="card-top"><span class="type-label ${a.request.type}">${a.request.type === 'help' ? 'Помощь' : 'Мероприятие'}</span><span class="group-chip">${esc(application.nameOfGroup(a.groupId))}</span></div>
<h3><button class="title-button" data-detail="${esc(a.requestId)}">${esc(a.request.title)}</button></h3>
<p>${esc(a.request.description)}</p>
<div class="inline-meta"><span>${icon('clock')}${time(a.request.startsAt)}–${time(a.request.endsAt)}</span><span>${icon('pin')}${esc(a.request.location || 'Место уточняется')}</span></div>${a.scheduleAvailability && a.scheduleAvailability.status !== 'free' ? `<p class="schedule-invitation-note">${icon('calendar')}${esc(a.scheduleAvailability.reason || 'Свободное время по расписанию пока не подтверждено.')}</p>` : ''}</div>
<div class="approval-actions">${a.allowedActions.some(action => ['approve', 'reject'].includes(action)) ? `${a.allowedActions.includes('approve') ? application.button(icon('check') + ' Разрешить рассылку', 'approve', 'button primary', `data-id="${esc(a.id)}"`) : ''}${a.allowedActions.includes('reject') ? application.button('Отклонить', 'reject', 'button secondary', `data-id="${esc(a.id)}"`) : ''}` : badge(a.decision, a.decision === 'approved' ? 'Рассылка разрешена' : a.decision === 'rejected' ? 'Рассылка отклонена' : 'Заявка закрыта')}</div></article>`).join('') || emptyState('Всё разобрано', applicationState.tab === 'history' ? 'Здесь появятся принятые решения.' : 'Новых заявок на согласование пока нет.')}</div>`;
}
/**
 * Показывает личные приглашения либо подтверждённые участия и резерв.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function invitationsPage() {
  const list = applicationState.workspace.invitations.filter(i => applicationState.page !== 'participation' || ['accepted', 'reserved'].includes(i.response));
  return `${application.pageHeader('КАБИНЕТ СТУДЕНТА', applicationState.page === 'participation' ? 'Мои мероприятия' : 'Приглашения', applicationState.page === 'participation' ? 'Подтверждённые участия и ваши места в резерве.' : 'Выбирайте университетские дела, в которых хотите участвовать.')}

<div class="notice soft">${icon('calendar')}<div><strong>Ваше участие — ваше решение</strong>
<p>Время указано по Магадану. Если основные места заняты, можно отдельно подтвердить резерв. До начала мероприятия подходящий участник очереди займёт освободившееся место автоматически. Записаться, выйти из резерва или отменить участие можно только до начала.</p></div></div>

<section class="request-grid student-grid">${list.map(i => `<article class="request-card">
<div class="card-top"><span class="type-label ${i.request.type}">${icon(i.request.type === 'help' ? 'spark' : 'calendar')}${i.request.type === 'help' ? 'Помощь' : 'Мероприятие'}</span>${badge(i.state, responseNames[i.state])}</div>
<h3><button data-detail="${esc(i.requestId)}">${esc(i.request.title)}</button></h3>
<p class="card-description">${esc(i.request.description)}</p>
<div class="card-meta"><span>${icon('calendar')}${date(i.request.startsAt)} · ${time(i.request.startsAt)}–${time(i.request.endsAt)}</span><span>${icon('pin')}${esc(i.request.location || 'Место уточняется')}</span></div>${i.scheduleAvailability && i.scheduleAvailability.status !== 'free' ? `<p class="schedule-invitation-note">${icon('calendar')}${esc(i.scheduleAvailability.reason || 'Свободное время по расписанию пока не подтверждено.')}</p>` : ''}${renderInvitationParticipation(i)}</article>`).join('') || emptyState(applicationState.page === 'participation' ? 'Планов пока нет' : 'Новых приглашений нет', applicationState.page === 'participation' ? 'Здесь появятся подтверждённые участия и записи в резерв.' : 'Когда представитель группы разрешит рассылку, вы увидите приглашение.')}</section>`;
}
Object.assign(application, {
  requestsPage,
  requestResults,
  requestCard,
  approvalsPage,
  invitationsPage
});
