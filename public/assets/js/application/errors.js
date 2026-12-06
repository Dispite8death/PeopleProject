/**
 * Оркестрация состояния и сценариев приложения.
 * @module application/errors.js
 */

import { applicationState, application } from "./context.js";
import { toast, closeModal } from "../ui.js";
/**
 * Преобразует серверные ошибки полей в понятный текст формы или сообщения.
 * @param {Error|Object} error Ошибка с безопасными message, code и полями валидации.
 * @param {boolean} inModal Показывать ошибку внутри текущего диалога.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function showError(error, inModal = false) {
  const holder = inModal ? document.querySelector('#modal .form-error') : null;
  const labels = {
    title: 'Название',
    description: 'Описание',
    location: 'Место',
    limit: 'Лимит',
    name: 'Имя / название',
    email: 'Email',
    roles: 'Роли',
    groupId: 'Группа',
    groupIds: 'Группы',
    curatorId: 'Куратор',
    leaderId: 'Староста',
    startsAt: 'Начало',
    endsAt: 'Окончание',
    kind: 'Тип сообщения',
    rating: 'Оценка',
    message: 'Текст отзыва',
    context: 'Раздел'
  };
  const fieldMessages = Object.entries(error.fields || {}).flatMap(([field, value]) => (Array.isArray(value) ? value : [value]).map(item => ({
    field,
    message: typeof item === 'string' ? item : item?.message
  }))).filter(item => item.message).map(({
    field,
    message
  }) => `${labels[field] || field}: ${message}`);
  const messages = fieldMessages.length ? fieldMessages : [error.message || 'Не удалось выполнить действие.'];
  const text = [...new Set(messages)].join(' ');
  if (holder) {
    holder.textContent = text;
    holder.hidden = false;
    holder.focus();
  } else toast(text);
}
/**
 * Выполняет одну команду интерфейса, блокируя повторное нажатие и показывая ошибку.
 * @param {string} action Допустимое доменное действие либо команда интерфейса.
 * @param {HTMLElement} element Контейнер, в котором обновляется статус либо фокус.
 * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
async function run(action, element) {
  if (applicationState.busy) return;
  applicationState.busy = true;
  if (element) element.disabled = true;
  try {
    await action();
  } catch (error) {
    if (error.code === 'UNAUTHORIZED' && applicationState.config.mode === 'http') {
      closeModal();
      application.renderLogin(error.message);
    } else showError(error, document.querySelector('#modal').open);
  } finally {
    applicationState.busy = false;
    if (element?.isConnected) element.disabled = false;
  }
}
Object.assign(application, {
  showError,
  run
});
