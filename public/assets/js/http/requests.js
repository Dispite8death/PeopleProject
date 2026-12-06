/**
 * HTTP-адаптер собственного серверного API.
 * @module http/requests.js
 */

export const httpRequestsMethods = {
  /**
   * Получает данные заявки через серверный API.
   * @param {Object} data Разрешённые поля операции; окончательная проверка выполняется сервером.
   * @returns {Promise<Object>} Списки свободных, занятых и неизвестных групп с безопасными пояснениями.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  getRequestAvailability(data) {
    return this.call('/requests/availability', 'POST', data, {
      idempotent: false
    });
  },
  /**
   * Получает данные заявки через серверный API.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @returns {Promise<Object>} Карточка заявки с полными разрешёнными решениями и ответами.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  getRequest(id) {
    return this.call(`/requests/${encodeURIComponent(id)}`);
  },
  /**
   * Создаёт данные заявки через серверный API.
   * @param {Object} data Разрешённые поля операции; окончательная проверка выполняется сервером.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  createRequest(data) {
    const {
      demoSchedule,
      ...payload
    } = data;
    return this.call('/requests', 'POST', payload);
  },
  /**
   * Обновляет данные заявки через серверный API.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @param {Object} data Разрешённые поля операции; окончательная проверка выполняется сервером.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  updateRequest(id, data) {
    return this.call(`/requests/${encodeURIComponent(id)}`, 'PATCH', data);
  },
  /**
   * Передаёт команду cancel либо complete; новое состояние выбирает сервер.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @param {string} action Допустимое доменное действие либо команда интерфейса.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  changeLifecycle(id, action) {
    return this.call(`/requests/${encodeURIComponent(id)}/${action}`, 'POST', {});
  },
  /**
   * Сохраняет решение данные группы через серверный API.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @param {string} decision Решение согласующего: approved либо rejected.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  decideGroup(id, decision) {
    return this.call(`/group-approvals/${encodeURIComponent(id)}/decision`, 'POST', {
      decision
    });
  },
  /**
   * Сохраняет ответ данные приглашения через серверный API.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @param {string} action Допустимое доменное действие либо команда интерфейса.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  respondInvitation(id, action) {
    return this.call(`/invitations/${encodeURIComponent(id)}/response`, 'POST', {
      action
    });
  }
};
