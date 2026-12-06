/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module invitation-ui.js
 */

import { esc, icon } from './ui.js';
export const reservationConfirmation = {
  title: 'Встать в резерв?',
  text: 'Основного места сейчас нет. Вы войдёте в резерв. До начала мероприятия система автоматически подтвердит ваше участие, если освободится место и подойдёт ваша очередь. После выхода из резерва повторно записаться на эту заявку нельзя.',
  button: 'Встать в резерв'
};
export const declineConfirmation = {
  title: 'Отказаться от участия?',
  text: 'Вы откажетесь от этой заявки, включая возможность встать в резерв. После отказа повторно записаться на эту заявку нельзя. На другие заявки это не повлияет.',
  button: 'Отказаться'
};
/**
 * Преобразует счётчик API в конечное неотрицательное целое число.
 * @param {unknown} value Значение, допустимость которого определяется проверкой функции.
 * @returns {number} Конечное неотрицательное число для индикатора набора.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
const count = value => Number.isInteger(value) && value >= 0 ? value : 0;
const participationCommands = new Map([['accept', 'accept'], ['confirm-decline', 'decline'], ['confirm-withdraw', 'withdraw'], ['confirm-reserve', 'reserve']]);
/**
 * Соотносит действие кнопки с разрешённой серверной командой приглашения.
 * @param {string} action Допустимое доменное действие либо команда интерфейса.
 * @returns {string|null} Команда API для кнопки приглашения либо null для неизвестного действия.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function invitationCommand(action) {
  return participationCommands.get(action) || null;
}
/**
 * Отрисовывает данные приглашения.
 * @param {Object} invitation Личное приглашение и сохранённое состояние ответа.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
 */
export function renderInvitationParticipation(invitation) {
  const request = invitation.request,
    allowed = invitation.allowedActions || [];
  const reserved = invitation.state === 'reserved';
  const position = Number.isInteger(invitation.reservationPosition) && invitation.reservationPosition > 0 ? invitation.reservationPosition : null;
  const limit = request.limit === null ? null : count(request.limit);
  const places = limit === null ? 'Количество участников не ограничено' : `Основных мест свободно: ${Math.max(0, limit - count(request.participantCount))} из ${limit}`;
  const ownStatus = reserved ? `<p class="reservation-status"><strong>Вы в резерве${position ? ` · место в очереди ${position}` : ''}.</strong> ${allowed.includes('withdraw') ? 'Основное участие пока не подтверждено. До начала мероприятия подходящий участник очереди будет записан автоматически, если освободится место.' : 'Изменение участия сейчас недоступно.'}</p>` : allowed.includes('reserve') ? '<p class="reservation-status">Основные места заняты. Войти в резерв можно только после отдельного подтверждения.</p>' : '';
  /**
   * Создаёт кнопку декларативной команды без inline-обработчика.
   * @param {string} label Понятная подпись элемента интерфейса.
   * @param {string} action Допустимое доменное действие либо команда интерфейса.
   * @param {boolean} primary Выделить кнопку как основное действие.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
   */
  const button = (label, action, primary = false) => `<button class="button ${primary ? 'primary' : 'secondary'}" data-action="${action}" data-id="${esc(invitation.id)}">${label}</button>`;
  let actions = '';
  if (allowed.includes('accept')) actions += button(icon('check') + ' Принять участие', 'accept', true);
  if (allowed.includes('reserve')) actions += button('Встать в резерв', 'reserve', true);
  if (allowed.includes('decline')) actions += button('Отказаться', 'decline');
  if (allowed.includes('withdraw')) actions += button(invitation.response === 'reserved' ? 'Выйти из резерва' : 'Отменить участие', 'withdraw');
  return `<p class="available-places">${places} · В резерве: ${count(request.reservedCount)}</p>
<p class="field-note">Записаться, выйти из резерва или отменить участие можно только до начала мероприятия.</p>${ownStatus}<div class="student-actions">${actions || '<span class="muted">Доступных действий нет</span>'}</div>`;
}
