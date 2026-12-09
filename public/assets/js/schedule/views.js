/**
 * Редактор учебного расписания: отдельная механика.
 * @module schedule/views.js
 */
import { scheduleImportViews } from "./views-import.js";
import { scheduleSettingsViews } from "./views-settings.js";
import { scheduleGroupsViews } from "./views-groups.js";
import { action, messageList, selected, field, WEEKDAYS, checked, labelType } from "./common.js";
import { icon, esc, openModal } from "../ui.js";
import { validateCalendar } from "./validation.js";
import { importCanApply } from "./model.js";
export const scheduleViews = {
  /**
   * Формирует редактор расписаний с вкладками группы, звонков, календаря и импорта.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
   */
  render() {
    return `<div class="schedule-manager" aria-busy="${this.loading || this.saving}">
<div class="page-heading">
<div>
<div class="eyebrow">УЧЕБНОЕ ВРЕМЯ</div>
<h1>Расписание</h1>
<p>Занятость групп, звонки и календарь недель. Воскресенье по умолчанию — выходной; занятия по датам учитываются отдельно.</p></div>
<div class="heading-actions">${action('export', icon('file') + ' Экспорт JSON', this.loading || this.saving ? 'disabled' : '')}</div></div>

<div class="schedule-notice">${icon('info')}<p>Импорт и правки не запускают массовую рассылку. Если после публикации запасной участник займёт доступное место, он получит уведомление. Неизвестный день или истёкший срок расписания не считаются свободным временем.</p></div>

<div class="tabs schedule-tabs" role="group" aria-label="Настройки расписания">${[['groups', 'Расписания групп'], ['bells', 'Звонки'], ['calendar', 'Чередование недель']].map(([id, text]) => action('tab', text, `data-tab-id="${id}" aria-pressed="${this.tab === id}" class="${this.tab === id ? 'selected' : ''}"`)).join('')}</div>
   ${this.errors.length ? `<div class="schedule-errors" id="schedule-errors" role="alert" tabindex="-1"><strong>Не удалось сохранить изменения</strong>${messageList(this.errors)}${action('reload', 'Загрузить данные заново')}</div>` : ''}
   ${this.quota ? this.renderQuota() : ''}${this.loading ? '<section class="panel schedule-loading" role="status">Загружаем расписание…</section>' : !this.overview ? `<section class="panel schedule-loading">
<p>Не удалось загрузить настройки расписания.</p>${action('reload', 'Повторить')}</section>` : this.tab === 'bells' ? this.renderBells() : this.tab === 'calendar' ? this.renderCalendar() : this.renderGroups()}
  </div>`;
  },
  /**
   * Показывает справочную квоту либо отсутствие ограничения рядом с расписанием.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
   */
  renderQuota() {
    const q = this.quota;
    if (q.unlimited === true) return `<details class="schedule-quota"><summary>Почтовые уведомления: без суточного ограничения</summary>
<p>За последние ${esc(q.windowHours ?? 24)} часа учтено: <strong>${esc(q.used)}</strong>. В очереди: <strong>${esc(q.pending)}</strong>. Защита от повторов и неизвестных результатов сохраняется.</p></details>`;
    return `<details class="schedule-quota"><summary>Почтовые уведомления: ${esc(q.used)} из ${esc(q.limit)} за последние ${esc(q.windowHours ?? 24)} часа</summary>
<p>Осталось отправок: <strong>${esc(q.remaining)}</strong>. В очереди: <strong>${esc(q.pending)}</strong>${q.deferred ? `, отложено из-за лимита: <strong>${esc(q.deferred)}</strong>` : ''}. Лишние письма остаются в очереди.${q.nextAvailableAt ? ` Ближайшее освобождение лимита: ${esc(new Intl.DateTimeFormat('ru-RU', {
      timeZone: 'Asia/Magadan',
      day: 'numeric',
      month: 'short',
      hour: '2-digit',
      minute: '2-digit'
    }).format(new Date(q.nextAvailableAt)))}.` : ''}</p></details>`;
  }
};
Object.assign(scheduleViews, scheduleGroupsViews, scheduleSettingsViews, scheduleImportViews);
