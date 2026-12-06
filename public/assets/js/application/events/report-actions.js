/**
 * Обработчики декларативных действий интерфейса.
 * @module application/events/report-actions.js
 */

import { application, applicationState } from "../context.js";
/**
 * Сбрасывает фильтры аналитики и загружает исходный список.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function resetAnalytics({
  el,
  action
}) {
  if (action === 'analytics-reset') {
    application.run(() => application.loadAnalytics({
      ...applicationState.defaultAnalyticsFilters
    }), el);
    return true;
  }
  return false;
}
/**
 * Повторяет неудавшуюся загрузку аналитики.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function retryAnalytics({
  el,
  action
}) {
  if (action === 'analytics-retry') {
    application.run(() => application.loadAnalytics(), el);
    return true;
  }
  return false;
}
/**
 * Загружает выбранную серверную страницу аналитики.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function changeAnalyticsPage({
  el,
  action
}) {
  if (action === 'analytics-page') {
    application.run(async () => {
      await application.loadAnalytics({
        ...applicationState.analyticsFilters,
        page: Number(el.dataset.reportPage)
      });
      if (!applicationState.analyticsError) application.focusReportStart('analytics-requests');
    }, el);
    return true;
  }
  return false;
}
/**
 * Открывает форму нового пользовательского отзыва.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function openFeedbackForm({
  action
}) {
  if (action === 'feedback-open') {
    application.feedbackForm();
    return true;
  }
  return false;
}
