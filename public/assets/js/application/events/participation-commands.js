/**
 * Обработчики декларативных действий интерфейса.
 * @module application/events/participation-commands.js
 */

import { applicationState, application } from "../context.js";
import { closeModal, toast } from "../../ui.js";
import { invitationCommand, reservationConfirmation } from "../../invitation-ui.js";
/**
 * Сохраняет согласование либо отказ ответственного за группу.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @param {string} options.id Идентификатор записи; не подменяет проверку серверных прав.
 * @returns {Promise<boolean>} Асинхронный результат; ошибка передаётся общему обработчику.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export async function decideGroup({
  action,
  id
}) {
  if (['approve', 'confirm-reject'].includes(action)) {
    await applicationState.api.decideGroup(id, action === 'approve' ? 'approved' : 'rejected');
    closeModal();
    await application.reload();
    toast(action === 'approve' ? 'Рассылка группе разрешена' : 'Рассылка группе отклонена');
    return true;
  }
  return false;
}
/**
 * Сохраняет личный ответ и при гонке мест предлагает явный резерв.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @param {string} options.id Идентификатор записи; не подменяет проверку серверных прав.
 * @returns {Promise<boolean>} Асинхронный результат; ошибка передаётся общему обработчику.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export async function respondParticipation({
  action,
  id
}) {
  const participationCommand = invitationCommand(action);
  if (participationCommand) {
    let result;
    try {
      result = await applicationState.api.respondInvitation(id, participationCommand);
    } catch (error) {
      if (['EVENT_STARTED', 'EVENT_ENDED'].includes(error.code)) {
        closeModal();
        await application.reload();
        toast(error.code === 'EVENT_STARTED' ? 'Мероприятие уже началось. Запись и отмена участия закрыты.' : 'Мероприятие уже закончилось. Ответы больше не принимаются.');
        return true;
      }
      if (action !== 'accept' || error.code !== 'CAPACITY_FULL') throw error;
      closeModal();
      await application.reload();
      if (applicationState.workspace.invitations.find(item => item.id === id)?.allowedActions.includes('reserve')) application.confirmDialog(reservationConfirmation.title, reservationConfirmation.text, 'confirm-reserve', id, reservationConfirmation.button);else toast('Список приглашений обновлён. Проверьте доступные действия.');
      return true;
    }
    closeModal();
    await application.reload();
    toast(result.response === 'reserved' ? `Вы в резерве${Number.isInteger(result.reservationPosition) ? `. Место в очереди: ${result.reservationPosition}` : ''}.` : result.response === 'accepted' ? 'Ваше участие подтверждено' : participationCommand === 'decline' ? 'Отказ сохранён. Повторная запись на эту заявку недоступна.' : 'Вы вышли из заявки. Повторная запись недоступна.');
    return true;
  }
  return false;
}
/**
 * Сохраняет отмену либо завершение собственной заявки.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @param {string} options.id Идентификатор записи; не подменяет проверку серверных прав.
 * @returns {Promise<boolean>} Асинхронный результат; ошибка передаётся общему обработчику.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export async function updateLifecycle({
  action,
  id
}) {
  if (action === 'confirm-cancel' || action === 'confirm-complete') {
    await applicationState.api.changeLifecycle(id, action === 'confirm-cancel' ? 'cancel' : 'complete');
    closeModal();
    applicationState.workspace = await applicationState.api.getWorkspace();
    await application.loadDetail(id);
    toast('Состояние заявки обновлено');
    return true;
  }
  return false;
}
