/**
 * Редактор учебного расписания: отдельная механика.
 * @module schedule/actions-editing.js
 */

import { clone } from "./common.js";
import { mergeScheduleCell } from "./model.js";
export const scheduleEditingActions = {
  /**
   * Переключает раздел редактора после проверки несохранённых данных.
   * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "tab"(el) {
    const tab = el.dataset.tabId;
    if (tab !== this.tab) this.guard(() => {
      this.discard();
      this.tab = tab;
      this.repaint();
    });
    return true;
  },
  /**
   * Загружает новое рабочее пространство и перерисовывает кабинет.
   * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "reload"(el) {
    this.guard(() => {
      this.discard();
      void this.load();
    });
    return true;
  },
  /**
   * Восстанавливает исходный подтверждённый снимок расписания группы.
   * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "group-reset"(el) {
    this.schedule = clone(this.scheduleBaseline);
    this.errors = [];
    this.repaint();
    return true;
  },
  /**
   * Восстанавливает исходный снимок звонков и календаря недель.
   * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "settings-reset"(el) {
    this.settings = clone(this.settingsBaseline);
    this.errors = [];
    this.repaint();
    return true;
  },
  /**
   * Добавляет очередную пару в черновик сетки звонков.
   * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "bell-add"(el) {
    const next = Math.max(0, ...this.settings.bells.map(row => Number(row.period) || 0)) + 1;
    this.settings.bells.push({
      period: next,
      start: '',
      end: ''
    });
    this.repaint();
    return true;
  },
  /**
   * Удаляет выбранный звонок из черновика настроек.
   * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "bell-remove"(el) {
    this.settings.bells.splice(Number(el.dataset.index), 1);
    this.repaint();
    return true;
  },
  /**
   * Добавляет занятие по конкретной дате с первым доступным номером пары.
   * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "dated-add"(el) {
    this.schedule.datedLessons.push({
      date: this.schedule.validFrom,
      period: this.settings.bells[0]?.period || 1,
      subject: ''
    });
    this.changed();
    this.repaint();
    return true;
  },
  /**
   * Удаляет выбранное занятие по дате из черновика группы.
   * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "dated-remove"(el) {
    this.schedule.datedLessons.splice(Number(el.dataset.index), 1);
    this.changed();
    this.repaint();
    return true;
  },
  /**
   * Делит общую пару на числитель/знаменатель либо запрашивает способ объединения.
   * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "cell-split"(el) {
    const cell = this.cell(el.dataset.weekday, el.dataset.period);
    if (!cell.split) {
      const text = cell.subject;
      delete cell.subject;
      Object.assign(cell, {
        split: true,
        numerator: text || null,
        denominator: text || null
      });
      this.changed();
      this.repaint();
    } else {
      const merged = mergeScheduleCell(cell);
      if (merged) {
        Object.keys(cell).forEach(key => delete cell[key]);
        Object.assign(cell, merged);
        this.changed();
        this.repaint();
      } else this.mergePrompt(cell, el.dataset.weekday, el.dataset.period);
    }
    return true;
  }
};
