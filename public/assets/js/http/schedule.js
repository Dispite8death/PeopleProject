/**
 * HTTP-адаптер собственного серверного API.
 * @module http/schedule.js
 */

export const httpScheduleMethods = {
  /**
   * Получает данные расписания через серверный API.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  getScheduleOverview() {
    return this.call('/admin/schedules');
  },
  /**
   * Получает данные расписания через серверный API.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  getScheduleSettings() {
    return this.call('/admin/schedules/settings');
  },
  /**
   * Сохраняет данные расписания через серверный API.
   * @param {Object} data Разрешённые поля операции; окончательная проверка выполняется сервером.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  saveScheduleSettings(data) {
    return this.call('/admin/schedules/settings', 'PATCH', data);
  },
  /**
   * Получает данные группы через серверный API.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  getGroupSchedule(id) {
    return this.call(`/admin/schedules/groups/${encodeURIComponent(id)}`);
  },
  /**
   * Сохраняет данные группы через серверный API.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @param {Object} data Разрешённые поля операции; окончательная проверка выполняется сервером.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  saveGroupSchedule(id, data) {
    return this.call(`/admin/schedules/groups/${encodeURIComponent(id)}`, 'PATCH', data);
  },
  /**
   * Проверяет данные расписания через серверный API.
   * @param {Object} data Разрешённые поля операции; окончательная проверка выполняется сервером.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  previewScheduleImport(data) {
    return this.call('/admin/schedules/import/preview', 'POST', data, {
      idempotent: false
    });
  },
  /**
   * Применяет данные расписания через серверный API.
   * @param {Object} data Разрешённые поля операции; окончательная проверка выполняется сервером.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  applyScheduleImport(data) {
    return this.call('/admin/schedules/import/apply', 'POST', data);
  },
  /**
   * Получает версионированный JSON подтверждённых сервером расписаний для экспорта.
   * @returns {Promise<Object>} Версионированный документ JSON расписаний и настроек.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  exportSchedules() {
    return this.call('/admin/schedules/export');
  },
  /**
   * Получает число SMTP-попыток за последние 24 часа и доступный остаток.
   * @returns {Promise<Object>} Предел за 24 часа, расход, доступный остаток и состояние очереди.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  getNotificationQuota() {
    return this.call('/admin/notifications/quota');
  }
};
