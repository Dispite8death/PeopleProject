/**
 * Редактор учебного расписания: отдельная механика.
 * @module schedule/views-settings.js
 */

import { action, messageList, selected, field, WEEKDAYS, checked, labelType } from "./common.js";
import { icon, esc, openModal } from "../ui.js";
import { validateCalendar } from "./validation.js";
import { importCanApply } from "./model.js";
export const scheduleSettingsViews = {
  /**
   * Отрисовывает данные звонков.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
   */
  renderBells() {
    return `<form class="panel schedule-settings" data-schedule-form="bells" novalidate>
<div class="schedule-section-heading">
<div>
<h2>Звонки учебных пар</h2>
<p>Единая сетка времени. Время указано в ${esc(this.settings.timezone)}.</p></div>${action('bell-add', icon('plus') + ' Добавить пару')}</div>
<div class="schedule-bells-head" aria-hidden="true"><span>Номер пары</span><span>Начало</span><span>Окончание</span><span></span></div>${this.settings.bells.map((bell, index) => `<div class="schedule-bell-row">
<label><span class="sr-only">Номер пары, строка ${index + 1}</span><input type="number" min="1" max="20" step="1" value="${esc(bell.period)}" data-schedule-bell="${index}" data-bell-field="period"></label>
<label><span class="sr-only">Начало ${Number.isInteger(Number(bell.period)) && Number(bell.period) > 0 ? 'пары ' + esc(bell.period) : 'пары в строке ' + (index + 1)}</span><input type="time" value="${esc(bell.start)}" data-schedule-bell="${index}" data-bell-field="start"></label>
<label><span class="sr-only">Окончание ${Number.isInteger(Number(bell.period)) && Number(bell.period) > 0 ? 'пары ' + esc(bell.period) : 'пары в строке ' + (index + 1)}</span><input type="time" value="${esc(bell.end)}" data-schedule-bell="${index}" data-bell-field="end"></label>${action('bell-remove', 'Удалить', `data-index="${index}" aria-label="Удалить пару ${esc(bell.period)}"`)}</div>`).join('')}<p class="field-note">Пары не должны пересекаться; номер каждой пары уникален. Сервер не даст удалить звонок, на который ссылаются расписания.</p>
<div class="schedule-savebar">
<p>Изменение времени влияет на подбор для всех групп. Массовая рассылка не запускается.</p>
<div>${action('settings-reset', 'Отменить правки')}<button class="button primary" type="submit" ${this.saving ? 'disabled' : ''}>Сохранить звонки</button></div></div></form>`;
  },
  /**
   * Отрисовывает данные календаря недель.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
   */
  renderCalendar() {
    const settings = this.settings,
      alternating = settings.weekMode === 'alternating';
    return `<form class="panel schedule-settings" data-schedule-form="calendar" novalidate>
<div class="schedule-section-heading">
<div>
<h2>Календарь учебных недель</h2>
<p>Одна опорная неделя задаёт непрерывное чередование. Отдельный календарь на каждую дату заполнять не нужно.</p></div></div>
<div class="schedule-fields">
<label>Режим недель<select data-schedule-setting="weekMode"><option value="alternating"${selected(alternating)}>Числитель / знаменатель</option><option value="single"${selected(!alternating)}>Без чередования</option></select></label>
<label>Часовой пояс${field('timezone', settings.timezone, 'placeholder="Asia/Magadan"')}</label></div>${alternating ? `<div class="schedule-fields">
<label>Понедельник опорной недели${field('anchorDate', settings.anchorDate || '', 'type="date" required')}</label>
<label>Тип опорной недели<select data-schedule-setting="anchorType"><option value="numerator"${selected(settings.anchorType === 'numerator')}>Числитель</option><option value="denominator"${selected(settings.anchorType === 'denominator')}>Знаменатель</option></select></label></div>
<div class="schedule-week-example">${this.renderWeekExample()}</div>` : '<div class="schedule-notice"><p>Все недели одинаковы. Если где-то сохранены разные половины ячеек, сервер предложит сначала объединить их вручную в расписаниях групп. Содержимое не удаляется автоматически.</p></div>'}<div class="schedule-savebar">
<p>Срок действия занятий задаётся отдельно в расписании каждой группы.</p>
<div>${action('settings-reset', 'Отменить правки')}<button class="button primary" type="submit" ${this.saving ? 'disabled' : ''}>Сохранить календарь</button></div></div></form>`;
  },
  /**
   * Показывает пример чередования недель относительно опорного понедельника.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
   */
  renderWeekExample() {
    if (validateCalendar(this.settings).length) return '<p>Выберите понедельник, чтобы увидеть чередование.</p>';
    const date = new Date(this.settings.anchorDate + 'T00:00:00Z');
    return [0, 1, 2, 3].map(index => {
      const start = new Date(date.getTime() + index * 7 * 86400000);
      const type = index % 2 ? this.settings.anchorType === 'numerator' ? 'denominator' : 'numerator' : this.settings.anchorType;
      return `<div><span>С ${esc(new Intl.DateTimeFormat('ru-RU', {
        timeZone: 'UTC',
        day: 'numeric',
        month: 'short'
      }).format(start))}</span><strong>${labelType(type)}</strong></div>`;
    }).join('');
  }
};
