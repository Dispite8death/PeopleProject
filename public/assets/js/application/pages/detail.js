/**
 * Представление раздела кабинета.
 * @module application/pages/detail.js
 */

import { applicationState, application } from "../context.js";
import { emptyState, esc, icon, date, time, badge } from "../../ui.js";
import { renderReportOverview, renderGroupsReport, renderResponsesReport } from "../../reports-ui.js";
import { statusNames } from "../../domain.js";
/**
 * Отрисовывает карточку заявки с доступными отчётами и действиями.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function detailPage() {
  if (!applicationState.detail) return emptyState('Загружаем заявку…', '');
  const e = applicationState.detail.request,
    own = e.authorId === applicationState.workspace.viewer.id,
    reportVisible = own || applicationState.detailIsAnalytics,
    actions = applicationState.detailIsAnalytics ? [] : e.allowedActions;
  const back = applicationState.detailIsAnalytics ? `<button class="back-link" data-action="analytics-back">← ${applicationState.detailAnalyticsOrigin === 'profiles' ? 'К профилю' : 'К аналитике'}</button>` : '<button class="back-link" data-action="back">← Назад к списку</button>';
  const tabs = reportVisible ? `<div class="tabs section-tabs" role="group" aria-label="Разделы отчёта">${[['overview', 'Краткий обзор'], ['groups', 'Согласования групп'], ['responses', 'Ответы студентов']].map(([id, label]) => `<button data-detail-tab="${id}" class="${applicationState.detailTab === id ? 'selected' : ''}" aria-pressed="${applicationState.detailTab === id}">${label}${id === 'responses' ? ` <span>${applicationState.detail.responses.length}</span>` : ''}</button>`).join('')}</div>` : '';
  const overview = `${reportVisible ? renderReportOverview(applicationState.detail, applicationState.workspace.groups) : ''}<div class="detail-grid">
<section class="panel prose">
<h2>О заявке</h2>
<p class="preserve-lines">${esc(e.description)}</p>
<div class="detail-facts">
<div>${icon('calendar')}<span><small>Когда</small><strong>${date(e.startsAt, {
    year: 'numeric'
  })}, ${time(e.startsAt)} — ${date(e.endsAt)}, ${time(e.endsAt)}</strong></span></div>
<div>${icon('pin')}<span><small>Где</small><strong>${esc(e.location || 'Место уточняется')}</strong></span></div>
<div>${icon('users')}<span><small>Аудитория</small><strong>${{
    all: 'Все группы',
    selected: 'Выбранные группы',
    free: applicationState.config.mode === 'demo' ? 'Свободные по расписанию · демонстрационные данные' : 'Свободные по расписанию'
  }[e.audience]}</strong><span>${e.groupIds.map(id => applicationState.detail.approvals.find(a => a.groupId === id)?.groupName || application.nameOfGroup(id)).map(esc).join(', ')}</span></span></div></div></section>
<aside class="panel detail-aside">
<h2>Команда заявки</h2>
<div class="large-count">${e.participantCount}<small>${e.limit === null ? 'без ограничения' : `/ ${e.limit}`}</small></div>
<p>участий подтверждено</p>
<p>В резерве: <strong>${Number.isInteger(e.reservedCount) ? e.reservedCount : 0}</strong></p>${e.needsRefill && e.lifecycle === 'active' && e.recruitment !== 'full' ? '<div class="notice compact">Есть свободные места после отмены участия. Подходящие участники резерва записываются автоматически.</div>' : ''}<div class="aside-divider"></div><strong>${e.approvalsCount} из ${e.groupsCount} групп</strong>
<p>разрешили распространение</p>${reportVisible ? application.button('Посмотреть ответы ' + icon('arrow'), 'responses', 'button secondary') : ''}</aside></div>${actions.some(a => ['cancel', 'complete'].includes(a)) ? `<div class="lifecycle-actions">${actions.includes('complete') ? application.button('Завершить мероприятие', 'complete', 'button secondary', `data-id="${esc(e.id)}"`) : ''}${actions.includes('cancel') ? application.button('Отменить заявку', 'cancel', 'button danger-quiet', `data-id="${esc(e.id)}"`) : ''}</div>` : ''}`;
  return `${back}${application.pageHeader(e.type === 'help' ? 'ЗАЯВКА О ПОМОЩИ' : 'МЕРОПРИЯТИЕ', esc(e.title), `Автор: ${esc(applicationState.detail.author)} · ${esc(date(e.startsAt, {
    year: 'numeric'
  }))}`, actions.includes('edit') ? application.button('Редактировать', 'edit', 'button secondary', `data-id="${esc(e.id)}"`) : '')}<div class="detail-summary">${badge(e.status, statusNames[e.status])}<span>${icon('users')}${e.participantCount} ${e.limit === null ? 'участников · без ограничения' : `из ${e.limit} мест`}</span><span>${icon('clock')}${time(e.startsAt)}–${time(e.endsAt)} · UTC+11</span></div>${applicationState.detailIsAnalytics ? '<p class="report-read-only">Административный отчёт · только просмотр. Действия с заявкой доступны её автору в личном кабинете.</p>' : ''}${tabs}${applicationState.detailTab === 'groups' && reportVisible ? groupsReport() : applicationState.detailTab === 'responses' && reportVisible ? responsesReport() : overview}`;
}
/**
 * Строит отчёт о решениях представителей групп.
 * @returns {string} HTML решений представителей групп.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function groupsReport() {
  return renderGroupsReport(applicationState.detail, applicationState.workspace.groups);
}
/**
 * Строит список ответов студентов с текущими фильтрами.
 * @returns {string} HTML ответов студентов.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function responsesReport() {
  return renderResponsesReport(applicationState.detail, applicationState.workspace.groups, {
    group: applicationState.responseGroup,
    status: applicationState.responseFilter,
    search: applicationState.responseSearch
  });
}
Object.assign(application, {
  detailPage,
  groupsReport,
  responsesReport
});
