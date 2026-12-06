/**
 * Обработчики декларативных действий интерфейса.
 * @module application/events/navigation.js
 */

import { application, applicationState } from "../context.js";
/**
 * Запускает предварительную проверку свободных групп.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function previewAvailability({
  el
}) {
  if (el.dataset.action === 'schedule-availability') {
    void application.checkRequestAvailability();
    return true;
  }
  return false;
}
/**
 * Загружает административную аналитику и переводит фокус к отчёту.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function openAnalytics({
  el
}) {
  if (el.dataset.page === 'analytics') {
    application.run(async () => {
      await application.loadAnalytics();
      if (!applicationState.analyticsError) application.focusReportStart();
    }, el);
    return true;
  }
  return false;
}
/**
 * Открывает фактически отправленные отзывы пользователей.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function openFeedback({
  el
}) {
  if (el.dataset.page === 'feedback') {
    application.run(async () => {
      applicationState.page = 'feedback';
      await application.refreshCurrentPage();
    }, el);
    return true;
  }
  return false;
}
/**
 * Меняет активный раздел и сбрасывает его локальный поиск.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function changePage({
  el
}) {
  if (el.dataset.page) {
    if (applicationState.busy) return true;
    applicationState.page = el.dataset.page;
    applicationState.tab = 'all';
    applicationState.search = '';
    application.paint();
    if (applicationState.config.mode === 'http') void application.run(application.refreshCurrentPage);
    return true;
  }
  return false;
}
/**
 * Выбирает вкладку списка заявок или согласований.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function changeTab({
  el
}) {
  if (el.dataset.tab) {
    applicationState.tab = el.dataset.tab;
    application.paint();
    return true;
  }
  return false;
}
/**
 * Выбирает раздел карточки заявки.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function changeDetailTab({
  el
}) {
  if (el.dataset.detailTab) {
    applicationState.detailTab = el.dataset.detailTab;
    application.paint();
    return true;
  }
  return false;
}
/**
 * Открывает заявку из доступного списка либо профильного отчёта.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function openRequest({
  el
}) {
  if (el.dataset.detail) {
    application.run(() => application.loadDetail(el.dataset.detail, el.dataset.reportTab === 'responses' ? 'responses' : 'overview'), el);
    return true;
  }
  return false;
}
/**
 * Открывает полный административный отчёт заявки.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @param {string} options.id Идентификатор записи; не подменяет проверку серверных прав.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function openAnalyticsRequest({
  el,
  action,
  id
}) {
  if (action === 'analytics-detail') {
    application.run(() => application.loadAnalyticsDetail(id), el);
    return true;
  }
  return false;
}
/**
 * Возвращает из отчёта к аналитике либо профилю участия.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function backFromAnalytics({
  action
}) {
  if (action === 'analytics-back') {
    applicationState.page = applicationState.detailAnalyticsOrigin === 'profiles' ? 'profiles' : 'analytics';
    applicationState.detailIsAnalytics = false;
    application.paint();
    application.focusReportStart();
    return true;
  }
  return false;
}
/**
 * Открывает первый разрешённый раздел текущей роли.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function goHome({
  action
}) {
  if (action === 'home' || action === 'back') {
    applicationState.page = application.allowedNavigation()[0]?.[0] || 'profile';
    application.paint();
    return true;
  }
  return false;
}
/**
 * Открывает либо закрывает мобильное меню.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function toggleNavigation({
  el,
  action
}) {
  if (action === 'menu') {
    const open = document.querySelector('.sidebar').classList.toggle('mobile-open');
    el.setAttribute('aria-expanded', String(open));
    return true;
  }
  return false;
}
/**
 * Открывает подробные ответы студентов по заявке.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function showResponses({
  action
}) {
  if (action === 'responses') {
    applicationState.detailTab = 'responses';
    application.paint();
    return true;
  }
  return false;
}
