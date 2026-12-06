/**
 * Редактор учебного расписания: отдельная механика.
 * @module schedule/availability.js
 */

import { esc } from "../ui.js";
/**
 * Разделяет результаты подбора на свободные, занятые и неизвестные группы.
 * @param {Object} result Ответ операции API с текущими данными.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
 */
export function renderAvailability(result) {
  const labels = {
      free: 'Свободны',
      busy: 'Есть занятия',
      unknown: 'Нет надёжных данных'
    },
    groups = result.groups || [],
    free = groups.filter(group => group.status === 'free' && Number(group.availableStudents) > 0);
  return `<div class="schedule-availability-summary"><strong>${free.length ? `Подходящих групп: ${free.length}` : 'Подходящих групп не найдено'}</strong>
<p>В подбор попадают только группы с подтверждённым свободным временем. Проверка не создаёт заявку и не отправляет уведомления.</p></div>${['free', 'busy', 'unknown'].map(status => {
    const rows = groups.filter(group => group.status === status);
    return rows.length ? `<details class="schedule-availability-group ${status}" ${status === 'free' ? 'open' : ''}><summary>${labels[status]} · ${rows.length}</summary>
<ul>${rows.map(group => `<li><strong>${esc(group.name)}</strong><span>${status === 'free' ? `Доступно студентов: ${esc(group.availableStudents ?? 0)} из ${esc(group.totalStudents ?? 0)}` : esc(group.reason || labels[status])}</span></li>`).join('')}</ul></details>` : '';
  }).join('')}${!groups.length ? '<p class="field-note">Нет действующих групп для проверки.</p>' : ''}`;
}
