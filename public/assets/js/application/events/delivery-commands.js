/**
 * Обработчики декларативных действий интерфейса.
 * @module application/events/delivery-commands.js
 */

import { applicationState, application } from "../context.js";
import { toast, closeModal } from "../../ui.js";
/**
 * Обновляет состояние привязки собственного MAX-профиля.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {Promise<boolean>} Асинхронный результат; ошибка передаётся общему обработчику.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export async function refreshMaxState({
  action
}) {
  if (action === 'max-refresh') {
    applicationState.workspace = await applicationState.api.getWorkspace();
    if (applicationState.workspace.max.linked) applicationState.maxCode = null;
    application.paint();
    return true;
  }
  return false;
}
/**
 * Сохраняет один выбранный канал внешних уведомлений.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {Promise<boolean>} Асинхронный результат; ошибка передаётся общему обработчику.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export async function setNotificationChannel({
  el,
  action
}) {
  if (action === 'notification-channel') {
    await applicationState.api.setNotificationChannel(el.dataset.channel);
    applicationState.workspace = await applicationState.api.getWorkspace();
    application.paint();
    toast('Способ получения уведомлений сохранён');
    return true;
  }
  return false;
}
/**
 * Меняет выбранное состояние уведомлений собственного MAX.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {Promise<boolean>} Асинхронный результат; ошибка передаётся общему обработчику.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export async function toggleMax({
  action
}) {
  if (action === 'max-toggle') {
    await applicationState.api.setMaxNotifications(!applicationState.workspace.max.notificationsEnabled);
    applicationState.workspace = await applicationState.api.getWorkspace();
    application.paint();
    toast('Настройки уведомлений сохранены');
    return true;
  }
  return false;
}
/**
 * Удаляет собственную привязку MAX после подтверждения.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {Promise<boolean>} Асинхронный результат; ошибка передаётся общему обработчику.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export async function unlinkMax({
  action
}) {
  if (action === 'confirm-max-unlink') {
    await applicationState.api.unlinkMax();
    applicationState.workspace = await applicationState.api.getWorkspace();
    applicationState.maxCode = null;
    closeModal();
    application.paint();
    toast('Привязка удалена');
    return true;
  }
  return false;
}
