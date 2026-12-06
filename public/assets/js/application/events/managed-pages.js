/**
 * Обработчики декларативных действий интерфейса.
 * @module application/events/managed-pages.js
 */

import { applicationState, application } from "../context.js";
import { toast } from "../../ui.js";
/**
 * Передаёт нажатие редактору расписания, если это его команда.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {Event} options.event Событие DOM; стандартное действие может быть отменено.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function scheduleInteraction({
  event,
  el
}) {
  if (applicationState.scheduleManager.handleClick(event, el)) return true;
  return false;
}
/**
 * Передаёт нажатие менеджеру почтовой очереди.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {Event} options.event Событие DOM; стандартное действие может быть отменено.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function mailInteraction({
  event,
  el
}) {
  if (applicationState.emailQueueManager.handleClick(event, el)) return true;
  return false;
}
/**
 * Передаёт нажатие менеджеру профилей участия.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {Event} options.event Событие DOM; стандартное действие может быть отменено.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function profilesInteraction({
  event,
  el
}) {
  if (applicationState.participationProfiles.handleClick(event, el)) return true;
  return false;
}
/**
 * Запрашивает сохранение либо явный отказ от правок перед уходом из расписания.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {Event} options.event Событие DOM; стандартное действие может быть отменено.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function guardScheduleNavigation({
  event,
  el
}) {
  if (applicationState.page === 'schedules' && (el.dataset.page || ['home', 'back', 'logout', 'refresh-workspace'].includes(el.dataset.action)) && !el.dataset.scheduleLeaveApproved) {
    event.preventDefault();
    applicationState.scheduleManager.guard(() => {
      el.dataset.scheduleLeaveApproved = 'true';
      el.click();
      delete el.dataset.scheduleLeaveApproved;
    });
    return true;
  }
  return false;
}
/**
 * Загружает административный редактор расписаний.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function openSchedules({
  el
}) {
  if (el.dataset.page === 'schedules') {
    if (applicationState.config.mode !== 'http' || !applicationState.workspace.viewer.roles.includes('admin')) return true;
    application.run(async () => {
      applicationState.page = 'schedules';
      await applicationState.scheduleManager.load();
    }, el);
    return true;
  }
  return false;
}
/**
 * Загружает административную почтовую очередь.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function openMailQueue({
  el
}) {
  if (el.dataset.page === 'mailqueue') {
    if (applicationState.config.mode !== 'http' || !applicationState.workspace.viewer.roles.includes('admin')) return true;
    application.run(async () => {
      applicationState.page = 'mailqueue';
      await applicationState.emailQueueManager.load();
    }, el);
    return true;
  }
  return false;
}
/**
 * Загружает профили участия для администратора.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function openProfiles({
  el
}) {
  if (el.dataset.page === 'profiles') {
    if (applicationState.config.mode !== 'http' || !applicationState.workspace.viewer.roles.includes('admin')) return true;
    application.run(async () => {
      applicationState.page = 'profiles';
      await applicationState.participationProfiles.load();
    }, el);
    return true;
  }
  return false;
}
/**
 * Обновляет каталог и активный редактор расписания.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function refreshSchedules({
  el
}) {
  if (applicationState.page === 'schedules' && el.dataset.action === 'refresh-workspace') {
    application.run(async () => {
      applicationState.workspace = await applicationState.api.getWorkspace();
      await applicationState.scheduleManager.load();
      toast('Расписание обновлено');
    }, el);
    return true;
  }
  return false;
}
/**
 * Обновляет рабочее пространство и состояние почтовой очереди.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function refreshMailQueue({
  el
}) {
  if (applicationState.page === 'mailqueue' && el.dataset.action === 'refresh-workspace') {
    application.run(async () => {
      applicationState.workspace = await applicationState.api.getWorkspace();
      await applicationState.emailQueueManager.load();
    }, el);
    return true;
  }
  return false;
}
/**
 * Обновляет рабочее пространство и текущую историю участия.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function refreshProfiles({
  el
}) {
  if (applicationState.page === 'profiles' && el.dataset.action === 'refresh-workspace') {
    application.run(async () => {
      applicationState.workspace = await applicationState.api.getWorkspace();
      await applicationState.participationProfiles.refresh();
    }, el);
    return true;
  }
  return false;
}
