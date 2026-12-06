/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module email-queue/events.js
 */

export const emailQueueEventsMethods = {
  /**
   * Обрабатывает нажатие декларативного элемента своего раздела.
   * @param {Event} event Событие DOM; стандартное действие может быть отменено.
   * @param {HTMLElement} control Нажатая кнопка с data-параметрами действия.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  handleClick(event, control) {
    const name = control.dataset.emailQueueAction;
    if (!name) return false;
    event.preventDefault();
    if (this.saving) return true;
    const key = ['reschedule', 'cancel', 'retry'].includes(name) ? 'item' : name;
    const action = Object.hasOwn(queueClickActions, key) ? queueClickActions[key] : null;
    if (action) action.call(this, control, name);
    return true;
  },
  /**
   * Обрабатывает отправку формы своего раздела.
   * @param {Event} event Событие DOM; стандартное действие может быть отменено.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  handleSubmit(event) {
    const form = event.target,
      name = form.dataset.emailQueueForm;
    if (!name) return false;
    event.preventDefault();
    const fields = new FormData(form);
    if (name === 'filters') void this.load({
      state: fields.get('state'),
      search: fields.get('search').trim(),
      page: 1,
      perPage: 25
    });
    if (name === 'reschedule') void this.commit(fields.get('deliverAfter'));
    return true;
  }
};
const queueClickActions = {
  /**
   * Обновляет текущую страницу очереди писем.
   * @param {HTMLElement} control Нажатая кнопка с data-параметрами действия.
   * @param {string} name Имя локальной команды или поля из фиксированного набора.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "refresh"(control, name) {
    void this.load();
    return true;
  },
  /**
   * Сбрасывает поиск и состояние очереди, загружая первую страницу.
   * @param {HTMLElement} control Нажатая кнопка с data-параметрами действия.
   * @param {string} name Имя локальной команды или поля из фиксированного набора.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "reset"(control, name) {
    void this.load({
      state: 'all',
      search: '',
      page: 1,
      perPage: 25
    });
    return true;
  },
  /**
   * Применяет выбранное состояние доставки и возвращает на первую страницу.
   * @param {HTMLElement} control Нажатая кнопка с data-параметрами действия.
   * @param {string} name Имя локальной команды или поля из фиксированного набора.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "filter"(control, name) {
    void this.load({
      ...this.filters,
      state: control.dataset.state,
      page: 1
    });
    return true;
  },
  /**
   * Загружает номер серверной страницы очереди из нажатой кнопки.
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
   * Раскрывает либо сворачивает подробности выбранного письма.
   * @param {HTMLElement} control Нажатая кнопка с data-параметрами действия.
   * @param {string} name Имя локальной команды или поля из фиксированного набора.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "details"(control, name) {
    void this.toggleDetails(control.dataset.id);
    return true;
  },
  /**
   * Находит письмо и открывает отмену, отсрочку либо разрешённый повтор.
   * @param {HTMLElement} control Нажатая кнопка с data-параметрами действия.
   * @param {string} name Имя локальной команды или поля из фиксированного набора.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "item"(control, name) {
    const item = this.details.get(control.dataset.id) || this.data?.items.find(row => row.id === control.dataset.id);
    if (item) this.openAction(item, name);
    return true;
  },
  /**
   * Передаёт подтверждённое действие над письмом в commit().
   * @param {HTMLElement} control Нажатая кнопка с data-параметрами действия.
   * @param {string} name Имя локальной команды или поля из фиксированного набора.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "confirm"(control, name) {
    void this.commit();
    return true;
  }
};
