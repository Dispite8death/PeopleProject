/**
 * Редактор учебного расписания: отдельная механика.
 * @module schedule/actions-prompts.js
 */

import { closeModal } from "../ui.js";
import { mergeScheduleCell } from "./model.js";
export const schedulePromptsActions = {
  /**
   * Отменяет уход из редактора, сохраняя введённые данные.
   * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "stay"(el) {
    this.pendingLeave = null;
    this.pendingDayChange = null;
    closeModal();
    return true;
  },
  /**
   * Применяет ранее подтверждённое удаление противоречащих занятий дня.
   * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "day-clear-confirm"(el) {
    const proceed = this.pendingDayChange;
    this.pendingDayChange = null;
    closeModal();
    proceed?.();
    return true;
  },
  /**
   * Отбрасывает черновик и выполняет ранее отложенный переход.
   * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "discard-leave"(el) {
    const proceed = this.pendingLeave;
    this.pendingLeave = null;
    this.discard();
    closeModal();
    proceed?.();
    return true;
  },
  /**
   * Применяет явно выбранную половину при объединении ячейки расписания.
   * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "merge-cell"(el) {
    const cell = this.cell(el.dataset.weekday, el.dataset.period),
      merged = mergeScheduleCell(cell, el.dataset.choice, document.querySelector('#schedule-common-text')?.value || '');
    if (merged) {
      Object.keys(cell).forEach(key => delete cell[key]);
      Object.assign(cell, merged);
      this.changed();
      closeModal();
      this.repaint();
    }
    return true;
  }
};
