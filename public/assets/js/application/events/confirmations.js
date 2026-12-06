/**
 * Обработчики декларативных действий интерфейса.
 * @module application/events/confirmations.js
 */

import { application, applicationState } from "../context.js";
import { reservationConfirmation, declineConfirmation } from "../../invitation-ui.js";
/**
 * Предупреждает о записи в резерв перед отправкой решения.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @param {string} options.id Идентификатор записи; не подменяет проверку серверных прав.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function confirmReserve({
  action,
  id
}) {
  if (action === 'reserve') {
    application.confirmDialog(reservationConfirmation.title, reservationConfirmation.text, 'confirm-reserve', id, reservationConfirmation.button);
    return true;
  }
  return false;
}
/**
 * Предупреждает об окончательном отказе для этой заявки.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @param {string} options.id Идентификатор записи; не подменяет проверку серверных прав.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function confirmDecline({
  action,
  id
}) {
  if (action === 'decline') {
    application.confirmDialog(declineConfirmation.title, declineConfirmation.text, 'confirm-decline', id, declineConfirmation.button);
    return true;
  }
  return false;
}
/**
 * Предупреждает об окончательном выходе из участия либо резерва.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @param {string} options.id Идентификатор записи; не подменяет проверку серверных прав.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function confirmWithdraw({
  action,
  id
}) {
  if (action === 'withdraw') {
    const reserved = applicationState.workspace.invitations.find(item => item.id === id)?.response === 'reserved';
    application.confirmDialog(reserved ? 'Выйти из резерва?' : 'Отменить своё участие?', reserved ? 'Вы выйдете из очереди запасных. После выхода повторно записаться на эту заявку нельзя.' : 'Ваше место освободится. После отмены повторно записаться на эту заявку нельзя.', 'confirm-withdraw', id);
    return true;
  }
  return false;
}
/**
 * Запрашивает подтверждение отмены либо завершения своей заявки.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @param {string} options.id Идентификатор записи; не подменяет проверку серверных прав.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function confirmLifecycle({
  action,
  id
}) {
  if (action === 'cancel' || action === 'complete') {
    application.confirmDialog(action === 'cancel' ? 'Отменить заявку?' : 'Завершить мероприятие?', action === 'cancel' ? 'Набор остановится, приглашения получат статус отмены.' : 'Мероприятие будет перенесено в архив. Заполненный лимит сам по себе не завершает мероприятие.', `confirm-${action}`, id);
    return true;
  }
  return false;
}
/**
 * Запрашивает подтверждение отказа в рассылке группе.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @param {string} options.id Идентификатор записи; не подменяет проверку серверных прав.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function confirmGroupRejection({
  action,
  id
}) {
  if (action === 'reject') {
    application.confirmDialog('Отклонить распространение?', 'Студенты этой группы не получат приглашение. Решение не перенаправляется другому представителю.', 'confirm-reject', id);
    return true;
  }
  return false;
}
/**
 * Запрашивает подтверждение удаления локальных вымышленных правок.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function confirmDemoReset({
  action
}) {
  if (action === 'reset-demo') {
    application.confirmDialog('Сбросить демонстрацию?', 'Все внесённые в этом браузере демонстрационные изменения будут заменены исходными примерами.', 'confirm-reset');
    return true;
  }
  return false;
}
