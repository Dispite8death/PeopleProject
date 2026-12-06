/**
 * Обработчики декларативных действий интерфейса.
 * @module application/events/access-actions.js
 */

import { applicationState, application } from "../context.js";
import { openModal } from "../../ui.js";
/**
 * Удаляет секрет ссылки из памяти и показывает вход.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function backToLogin({
  action
}) {
  if (action === 'access-login') {
    if (!applicationState.busy) {
      applicationState.accessToken = null;
      application.renderLogin();
    }
    return true;
  }
  return false;
}
/**
 * Объясняет получение доступа через администратора.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function showAccessHelp({
  action
}) {
  if (action === 'access-help') {
    openModal(`<h2 id="dialog-title">Как получить доступ</h2>
<p>Для первого входа или восстановления пароля обратитесь к администратору платформы. Он выдаст вам одноразовую ссылку, по которой вы сами установите пароль.</p>
<p class="field-note">Если срок ссылки истёк, попросите новую. Пароль сообщать администратору не нужно.</p>
<div class="form-footer">${application.button('Понятно', 'close-modal', 'button primary')}</div>`);
    return true;
  }
  return false;
}
/**
 * Запрашивает подтверждение выдачи ссылки выбранному пользователю.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @param {string} options.id Идентификатор записи; не подменяет проверку серверных прав.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function requestAccountLink({
  action,
  id
}) {
  if (action === 'issue-access') {
    application.issueAccessPrompt(applicationState.workspace.users.find(u => u.id === id));
    return true;
  }
  return false;
}
/**
 * Завершает серверную сессию и принимает новый CSRF.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {HTMLElement} options.el Элемент с декларативными data-параметрами действия.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function logout({
  el,
  action
}) {
  if (action === 'logout') {
    application.run(async () => {
      await applicationState.api.logout();
      applicationState.feedbackItems = [];
      application.renderLogin();
    }, el);
    return true;
  }
  return false;
}
/**
 * Показывает только макет входа в изолированной демонстрации.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {string} options.action Допустимое доменное действие либо команда интерфейса.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function showDemoLogin({
  action
}) {
  if (action === 'login') {
    openModal(`<h2 id="dialog-title">Вход в ПОКЕМОН</h2>
<p class="modal-intro">Макет формы. Настоящая авторизация пока не подключена.</p>
<form id="login-form">
<label>Email<input type="email" name="email" placeholder="name@university.ru" required autocomplete="off"></label>
<label>Пароль<input type="password" name="password" required autocomplete="off"></label>
<div class="form-footer"><button class="button primary" type="submit">Войти</button></div></form>`);
    return true;
  }
  return false;
}
