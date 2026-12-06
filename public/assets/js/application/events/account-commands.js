/**
 * Обработчики декларативных действий интерфейса.
 * @module application/events/account-commands.js
 */

import { applicationState, application } from "../context.js";
import { toast } from "../../ui.js";
/**
 * Получает одноразовую ссылку и показывает её администратору один раз.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @param {string} options.id Идентификатор записи; не подменяет проверку серверных прав.
 * @returns {Promise<boolean>} Асинхронный результат; ошибка передаётся общему обработчику.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export async function issueAccountAccess({
  action,
  id
}) {
  if (action === 'confirm-issue-access') {
    const user = applicationState.workspace.users.find(u => u.id === id);
    const result = await applicationState.api.issueAccess(id);
    application.showAccessLink(user, result);
    return true;
  }
  return false;
}
/**
 * Копирует показанную ссылку в буфер либо предлагает ручное копирование.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {Promise<boolean>} Асинхронный результат; ошибка передаётся общему обработчику.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export async function copyAccountAccess({
  action
}) {
  if (action === 'copy-access-link') {
    if (applicationState.issuedAccess) {
      try {
        await navigator.clipboard.writeText(applicationState.issuedAccess);
        toast('Ссылка скопирована');
      } catch {
        toast('Выделите ссылку в поле и скопируйте её вручную.');
      }
    }
    return true;
  }
  return false;
}
