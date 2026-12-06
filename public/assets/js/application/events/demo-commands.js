/**
 * Обработчики декларативных действий интерфейса.
 * @module application/events/demo-commands.js
 */

import { applicationState, application } from "../context.js";
import { closeModal, toast } from "../../ui.js";
/**
 * Меняет вымышленного участника и сценарий только локальной демонстрации.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {Promise<boolean>} Асинхронный результат; ошибка передаётся общему обработчику.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export async function applyDemoActor({
  action
}) {
  if (action === 'apply-demo') {
    await applicationState.api.setActor(document.querySelector('#demo-actor').value);
    await applicationState.api.setScenario(document.querySelector('#demo-scenario').value);
    closeModal();
    applicationState.page = 'requests';
    applicationState.tab = 'all';
    applicationState.search = '';
    try {
      await application.reload();
    } catch (e) {
      application.renderLoadError(e);
    }
    return true;
  }
  return false;
}
/**
 * Восстанавливает исходный вымышленный набор локальной демонстрации.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {Promise<boolean>} Асинхронный результат; ошибка передаётся общему обработчику.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export async function resetDemo({
  action
}) {
  if (action === 'confirm-reset') {
    await applicationState.api.reset();
    applicationState.actors = await applicationState.api.getDemoActors();
    applicationState.page = 'requests';
    closeModal();
    await application.reload();
    toast('Демонстрационные данные восстановлены');
    return true;
  }
  return false;
}
