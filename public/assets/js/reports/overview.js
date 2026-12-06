/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module reports/overview.js
 */

import { number, percent, reportCounts, historyNote, groupLabels, studentLabels } from "./model.js";
import { esc } from "../ui.js";
/**
 * Отрисовывает данные группы.
 * @param {Object} request Заявка с временем, лимитом и жизненным циклом.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
 */
export function renderCompactGroupDecisions(request) {
  const counts = request.groupDecisionCounts,
    active = request.lifecycle === 'active';
  if (!counts) return `<p class="report-card-decisions-fallback">Рассылку разрешили ${number(request.approvalsCount)} из ${number(request.groupsCount)} групп. Остальные решения — в подробном отчёте.</p>`;
  return `<div class="report-card-decisions" aria-label="Согласования групп">${[['pending', active ? 'Ожидают' : 'Без решения', active ? 'Группы, которые ещё не приняли решение' : 'Группы, для которых решение не принято'], ['approved', 'Разрешили', 'Группы, разрешившие рассылку'], ['rejected', 'Отклонили', 'Группы, отклонившие рассылку']].map(([key, label, title]) => `<span class="${key}" title="${title}"><strong>${number(counts[key])}</strong><small>${label}</small></span>`).join('')}</div>`;
}
/**
 * Строит подписанную составную полосу чисел по состояниям без деления на ноль.
 * @param {Object} counts Числа ответов по отдельным состояниям.
 * @param {Array<Array<string>>} states Пары код/подпись для частей диаграммы.
 * @param {string} label Понятная подпись элемента интерфейса.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function stackBar(counts, states, label) {
  const total = number(counts.total);
  return `<div class="report-stack" role="img" aria-label="${esc(label)}: ${states.map(([key, text]) => `${esc(text)} — ${number(counts[key])}`).join('; ')}">${total ? states.map(([key]) => number(counts[key]) ? `<span class="report-segment ${key}" data-progress="${number(counts[key]) / total * 100}"></span>` : '').join('') : '<span class="report-segment empty"></span>'}</div>`;
}
/**
 * Формирует компактную либо полную карточку сводки с легендой состояний.
 * @param {string} title Заголовок элемента интерфейса.
 * @param {Object} counts Числа ответов по отдельным состояниям.
 * @param {Array<Array<string>>} states Пары код/подпись для частей диаграммы.
 * @param {string} note Пояснение к карточке сводки.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function summaryPanel(title, counts, states, note = '') {
  return `<section class="report-summary">
<div class="report-section-heading">
<h2>${esc(title)}</h2><span>Всего: <strong>${number(counts.total)}</strong></span></div>
<div class="report-kpis ${states.length === 4 ? 'four' : ''}">${states.map(([key, label]) => `<div class="report-kpi ${key}"><span>${esc(label)}</span><strong>${number(counts[key])}</strong><small>${percent(counts[key], number(counts.total))}% от общего числа</small></div>`).join('')}</div>${stackBar(counts, states, title)}${note ? `<p class="report-note">${esc(note)}</p>` : ''}</section>`;
}
/**
 * Разделяет решения групп, основные согласия, резерв и отсутствие ответа в сводке заявки.
 * @param {Object} detail Полный серверный отчёт заявки либо карточки профиля.
 * @param {Object[]} groups Каталог доступных учебных групп.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
 */
export function renderReportOverview(detail, groups = []) {
  const counts = reportCounts(detail),
    limit = detail.request.limit,
    accepted = number(counts.students.accepted),
    active = detail.request.lifecycle === 'active';
  const capacity = limit === null ? 'Лимит участников не установлен.' : `Подтверждено ${accepted} из ${limit} мест. Свободно: ${Math.max(0, limit - accepted)}.`;
  return `${historyNote(active)}<div class="report-summary-grid">${summaryPanel('Согласования групп', counts.groups, groupLabels(active), 'Решение представителя разрешает рассылку группе, но не заменяет согласие студентов.')}${summaryPanel('Ответы студентов', counts.students, studentLabels(active), capacity)}</div>`;
}
