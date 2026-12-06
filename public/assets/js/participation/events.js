/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module participation/events.js
 */

import { errors } from "./common.js";
export const participationEventsMethods = {
  /**
   * Обрабатывает нажатие декларативного элемента своего раздела.
   * @param {Event} event Событие DOM; стандартное действие может быть отменено.
   * @param {HTMLElement} control Нажатая кнопка с data-параметрами действия.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  handleClick(event, control) {
    const name = control.dataset.participationAction;
    if (!name) return false;
    event.preventDefault();
    const key = name;
    const action = Object.hasOwn(profileClickActions, key) ? profileClickActions[key] : null;
    if (action) action.call(this, control, name);
    return true;
  },
  /**
   * Открывает данные заявки.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  async openRequest(id) {
    if (this.loading || !id) return;
    this.loading = true;
    this.errors = [];
    this.repaint();
    try {
      await this.onOpenRequest?.(id);
    } catch (error) {
      if (error.code === 'UNAUTHORIZED') this.onUnauthorized?.(error);else this.errors = errors(error);
    } finally {
      this.loading = false;
      this.repaint();
    }
  },
  /**
   * Обрабатывает отправку формы своего раздела.
   * @param {Event} event Событие DOM; стандартное действие может быть отменено.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  handleSubmit(event) {
    const form = event.target;
    if (form.dataset.participationForm !== 'search') return false;
    event.preventDefault();
    const fields = new FormData(form);
    void this.load({
      ...this.filters,
      search: String(fields.get('search') || '').trim(),
      page: 1
    });
    return true;
  }
};
const profileClickActions = {
  /**
   * Переключает список между студентами и группами, сбрасывая поиск.
   * @param {HTMLElement} control Нажатая кнопка с data-параметрами действия.
   * @param {string} name Имя локальной команды или поля из фиксированного набора.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "kind"(control, name) {
    void this.load({
      kind: control.dataset.kind,
      search: '',
      page: 1
    });
    return true;
  },
  /**
   * Обновляет текущий список либо карточку профиля.
   * @param {HTMLElement} control Нажатая кнопка с data-параметрами действия.
   * @param {string} name Имя локальной команды или поля из фиксированного набора.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "refresh"(control, name) {
    void this.refresh();
    return true;
  },
  /**
   * Возвращает из карточки к списку профилей.
   * @param {HTMLElement} control Нажатая кнопка с data-параметрами действия.
   * @param {string} name Имя локальной команды или поля из фиксированного набора.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "back"(control, name) {
    this.back();
    return true;
  },
  /**
   * Очищает поиск и открывает первую страницу профилей.
   * @param {HTMLElement} control Нажатая кнопка с data-параметрами действия.
   * @param {string} name Имя локальной команды или поля из фиксированного набора.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "reset"(control, name) {
    void this.load({
      ...this.filters,
      search: '',
      page: 1
    });
    return true;
  },
  /**
   * Открывает историю профиля по типу и id нажатой карточки.
   * @param {HTMLElement} control Нажатая кнопка с data-параметрами действия.
   * @param {string} name Имя локальной команды или поля из фиксированного набора.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "open"(control, name) {
    void this.open(control.dataset.kind, control.dataset.id);
    return true;
  },
  /**
   * Загружает выбранную страницу списка профилей.
   * @param {HTMLElement} control Нажатая кнопка с data-параметрами действия.
   * @param {string} name Имя локальной команды или поля из фиксированного набора.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "page"(control, name) {
    void this.load({
      ...this.filters,
      page: Number(control.dataset.pageNumber)
    });
    return true;
  },
  /**
   * Загружает следующую страницу истории текущего профиля.
   * @param {HTMLElement} control Нажатая кнопка с data-параметрами действия.
   * @param {string} name Имя локальной команды или поля из фиксированного набора.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "detail-page"(control, name) {
    void this.open(this.detailKind, this.detailId, Number(control.dataset.pageNumber));
    return true;
  },
  /**
   * Открывает административный отчёт мероприятия из истории профиля.
   * @param {HTMLElement} control Нажатая кнопка с data-параметрами действия.
   * @param {string} name Имя локальной команды или поля из фиксированного набора.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "request"(control, name) {
    void this.openRequest(control.dataset.id);
    return true;
  }
};
