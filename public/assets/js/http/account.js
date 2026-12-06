/**
 * HTTP-адаптер собственного серверного API.
 * @module http/account.js
 */

export const httpAccountMethods = {
  /**
   * Отправляет данные отзывов через серверный API.
   * @param {Object} data Разрешённые поля операции; окончательная проверка выполняется сервером.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  submitFeedback(data) {
    return this.call('/feedback', 'POST', data);
  },
  /**
   * Получает данные отзывов через серверный API.
   * @returns {Promise<Object[]>} Список отзывов, разрешённый администратору.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  getFeedback() {
    return this.call('/feedback');
  },
  /**
   * Запрашивает новую одноразовую ссылку доступа; прежняя ссылка аннулируется сервером.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @returns {Promise<Object>} Одноразовый token, expiresAt и purpose; показываются только на время диалога.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  issueAccess(id) {
    return this.call(`/admin/users/${encodeURIComponent(id)}/access`, 'POST', {}, {
      idempotent: false
    });
  },
  /**
   * Получает выбранный единственный канал и доступность почты/MAX.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  getNotificationDelivery() {
    return this.call('/profile/notifications');
  },
  /**
   * Сохраняет выбор email либо max для собственного профиля.
   * @param {'email'|'max'} channel Единственный выбранный канал уведомлений.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  setNotificationChannel(channel) {
    return this.call('/profile/notifications', 'POST', {
      channel
    });
  },
  /**
   * Получает состояние собственной MAX-привязки и уведомлений.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  getMaxStatus() {
    return this.call('/profile/max');
  },
  /**
   * Запрашивает короткоживущий код привязки после явно переданного согласия.
   * @param {boolean} consent Явное согласие на привязку профиля к MAX.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  createMaxCode(consent) {
    return this.call('/profile/max/code', 'POST', {
      consent
    }, {
      idempotent: false
    });
  },
  /**
   * Включает либо отключает уведомления собственной MAX-привязки.
   * @param {boolean} enabled Новое состояние переключателя уведомлений.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  setMaxNotifications(enabled) {
    return this.call('/profile/max/preferences', 'POST', {
      enabled
    });
  },
  /**
   * Снимает только собственную MAX-привязку через защищённый API.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  unlinkMax() {
    return this.call('/profile/max/unlink', 'POST', {});
  },
  /**
   * Получает разрешённый сервером снимок рабочего пространства текущего профиля.
   * @returns {Promise<Object>} viewer, users, groups, requests, approvals, invitations, notifications и доступные настройки.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  getWorkspace() {
    return this.call('/workspace');
  },
  /**
   * Создаёт либо изменяет профиль; id используется только в пути, разрешённые поля — в теле.
   * @param {Object} data Разрешённые поля операции; окончательная проверка выполняется сервером.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  saveUser(data) {
    const {
      id,
      ...payload
    } = data;
    return this.call(`/admin/users${id ? '/' + encodeURIComponent(id) : ''}`, id ? 'PATCH' : 'POST', payload);
  },
  /**
   * Создаёт либо изменяет группу; id используется только в пути запроса.
   * @param {Object} data Разрешённые поля операции; окончательная проверка выполняется сервером.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  saveGroup(data) {
    const {
      id,
      status,
      ...payload
    } = data;
    return this.call(`/admin/groups${id ? '/' + encodeURIComponent(id) : ''}`, id ? 'PATCH' : 'POST', payload);
  }
};
