/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module reports/groups.js
 */

import { reportCounts, groupLabels, historyNote, groupLabel, roleLabel } from "./model.js";
import { summaryPanel } from "./overview.js";
import { esc, date, time, emptyState } from "../ui.js";
/**
 * Отрисовывает данные группы.
 * @param {Object} detail Полный серверный отчёт заявки либо карточки профиля.
 * @param {Object[]} groups Каталог доступных учебных групп.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
 */
export function renderGroupsReport(detail, groups = []) {
  const counts = reportCounts(detail).groups,
    active = detail.request.lifecycle === 'active',
    states = groupLabels(active);
  return `${historyNote(active)}${summaryPanel('Согласования групп', counts, states)}<section class="report-detail-section">
<div class="report-section-heading">
<h2>Кто отвечает и какое решение принято</h2></div>
<p class="report-note">Текущий ответственный и человек, принявший решение, показаны отдельно. При наличии куратора решение принимает он, иначе — староста.</p>
<div class="report-group-grid">${(detail.approvals || []).map(group => {
    const label = states.find(([key]) => key === group.decision)?.[1] || group.decision;
    const currentGroup = groups.find(item => item.id === group.groupId),
      currentRole = group.responsibleRole || (currentGroup?.curatorId ? 'curator' : currentGroup?.leaderId ? 'leader' : null);
    return `<article class="report-group-card">
<div class="report-card-heading">
<h3>${esc(group.groupName || groupLabel(detail, groups, group.groupId))}</h3><span class="report-state ${esc(group.decision)}">${esc(label)}</span></div><dl class="report-facts">
<div><dt>Сейчас отвечает</dt><dd>${esc(group.responsibleName || 'Ответственный не назначен')}<small>${group.responsibleName ? esc(roleLabel(currentRole)) : 'Нужно назначение администратора'}</small></dd></div>
<div><dt>Решение принял</dt><dd>${group.decision === 'pending' ? active ? 'Решения ещё нет' : 'Решение не принято' : `${esc(group.decidedByName || 'Имя не зафиксировано')}<small>${esc(roleLabel(group.decidedRole))}</small>`}</dd></div>
<div><dt>Когда принято</dt><dd>${group.decision === 'pending' ? '—' : group.decidedAt ? `${date(group.decidedAt, {
      year: 'numeric'
    })}, ${time(group.decidedAt)}` : 'Дата не зафиксирована'}</dd></div></dl></article>`;
  }).join('')}</div>${!detail.approvals?.length ? emptyState(active ? 'Согласований пока нет' : 'Согласований нет', 'В этой заявке нет согласований учебных групп.') : ''}</section>`;
}
