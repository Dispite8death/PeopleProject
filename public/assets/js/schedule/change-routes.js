/**
 * Редактор учебного расписания: отдельная механика.
 * @module schedule/change-routes.js
 */

import { changeScheduleDay } from "./model.js";
import { openModal } from "../ui.js";
import { WEEKDAYS, action } from "./common.js";
/**
 * Запускает переход к другой группе с защитой несохранённого расписания.
 * @param {Event} event Событие DOM; стандартное действие может быть отменено.
 * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function changeGroup(event, el) {
  if (el.dataset.scheduleField === 'group') {
    const id = el.value;
    el.value = this.groupId;
    void this.switchGroup(id);
    return true;
  }
  return false;
}
/**
 * Применяет известность/выходной день либо спрашивает разрешение удалить конфликтующие пары.
 * @param {Event} event Событие DOM; стандартное действие может быть отменено.
 * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function changeDay(event, el) {
  if (el.dataset.scheduleDay) {
    const index = Number(el.dataset.scheduleDay) - 1,
      day = this.schedule.days[index],
      key = el.dataset.dayField,
      value = el.checked,
      next = changeScheduleDay(day, key, value);
    if (next) {
      this.schedule.days[index] = next;
      this.changed();
      this.repaint();
    } else {
      el.checked = !value;
      this.pendingDayChange = () => {
        this.schedule.days[index] = changeScheduleDay(day, key, value, true);
        this.changed();
        this.repaint();
      };
      openModal(`<h2 id="dialog-title">В этот день уже указаны занятия</h2>
<p>${WEEKDAYS[index]}. ${key === 'known' ? 'Чтобы пометить день неизвестным, нужно удалить его подтверждённые занятия и отметки выходного.' : 'Выходной противоречит указанным занятиям. Можно удалить занятия только выбранной недели, сохранив вторую половину.'}</p>
<div class="form-footer">${action('stay', 'Сохранить занятия', '', true)}${action('day-clear-confirm', 'Очистить и применить', 'class="danger-quiet"')}</div>`);
    }
    return true;
  }
  return false;
}
/**
 * Меняет черновик календарной настройки и очищает старые ошибки.
 * @param {Event} event Событие DOM; стандартное действие может быть отменено.
 * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function changeSetting(event, el) {
  if (el.dataset.scheduleSetting) {
    this.settings[el.dataset.scheduleSetting] = el.value;
    this.errors = [];
    this.repaint();
    return true;
  }
  return false;
}
/**
 * Переключает занятие по дате между номером пары и собственным интервалом времени.
 * @param {Event} event Событие DOM; стандартное действие может быть отменено.
 * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function changeDatedMode(event, el) {
  if (el.dataset.datedField === 'mode') {
    const row = this.schedule.datedLessons[Number(el.dataset.scheduleDated)];
    if (el.value === 'period') {
      delete row.startTime;
      delete row.endTime;
      row.period = this.settings.bells[0]?.period || 1;
    } else {
      delete row.period;
      row.startTime = '';
      row.endTime = '';
    }
    this.changed();
    this.repaint();
    return true;
  }
  return false;
}
/**
 * Читает локальный JSON до 700 КБ и сбрасывает старый план импорта без отправки файла.
 * @param {Event} event Событие DOM; стандартное действие может быть отменено.
 * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function readImportFile(event, el) {
  if (el.hasAttribute('data-schedule-import-file')) {
    const file = el.files?.[0];
    if (!file) return true;
    void this.perform(async () => {
      if (file.size > 700000) throw new Error('Файл больше 700 КБ. Разделите импорт на несколько файлов.');
      const text = await file.text();
      JSON.parse(text);
      this.importState.text = text;
      this.importState.filename = file.name;
      this.importState.preview = null;
      this.invalidatePreview();
    });
    return true;
  }
  return false;
}
/**
 * Сохраняет явное сопоставление имени импортируемой группы и делает план устаревшим.
 * @param {Event} event Событие DOM; стандартное действие может быть отменено.
 * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function changeMapping(event, el) {
  if (el.dataset.scheduleMapping !== undefined) {
    const item = this.importState.preview.items[Number(el.dataset.scheduleMapping)];
    if (el.value) this.importState.mappings[item.sourceName] = el.value;else delete this.importState.mappings[item.sourceName];
    this.invalidatePreview();
    this.repaint();
    return true;
  }
  return false;
}
export const scheduleChangeRoutes = [changeGroup, changeDay, changeSetting, changeDatedMode, readImportFile, changeMapping];
