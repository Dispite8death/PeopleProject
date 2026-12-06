/**
 * Редактор учебного расписания: отдельная механика.
 * @module schedule/controller.js
 */

import { scheduleSnapshot, normalizeSchedule } from "./model.js";
import { errorMessages } from "./validation.js";
import { clone, action } from "./common.js";
import { openModal } from "../ui.js";
import { scheduleViews } from './views.js';
import { scheduleStateMethods } from './state.js';
import { scheduleInputMethods } from './input.js';
import { scheduleSubmitMethods } from './submit.js';
import { scheduleChangeRoutes } from './change-routes.js';
import { schedulePromptsActions } from './actions-prompts.js';
import { scheduleEditingActions } from './actions-editing.js';
import { scheduleTransferActions } from './actions-transfer.js';
export class ScheduleManager {
  /**
   * Создаёт экземпляр и сохраняет явно переданные зависимости.
   * @param {Object} options Именованные параметры и зависимости операции.
   * @param {function():Object} options.getApi Возвращает текущий HTTP-адаптер без копирования credentials.
   * @param {function():Object[]} options.getGroups Возвращает актуальный каталог групп.
   * @param {function():void} options.paint Перерисовывает активный раздел.
   * @param {function():boolean} options.isActive Проверяет, открыт ли управляемый раздел.
   * @param {function():Promise<void>} options.onGroupsChanged Обновляет каталог после импорта.
   * @param {function(Error):void} options.onUnauthorized Переводит ко входу при потере авторизации.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  constructor({
    getApi,
    getGroups,
    paint,
    isActive,
    onGroupsChanged,
    onUnauthorized
  }) {
    Object.assign(this, {
      getApi,
      getGroups,
      paint,
      isActive,
      onGroupsChanged,
      onUnauthorized
    });
    Object.assign(this, createScheduleState());
    if (typeof window !== 'undefined') window.addEventListener('beforeunload', event => {
      if (this.isActive() && this.dirty) {
        event.preventDefault();
        event.returnValue = '';
      }
    });
  }
  /**
   * Проверяет наличие значимых несохранённых изменений.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  get dirty() {
    return Boolean(this.schedule && this.scheduleBaseline && scheduleSnapshot(this.schedule) !== scheduleSnapshot(this.scheduleBaseline) || this.settings && this.settingsBaseline && scheduleSnapshot(this.settings) !== scheduleSnapshot(this.settingsBaseline) || this.importState.text);
  }
  /**
   * Возвращает актуальный каталог из переданной зависимости без сохранения устаревшей копии.
   * @returns {Object[]} Результат преобразования или представление данных.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  get groups() {
    return this.overview?.groups || this.getGroups();
  }
  /**
   * Перерисовывает редактор только пока его раздел активен.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  repaint() {
    if (this.isActive()) this.paint();
  }
  /**
   * Блокирует параллельные сохранения и преобразует ошибку API в состояние редактора.
   * @param {Function} task Асинхронная операция менеджера раздела.
   * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  async perform(task) {
    if (this.saving || this.loading) return;
    this.saving = true;
    this.errors = [];
    this.repaint();
    try {
      await task();
    } catch (error) {
      if (error.code === 'UNAUTHORIZED') {
        this.onUnauthorized?.(error);
        return;
      }
      this.errors = errorMessages(error);
    } finally {
      this.saving = false;
      this.repaint();
      if (this.errors.length) document.querySelector('#schedule-errors')?.focus();
    }
  }
  /**
   * Получает настройки и обзор расписаний для первого входа в редактор.
   * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  async load() {
    if (this.loading) return;
    const generation = ++this.generation;
    this.loading = true;
    this.errors = [];
    this.repaint();
    try {
      const [overview, quota] = await Promise.all([this.getApi().getScheduleOverview(), this.getApi().getNotificationQuota?.().catch(() => null)]);
      if (generation !== this.generation) return;
      this.quota = quota;
      this.overview = overview;
      this.settings = clone(overview.settings);
      this.settingsBaseline = clone(this.settings);
      if (!this.groups.some(group => group.id === this.groupId)) this.groupId = this.groups[0]?.id || '';
      this.schedule = this.groupId ? normalizeSchedule(await this.getApi().getGroupSchedule(this.groupId)) : null;
      this.scheduleBaseline = clone(this.schedule);
    } catch (error) {
      if (error.code === 'UNAUTHORIZED') this.onUnauthorized?.(error);else this.errors = errorMessages(error);
    } finally {
      if (generation === this.generation) {
        this.loading = false;
        this.repaint();
      }
    }
  }
  /**
   * Восстанавливает подтверждённые снимки расписания и настроек.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  discard() {
    this.schedule = clone(this.scheduleBaseline);
    this.settings = clone(this.settingsBaseline);
    this.importState = {
      ...this.importState,
      text: '',
      filename: '',
      preview: null,
      fingerprint: null,
      mappings: Object.create(null)
    };
    this.errors = [];
  }
  /**
   * Выполняет переход сразу либо запрашивает подтверждение потери черновика.
   * @param {Function} proceed Продолжение после явного разрешения потери изменений.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  guard(proceed) {
    if (!this.dirty) {
      proceed();
      return false;
    }
    this.pendingLeave = proceed;
    openModal(`<h2 id="dialog-title">Перейти без сохранения?</h2>
<p>В расписании, настройках или импорте есть несохранённые изменения. Сохраните их перед переходом или явно отмените.</p>
<div class="form-footer">${action('stay', 'Продолжить редактирование', '', true)}${action('discard-leave', 'Перейти без сохранения', 'class="danger-quiet"')}</div>`);
    return true;
  }
}
Object.assign(ScheduleManager.prototype, scheduleViews, scheduleStateMethods, scheduleInputMethods, scheduleSubmitMethods, {
  /**
   * Обрабатывает изменение поля, требующее немедленной реакции.
   * @param {Event} event Событие DOM; стандартное действие может быть отменено.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  handleChange(event) {
    const el = event.target;
    if (!el.closest('.schedule-manager')) return false;
    for (const route of scheduleChangeRoutes) if (route.call(this, event, el)) return true;
    const handled = this.handleInput(event);
    if (handled && (el.tagName === 'SELECT' || el.type === 'checkbox')) this.repaint();
    return handled;
  },
  /**
   * Обрабатывает нажатие декларативного элемента своего раздела.
   * @param {Event} event Событие DOM; стандартное действие может быть отменено.
   * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  handleClick(event, el) {
    const name = el.dataset.scheduleAction;
    if (!name) return false;
    event.preventDefault();
    const prompt = Object.hasOwn(schedulePromptsActions, name) ? schedulePromptsActions[name] : null;
    if (prompt) {
      prompt.call(this, el);
      return true;
    }
    if (this.saving || this.loading) return true;
    const command = Object.hasOwn(scheduleEditingActions, name) ? scheduleEditingActions[name] : Object.hasOwn(scheduleTransferActions, name) ? scheduleTransferActions[name] : null;
    if (command) command.call(this, el);
    return true;
  }
});
/**
 * Создаёт независимое состояние редактора и настроек импорта.
 * @returns {Object} Результат преобразования или представление данных.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
function createScheduleState() {
  return {
    tab: 'groups',
    groupId: '',
    overview: null,
    settings: null,
    settingsBaseline: null,
    schedule: null,
    scheduleBaseline: null,
    loading: false,
    saving: false,
    errors: [],
    generation: 0,
    importState: {
      text: '',
      filename: '',
      validFrom: '2026-12-05',
      validTo: '2026-12-31',
      missingGroups: 'error',
      mappings: Object.create(null),
      replaceExisting: false,
      importSettings: false,
      preview: null,
      fingerprint: null
    }
  };
}
