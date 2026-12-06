/**
 * Редактор учебного расписания: отдельная механика.
 * @module schedule/submit.js
 */

import { isoDate, validateGroupSchedule, validateBells, validateCalendar } from "./validation.js";
import { schedulePayload, normalizeSchedule } from "./model.js";
import { clone } from "./common.js";
import { toast } from "../ui.js";
export const scheduleSubmitMethods = {
  /**
   * Собирает JSON и явные правила сопоставления, создания групп и замены расписаний.
   * @returns {Object} Результат преобразования или представление данных.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  importPayload() {
    const state = this.importState;
    if (new TextEncoder().encode(state.text).length > 700000) throw new Error('JSON больше 700 КБ. Разделите импорт на несколько файлов.');
    let document;
    try {
      document = JSON.parse(state.text);
    } catch {
      throw new Error('Некорректный JSON. Проверьте кавычки, запятые и скобки.');
    }
    if (!document || typeof document !== 'object' || Array.isArray(document)) throw new Error('В корне JSON должен быть объект расписания.');
    if (!isoDate(state.validFrom) || !isoDate(state.validTo) || state.validFrom > state.validTo) throw new Error('Укажите действительный срок импортируемого расписания.');
    return {
      document,
      validFrom: state.validFrom,
      validTo: state.validTo,
      missingGroups: state.missingGroups,
      mappings: {
        ...state.mappings
      },
      replaceExisting: state.replaceExisting,
      importSettings: state.importSettings
    };
  },
  /**
   * Обрабатывает отправку формы своего раздела.
   * @param {Event} event Событие DOM; стандартное действие может быть отменено.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  handleSubmit(event) {
    const form = event.target;
    if (!form.dataset.scheduleForm) return false;
    event.preventDefault();
    if (this.saving || this.loading) return true;
    void this.perform(async () => {
      const group = form.dataset.scheduleForm === 'group',
        errors = group ? validateGroupSchedule(this.schedule, this.settings.bells) : [...validateBells(this.settings.bells), ...validateCalendar(this.settings)];
      if (errors.length) {
        this.errors = errors;
        return;
      }
      if (group) {
        const saved = await this.getApi().saveGroupSchedule(this.groupId, schedulePayload(this.schedule));
        this.schedule = normalizeSchedule(saved);
        this.scheduleBaseline = clone(this.schedule);
        this.overview = await this.getApi().getScheduleOverview();
        toast('Расписание сохранено');
      } else {
        const settings = clone(this.settings);
        settings.bells = settings.bells.map(row => ({
          ...row,
          period: Number(row.period)
        }));
        if (settings.weekMode === 'single') {
          settings.anchorDate = null;
          settings.anchorType = null;
        }
        this.settings = await this.getApi().saveScheduleSettings(settings);
        this.settingsBaseline = clone(this.settings);
        this.overview.settings = clone(this.settings);
        toast('Настройки расписания сохранены');
      }
    });
    return true;
  },
  /**
   * Предлагает сохранить JSON собственных расписаний и освобождает временный object URL.
   * @param {unknown} value Значение, допустимость которого определяется проверкой функции.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  download(value) {
    const url = URL.createObjectURL(new Blob([JSON.stringify(value, null, 2) + '\n'], {
      type: 'application/json;charset=utf-8'
    }));
    const link = document.createElement('a');
    link.href = url;
    link.download = 'pokémon-schedules.json';
    document.body.append(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }
};
