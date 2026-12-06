/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module reports/responses.js
 */

import { studentLabels, historyNote, reportCounts, groupLabel } from "./model.js";
import { summaryPanel } from "./overview.js";
import { esc, initials } from "../ui.js";
/**
 * Формирует ответы студентов с совместными фильтрами группы, состояния и поиска.
 * @param {Object} detail Полный серверный отчёт заявки либо карточки профиля.
 * @param {Object[]} groups Каталог доступных учебных групп.
 * @param {Object} filters Фильтры списка и параметры серверной пагинации.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
 */
export function renderResponsesReport(detail, groups = [], filters = {}) {
  const group = filters.group || '',
    status = filters.status || '',
    search = filters.search || '',
    query = search.trim().toLocaleLowerCase('ru'),
    active = detail.request.lifecycle === 'active',
    states = studentLabels(active);
  const all = detail.responses || [],
    list = all.filter(item => (!group || item.groupId === group) && (!query || item.name.toLocaleLowerCase('ru').includes(query)));
  const selected = status ? states.filter(([key]) => key === status) : states;
  const groupIds = [...new Set([...(detail.approvals || []).map(item => item.groupId), ...all.map(item => item.groupId)])];
  return `${historyNote(active)}${summaryPanel('Ответы студентов', reportCounts(detail).students, states, 'Сводка относится ко всей заявке. Фильтры ниже изменяют только списки студентов.')}<section class="report-detail-section">
<div class="report-section-heading">
<h2>Студенты и их ответы</h2><span>Всего приглашений: <strong>${all.length}</strong></span></div>
<div class="report-response-filters">
<label>Группа<select id="response-group"><option value="">Все группы</option>${groupIds.map(id => `<option value="${esc(id)}" ${id === group ? 'selected' : ''}>${esc(groupLabel(detail, groups, id))}</option>`).join('')}</select></label>
<label>Ответ<select id="response-filter"><option value="">Все ответы</option>${states.map(([key, label]) => `<option value="${key}" ${key === status ? 'selected' : ''}>${label}</option>`).join('')}</select></label>
<label>Поиск по имени<input type="search" id="response-search" value="${esc(search)}" placeholder="Имя студента" autocomplete="off"></label></div>
<div class="report-response-columns ${status ? 'single' : 'four'}">${selected.map(([key, label]) => {
    const students = list.filter(item => item.response === key);
    if (key === 'reserved') students.sort((a, b) => (a.reservationPosition ?? Number.MAX_SAFE_INTEGER) - (b.reservationPosition ?? Number.MAX_SAFE_INTEGER));
    return `<section class="report-response-column ${key}">
<div class="report-column-heading">
<h3>${label}</h3><strong>${students.length}</strong></div>${students.length ? `<ul class="report-student-list">${students.map(student => `<li><span class="avatar small" aria-hidden="true">${esc(initials(student.name))}</span><span><strong>${esc(student.name)}</strong><small>${esc(groupLabel(detail, groups, student.groupId))}${key === 'reserved' && Number.isInteger(student.reservationPosition) ? ` · место в очереди ${student.reservationPosition}` : ''}</small></span></li>`).join('')}</ul>` : `<p class="report-column-empty">${group || query ? 'Нет совпадений с фильтром.' : active ? 'Таких ответов пока нет.' : 'Таких ответов нет.'}</p>`}</section>`;
  }).join('')}</div>${!all.length ? `<p class="report-note">${active ? 'Приглашений пока нет. Здесь появятся студенты, которым отправлено приглашение после разрешения группы.' : 'Приглашений по этой заявке нет.'}</p>` : ''}</section>`;
}
