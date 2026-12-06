/**
 * HTTP-адаптер собственного серверного API.
 * @module http/reporting.js
 */

import { ApiError } from "../domain.js";
export const httpReportingMethods = {
  /**
   * Получает данные почтовой очереди через серверный API.
   * @param {Object} filters Фильтры списка и параметры серверной пагинации.
   * @returns {Promise<Object>} Письма текущей страницы, серверное время и пагинация.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  getEmailQueue(filters = {}) {
    const query = new URLSearchParams();
    for (const key of ['state', 'search', 'page', 'perPage']) if (filters[key] !== undefined && filters[key] !== null && filters[key] !== '') query.set(key, String(filters[key]));
    return this.call(`/admin/notifications/email-queue${query.toString() ? '?' + query.toString() : ''}`);
  },
  /**
   * Получает данные почтовой очереди через серверный API.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @returns {Promise<Object>} Письмо с состоянием, версией и разрешёнными административными действиями.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  getEmailQueueItem(id) {
    return this.call(`/admin/notifications/email-queue/${encodeURIComponent(id)}`);
  },
  /**
   * Обновляет данные почтовой очереди через серверный API.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @param {Object} data Разрешённые поля операции; окончательная проверка выполняется сервером.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  updateEmailQueueItem(id, data) {
    return this.call(`/admin/notifications/email-queue/${encodeURIComponent(id)}`, 'PATCH', data);
  },
  /**
   * Получает данные аналитики через серверный API.
   * @param {Object} filters Фильтры списка и параметры серверной пагинации.
   * @returns {Promise<Object>} Полные сводки, подборки, текущая страница заявок и серверная пагинация.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  getAnalytics(filters = {}) {
    const params = new URLSearchParams();
    for (const key of ['lifecycle', 'type', 'from', 'to', 'page', 'perPage']) {
      const value = filters[key];
      if (value !== undefined && value !== null && value !== '') params.set(key, String(value));
    }
    const query = params.toString();
    return this.call(`/admin/analytics${query ? '?' + query : ''}`);
  },
  /**
   * Получает данные участия через серверный API.
   * @param {Object} filters Фильтры списка и параметры серверной пагинации.
   * @returns {Promise<Object>} Сводки и текущая страница студентов либо групп.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  getParticipationProfiles(filters = {}) {
    const params = new URLSearchParams();
    for (const key of ['kind', 'search', 'page', 'perPage']) if (filters[key] !== undefined && filters[key] !== null && filters[key] !== '') params.set(key, String(filters[key]));
    return this.call(`/admin/analytics/profiles${params.toString() ? '?' + params.toString() : ''}`);
  },
  /**
   * Получает данные участия через серверный API.
   * @param {string} kind Тип профиля или сообщения из разрешённого набора.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @param {Object} filters Фильтры списка и параметры серверной пагинации.
   * @returns {Promise<Object>} История выбранного профиля по завершённым неотменённым мероприятиям.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  getParticipationProfile(kind, id, filters = {}) {
    if (!['students', 'groups'].includes(kind)) throw new ApiError('VALIDATION_ERROR', 'Неизвестный тип профиля.');
    const params = new URLSearchParams();
    for (const key of ['page', 'perPage']) if (filters[key] !== undefined && filters[key] !== null && filters[key] !== '') params.set(key, String(filters[key]));
    return this.call(`/admin/analytics/profiles/${kind}/${encodeURIComponent(id)}${params.toString() ? '?' + params.toString() : ''}`);
  },
  /**
   * Получает данные заявки через серверный API.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @returns {Promise<Object>} Серверное представление результата операции; отказ бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  getAnalyticsRequest(id) {
    return this.call(`/admin/analytics/requests/${encodeURIComponent(id)}`);
  }
};
