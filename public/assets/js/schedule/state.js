/**
 * Редактор учебного расписания: отдельная механика.
 * @module schedule/state.js
 */

import { scheduleSnapshot, normalizeSchedule } from "./model.js";
import { clone } from "./common.js";
import { errorMessages } from "./validation.js";
export const scheduleStateMethods = {
  /**
   * Сравнивает текущий черновик группы с исходным нормализованным снимком.
   * @returns {boolean|null} Есть ли изменения в черновике; при отсутствии расписания null.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  scheduleDirty() {
    return this.schedule && scheduleSnapshot(this.schedule) !== scheduleSnapshot(this.scheduleBaseline);
  },
  /**
   * Создаёт устойчивый отпечаток всех параметров, влияющих на план импорта.
   * @returns {string} JSON-отпечаток входных данных и правил импорта.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  importFingerprint() {
    const {
      text,
      validFrom,
      validTo,
      missingGroups,
      mappings,
      replaceExisting,
      importSettings
    } = this.importState;
    return JSON.stringify({
      text,
      validFrom,
      validTo,
      missingGroups,
      mappings,
      replaceExisting,
      importSettings
    });
  },
  /**
   * Аннулирует отпечаток проверки, чтобы изменённые данные нельзя было импортировать старым планом.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  invalidatePreview() {
    this.importState.fingerprint = null;
  },
  /**
   * Загружает расписание выбранной группы после защиты черновика от потери.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  async switchGroup(id) {
    /**
     * Загружает настройки и обзор расписаний; последний запрос определяет видимое состояние.
     * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
     * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
     */
    const load = async () => {
      this.groupId = id;
      this.schedule = null;
      this.scheduleBaseline = null;
      this.errors = [];
      this.loading = true;
      this.repaint();
      try {
        this.schedule = id ? normalizeSchedule(await this.getApi().getGroupSchedule(id)) : null;
        this.scheduleBaseline = clone(this.schedule);
      } catch (error) {
        if (error.code === 'UNAUTHORIZED') this.onUnauthorized?.(error);else this.errors = errorMessages(error);
      } finally {
        this.loading = false;
        this.repaint();
      }
    };
    this.guard(() => {
      this.discard();
      void load();
    });
  },
  /**
   * Находит ячейку дня и номера пары либо добавляет пустую в черновик.
   * @param {number|string} weekday Номер дня недели от 1 до 7.
   * @param {number|string} period Номер учебной пары.
   * @returns {Object} Редактируемая ячейка указанного дня и номера пары.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  cell(weekday, period) {
    const day = this.schedule.days.find(row => row.weekday === Number(weekday));
    let cell = day.lessons.find(row => Number(row.period) === Number(period));
    if (!cell) {
      cell = {
        period: Number(period),
        split: false,
        subject: ''
      };
      day.lessons.push(cell);
    }
    return cell;
  },
  /**
   * Сбрасывает прежние ошибки после изменения черновика группы.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  changed() {
    this.errors = [];
    if (this.schedule) this.schedule.reviewConfirmed = false;
  }
};
