/**
 * Представление раздела кабинета.
 * @module application/pages/profile.js
 */

import { applicationState, application } from "../context.js";
import { esc, openModal, initials } from "../../ui.js";
import { roleNames } from "../../domain.js";
/**
 * Показывает один выбранный канал доставки и его доступность.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function notificationPanel() {
  if (applicationState.config.mode === 'demo') return '<h3>Уведомления</h3><p>В демонстрации сообщения доступны только в кабинете. Настройка почты и MAX доступна в серверном режиме.</p>';
  const state = applicationState.workspace.notificationDelivery;
  if (!state) return '<h3>Уведомления</h3><p>Не удалось получить настройки доставки. Нажмите «Обновить», чтобы проверить выбранный способ.</p>';
  const channelNames = {
    email: 'Электронная почта',
    max: 'MAX',
    none: 'Только на сайте'
  };
  const notice = state.channel === 'email' && !state.emailAvailable ? '<div class="notice compact"><p>Выбрана электронная почта. Отправка писем пока не настроена администратором; новые сообщения доступны в кабинете.</p></div>' : state.channel === 'max' && (!state.maxAvailable || !state.maxLinked) ? '<div class="notice compact"><p>Доставка в MAX сейчас недоступна. Уведомления сохраняются в кабинете; почта автоматически не включается.</p></div>' : '';
  return `<h3>Способ получения уведомлений</h3>
<p>Выбрано: <strong>${esc(channelNames[state.channel] || 'Только на сайте')}</strong>.</p>
<p>Электронная почта: <strong>${esc(state.email || applicationState.workspace.viewer.email)}</strong></p>${notice}<div class="max-actions">${application.button('Получать по почте', 'notification-channel', 'button secondary', `data-channel="email" aria-pressed="${state.channel === 'email'}" ${state.channel === 'email' ? 'disabled' : ''}`)}${state.maxLinked ? application.button('Получать в MAX', 'notification-channel', 'button secondary', `data-channel="max" aria-pressed="${state.channel === 'max'}" ${state.channel === 'max' || !state.maxAvailable ? 'disabled' : ''}`) : ''}${application.button('Только на сайте', 'notification-channel', 'button secondary', `data-channel="none" aria-pressed="${state.channel === 'none'}" ${state.channel === 'none' ? 'disabled' : ''}`)}</div>
<p class="field-note">Письма и MAX заменяют друг друга. История всегда доступна в кабинете. Смена способа действует для новых событий; прежние сообщения повторно не рассылаются.</p>
<p class="field-note">Чтобы изменить адрес почты, обратитесь к администратору.${!state.maxLinked ? ' Для уведомлений в MAX сначала привяжите профиль.' : ''}</p>`;
}
/**
 * Показывает привязку MAX, срок кода и действия собственного профиля.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function maxPanel() {
  const state = applicationState.workspace.max;
  if (applicationState.config.mode === 'demo') return '<h2>Уведомления в MAX</h2><p>Привязка доступна в серверном режиме. Демонстрация не отправляет сообщения.</p>';
  if (!state?.available) return `<h2>Уведомления в MAX</h2>
<p>Подключение мессенджера пока недоступно. Выбранный способ доставки указан в настройках уведомлений.</p>${state?.linked ? `<p>Привязка профиля сохранена.</p>${application.button('Удалить привязку', 'max-unlink', 'text-button')}` : ''}`;
  const code = applicationState.maxCode && new Date(applicationState.maxCode.expiresAt) > new Date() ? applicationState.maxCode : null;
  return `<h2>Уведомления в MAX</h2>
<p>Делодруг присылает личные уведомления вместо электронной почты. В сообщениях можно отвечать на приглашения и согласовывать рассылку своей группе. Подключение добровольное.</p>${state.linked ? `<p><strong>Профиль привязан.</strong> Доставка в MAX ${state.notificationsEnabled ? 'включена' : 'отключена'}.</p>
<div class="max-actions">${application.button(state.notificationsEnabled ? 'Отключить MAX' : 'Получать в MAX', 'max-toggle', 'button secondary')}${application.button('Удалить привязку', 'max-unlink', 'text-button')}</div>` : `${code ? `<div class="notice compact">
<p>Введите этот одноразовый код в личном чате с ботом:</p><strong class="max-link-code">${esc(code.code)}</strong>
<p>Действует до ${esc(new Date(code.expiresAt).toLocaleTimeString('ru-RU', {
    hour: '2-digit',
    minute: '2-digit'
  }))}. Не передавайте код другим людям.</p></div>` : ''}${application.button(code ? 'Получить новый код' : 'Привязать MAX', 'max-link', 'button primary')}`}<p>${state.botUrl ? `<a href="${esc(state.botUrl)}" target="_blank" rel="noopener noreferrer">Открыть Делодруга в MAX</a>` : ''}</p>${application.button('Обновить состояние', 'max-refresh', 'button secondary')}<p class="field-note">Отключение уведомлений сохраняет привязку: вы можете отвечать кнопками в уже полученных сообщениях. Чтобы прекратить связь с профилем, удалите привязку. Почту можно выбрать отдельно в настройках. Пароль от сайта боту не нужен.</p>`;
}
/**
 * Запрашивает согласие перед привязкой собственного профиля к MAX.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function maxConsent() {
  openModal(`<h2 id="dialog-title">Привязка профиля к MAX</h2>
<form id="max-link-form">
<div class="form-error" role="alert" tabindex="-1" hidden></div>
<p>После получения кода откройте личный чат с Делодругом и отправьте код туда. Будет сохранена связь вашего профиля с идентификатором MAX. После привязки новые уведомления будут приходить в MAX вместо электронной почты. Кнопками в боте можно отвечать на свои приглашения и согласовывать рассылку группе, если у вас есть такое право.</p>
<label class="check-option"><input name="consent" type="checkbox" required><span>Хочу привязать профиль, получать личные уведомления в MAX вместо почты и отвечать на приглашения и согласования кнопками бота. Я смогу отключить уведомления, выбрать почту или удалить привязку в любой момент.</span></label>
<div class="form-footer"><button type="button" class="button secondary" data-action="close-modal">Отмена</button><button class="button primary" type="submit">Получить код</button></div></form>`);
}
/**
 * Отрисовывает данные собственного профиля и настройки уведомлений.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function profilePage() {
  const u = applicationState.workspace.viewer;
  return `${application.pageHeader('ЛИЧНЫЙ КАБИНЕТ', 'Мой профиль', 'Ваши роли и способы получения уведомлений.')}<div class="detail-grid">
<section class="panel prose">
<div class="profile-heading"><span class="avatar large">${esc(initials(u.name))}</span>
<div>
<h2>${esc(u.name)}</h2>
<p>${esc(u.email)}</p></div></div>
<h3>Доступные роли</h3>
<div class="role-chips">${u.roles.map(r => `<span class="group-chip">${roleNames[r]}</span>`).join('')}</div>${u.groupId ? `<p>Учебная группа: <strong>${esc(application.nameOfGroup(u.groupId))}</strong></p>` : ''}<hr>${notificationPanel()}</section>
<section class="panel prose">${maxPanel()}</section></div>`;
}
Object.assign(application, {
  notificationPanel,
  maxPanel,
  maxConsent,
  profilePage
});
