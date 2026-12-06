/**
 * Обработчики декларативных действий интерфейса.
 * @module application/events/dialogs.js
 */

import { requestCloseModal } from "../../ui.js";
import { application, applicationState } from "../context.js";
/**
 * Закрывает окно и очищает показанную одноразовую ссылку доступа.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function closeDialog({
  action
}) {
  if (action === 'close-modal') {
    requestCloseModal();
    return true;
  }
  return false;
}
/**
 * Открывает форму новой заявки администратора.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function createRequest({
  action
}) {
  if (action === 'create') {
    application.requestForm();
    return true;
  }
  return false;
}
/**
 * Открывает правку разрешённых полей текущей заявки.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function editRequest({
  action
}) {
  if (action === 'edit') {
    application.requestForm(applicationState.detail.request);
    return true;
  }
  return false;
}
/**
 * Открывает запрос согласия на привязку MAX.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function showMaxConsent({
  action
}) {
  if (action === 'max-link') {
    application.maxConsent();
    return true;
  }
  return false;
}
/**
 * Объясняет последствия удаления собственной привязки MAX.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function confirmMaxUnlink({
  action
}) {
  if (action === 'max-unlink') {
    application.confirmDialog('Удалить привязку MAX?', applicationState.workspace.notificationDelivery?.channel === 'email' ? 'Доставка в MAX остановится. Выбранные уведомления по почте продолжат приходить. История в кабинете сохранится.' : 'Доставка в MAX остановится. Новые уведомления останутся на сайте; почта автоматически не включится. Её можно выбрать отдельно в профиле.', 'confirm-max-unlink');
    return true;
  }
  return false;
}
/**
 * Открывает выбор вымышленных участников демонстрации.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function showDemoSettings({
  action
}) {
  if (action === 'demo-settings') {
    application.demoSettings();
    return true;
  }
  return false;
}
/**
 * Открывает создание либо редактирование пользователя.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @param {string} options.id Идентификатор записи; не подменяет проверку серверных прав.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function editUser({
  action,
  id
}) {
  if (action === 'new-user' || action === 'edit-user') {
    application.userForm(applicationState.workspace.users.find(u => u.id === id));
    return true;
  }
  return false;
}
/**
 * Открывает создание либо редактирование учебной группы.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @param {string} options.id Идентификатор записи; не подменяет проверку серверных прав.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function editGroup({
  action,
  id
}) {
  if (action === 'new-group' || action === 'edit-group') {
    application.groupForm(applicationState.workspace.groups.find(g => g.id === id));
    return true;
  }
  return false;
}
