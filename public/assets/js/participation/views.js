/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module participation/views.js
 */

import { count, action, PROFILE_RESPONSES, decisions, recordDate } from "./common.js";
import { icon, esc, initials } from "../ui.js";
/**
 * Отдельно показывает согласия, отказы, отсутствие ответа и резерв.
 * @param {Object} summary Полная серверная сводка; не пересчитывается по одной странице.
 * @param {boolean} compact Использовать компактную форму сводки.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
 */
export function renderParticipationCounts(summary = {}, compact = false) {
  const total = count(summary.total),
    withdrawn = count(summary.withdrawn);
  const states = [['accepted', 'Согласия'], ['declined', 'Отказы'], ['pending', 'Без ответа'], ['reserved', 'Резерв']];
  return `<div class="participation-counts ${compact ? 'compact' : ''}" aria-label="Ответы студентов">${states.map(([key, label]) => `<div class="participation-count ${key}"><span>${label}</span><strong>${count(summary[key])}</strong>${key === 'declined' ? `<small>из них отменили участие: ${withdrawn}</small>` : ''}</div>`).join('')}</div>${compact ? '' : `<p class="participation-count-note">Всего приглашений на завершённые заявки: <strong>${total}</strong>. Резерв учитывается отдельно от согласий и отсутствия ответа.</p>`}`;
}
/**
 * Показывает решения представителей, не смешивая их с ответами студентов.
 * @param {Object} summary Полная серверная сводка; не пересчитывается по одной странице.
 * @param {boolean} compact Использовать компактную форму сводки.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
 */
export function renderParticipationDecisions(summary = {}, compact = false) {
  return `<div class="participation-decisions ${compact ? 'compact' : ''}" aria-label="Решения представителей групп">${[['approved', 'Разрешено'], ['rejected', 'Отклонено'], ['pending', 'Без решения']].map(([key, label]) => `<div class="${key}"><span>${label}</span><strong>${count(summary[key])}</strong></div>`).join('')}</div>`;
}
/**
 * Отрисовывает краткий профиль студента либо группы.
 * @param {Object} item Запись списка в формате соответствующего API.
 * @param {string} kind Тип профиля или сообщения из разрешённого набора.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
 */
export function renderParticipationCard(item, kind) {
  const group = kind === 'groups',
    summary = item.summary || {},
    name = String(item.name || 'Без имени');
  return `<article class="participation-profile-card">
<div class="participation-card-person"><span class="participation-avatar" aria-hidden="true">${group ? icon('book') : esc(initials(name))}</span>
<div>
<h2><button type="button" data-participation-action="open" data-kind="${kind}" data-id="${esc(item.id)}">${esc(name)}</button></h2>
<p>${group ? esc(item.faculty || 'Учебная группа') : esc(item.currentGroup?.name || 'Текущая группа не указана')}</p></div>${group && item.status === 'draft' ? '<span class="participation-status">Группа-черновик</span>' : !group && item.active === false ? '<span class="participation-status">Учётная запись выключена</span>' : ''}</div>${group ? `<p class="participation-card-label">Ответы студентов · ${count(summary.students?.total)} приглашений</p>${renderParticipationCounts(summary.students, true)}<p class="participation-card-label">Решения представителя · ${count(summary.decisions?.total)} заявок</p>${renderParticipationDecisions(summary.decisions, true)}` : `${renderParticipationCounts(summary, true)}<p class="participation-card-total">${count(summary.total)} приглашений на завершённые заявки</p>`}<div class="participation-card-footer">${action('open', 'Открыть профиль ' + icon('arrow'), `data-kind="${kind}" data-id="${esc(item.id)}"`)}</div></article>`;
}
/**
 * Отрисовывает историю одного завершённого мероприятия.
 * @param {Event} event Событие DOM; стандартное действие может быть отменено.
 * @param {string} kind Тип профиля или сообщения из разрешённого набора.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
 */
export function renderParticipationEvent(event, kind) {
  const student = kind === 'students',
    response = PROFILE_RESPONSES[event.response] || 'Неизвестный ответ',
    decision = event.decision === null ? 'Нет сохранённого согласования' : decisions[event.decision] || 'Неизвестное решение';
  return `<article class="participation-event">
<div class="participation-event-top"><span class="participation-completed">${icon('check')} Завершено</span><span>${event.type === 'help' ? 'Помощь' : 'Мероприятие'}</span></div>
<h3><button type="button" data-participation-action="request" data-id="${esc(event.requestId)}">${esc(event.title || 'Без названия')}</button></h3>
<p class="participation-event-date">${icon('calendar')}${esc(recordDate(event.startsAt))} · Магадан</p>${student ? `<div class="participation-event-bottom"><span class="participation-response ${esc(event.response)}">${esc(response)}</span>${event.group?.id ? `<button type="button" class="text-button" data-participation-action="open" data-kind="groups" data-id="${esc(event.group.id)}">${esc(event.group.name || 'Группа на момент приглашения')}</button>` : '<span>Группа на момент приглашения не указана</span>'}</div>` : `<div class="participation-group-decision"><strong>${esc(decision)}</strong><span>${event.decidedBy?.name ? esc(event.decidedBy.name) + (event.decidedBy.role === 'curator' ? ' · куратор' : event.decidedBy.role === 'leader' ? ' · староста' : '') : 'Ответственное лицо не указано'}</span></div>${renderParticipationCounts(event.students, true)}`}<div class="participation-event-link">${action('request', 'Отчёт мероприятия ' + icon('arrow'), `data-id="${esc(event.requestId)}"`)}</div></article>`;
}
