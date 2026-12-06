/**
 * Обработчики декларативных действий интерфейса.
 * @module application/events/refresh-commands.js
 */

import { application } from "../context.js";
import { toast } from "../../ui.js";
/**
 * Повторно загружает активный раздел кабинета.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {Promise<boolean>} Асинхронный результат; ошибка передаётся общему обработчику.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export async function refreshWorkspace({
  action
}) {
  if (action === 'refresh-workspace') {
    await application.refreshCurrentPage();
    toast('Данные обновлены');
    return true;
  }
  return false;
}
/**
 * Обновляет список настоящих отзывов.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {Promise<boolean>} Асинхронный результат; ошибка передаётся общему обработчику.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export async function refreshFeedback({
  action
}) {
  if (action === 'feedback-refresh') {
    await application.loadFeedback();
    return true;
  }
  return false;
}
/**
 * Повторяет загрузку кабинета после ошибки.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {Promise<boolean>} Асинхронный результат; ошибка передаётся общему обработчику.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export async function retryLoad({
  action
}) {
  if (action === 'retry') {
    try {
      await application.reload();
    } catch (e) {
      application.renderLoadError(e);
    }
    return true;
  }
  return false;
}
