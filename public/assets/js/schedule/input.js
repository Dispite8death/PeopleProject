/**
 * Редактор учебного расписания: отдельная механика.
 * @module schedule/input.js
 */

import { importCanApply } from "./model.js";
export const scheduleInputMethods = {
  /**
   * Сохраняет текущий ввод без потери фокуса и перерисовки всей формы.
   * @param {Event} event Событие DOM; стандартное действие может быть отменено.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Может менять состояние интерфейса или DOM; сетевые изменения проходят через API.
   */
  handleInput(event) {
    const el = event.target;
    if (!el.closest('.schedule-manager')) return false;
    if (el.dataset.scheduleCell) {
      this.cell(el.dataset.weekday, el.dataset.period)[el.dataset.scheduleCell] = el.value;
      this.changed();
    } else if (el.dataset.scheduleBell !== undefined) {
      const bell = this.settings.bells[Number(el.dataset.scheduleBell)];
      bell[el.dataset.bellField] = el.dataset.bellField === 'period' ? Number(el.value) : el.value;
      this.errors = [];
    } else if (el.dataset.scheduleDated !== undefined && el.dataset.datedField !== 'mode') {
      const row = this.schedule.datedLessons[Number(el.dataset.scheduleDated)];
      row[el.dataset.datedField] = el.dataset.datedField === 'period' ? Number(el.value) : el.value;
      this.changed();
    } else if (el.dataset.scheduleImport) {
      const key = el.dataset.scheduleImport;
      this.importState[key] = ['replaceExisting', 'importSettings'].includes(key) ? el.checked : el.value;
      this.invalidatePreview();
      this.errors = [];
    } else if (el.dataset.scheduleField) {
      const key = el.dataset.scheduleField;
      if (key === 'group') return false;
      if (key.startsWith('import-')) {
        this.importState[key.slice(7)] = el.value;
        this.invalidatePreview();
      } else if (['timezone', 'anchorDate'].includes(key)) {
        this.settings[key] = el.value;
        this.errors = [];
      } else {
        this.schedule[key] = key === 'reviewNotes' ? el.value.split('\n').filter(line => line.trim()) : key === 'reviewConfirmed' ? el.checked : el.value;
        if (key !== 'reviewConfirmed') this.changed();
      }
    } else return false;
    this.updateDirtyIndicator();
    return true;
  },
  /**
   * Обновляет текст несохранённого состояния без замены полей и потери фокуса.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
   */
  updateDirtyIndicator() {
    const root = document.querySelector('.schedule-editor .schedule-section-heading');
    if (root) {
      let marker = root.querySelector('.schedule-unsaved');
      if (this.scheduleDirty() && !marker) {
        marker = document.createElement('span');
        marker.className = 'schedule-unsaved';
        marker.setAttribute('role', 'status');
        marker.textContent = 'Есть несохранённые изменения';
        root.append(marker);
      } else if (!this.scheduleDirty()) marker?.remove();
    }
    const reset = document.querySelector('[data-schedule-action="group-reset"]');
    if (reset) reset.disabled = !this.scheduleDirty();
    const apply = document.querySelector('[data-schedule-action="import-apply"]');
    if (apply) apply.disabled = !importCanApply(this.importState.preview, this.importFingerprint(), this.importState.fingerprint) || this.saving;
    const preview = document.querySelector('[data-schedule-action="import-preview"]');
    if (preview) preview.disabled = !this.importState.text.trim() || this.saving;
    const reviewed = document.querySelector('[data-schedule-field="reviewConfirmed"]');
    if (reviewed) reviewed.checked = this.schedule.reviewConfirmed;
  }
};
