/**
 * Оркестрация состояния и сценариев приложения.
 * @module application/shell.js
 */
import { mayCreateRequest } from './policy.js';
import { applicationState, application } from "./context.js";
import { icon, esc, initials, time, emptyState, date, groupName } from "../ui.js";
import { roleNames } from "../domain.js";
import { renderAnalytics } from "../reports-ui.js";
/**
 * Отрисовывает оболочку кабинета, меню и текущий раздел.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Может менять состояние интерфейса или DOM; сетевые изменения проходят через API.
 */
function shell() {
  applicationState.authView = false;
  const u = applicationState.workspace.viewer,
    nav = allowedNavigation();
  if (!nav.some(n => n[0] === applicationState.page) && !['detail', 'profile', 'notifications', 'help'].includes(applicationState.page)) applicationState.page = nav[0]?.[0] || 'profile';
  applicationState.root.innerHTML = `<aside class="sidebar" id="sidebar"><a class="brand" href="#" data-action="home"><span class="brand-symbol">П<span></span></span><span>ПОКЕМОН<small>университет вместе</small></span></a>

<div class="workspace-label">РАБОЧЕЕ ПРОСТРАНСТВО</div>
<nav aria-label="Основная навигация">${nav.map(n => `<button class="nav-item ${applicationState.page === n[0] || applicationState.page === 'detail' && n[0] === (applicationState.detailIsAnalytics ? applicationState.detailAnalyticsOrigin : 'requests') ? 'active' : ''}" data-page="${n[0]}">${icon(n[1])}<span>${n[2]}</span>${n[0] === 'approvals' ? `<span class="nav-count">${applicationState.workspace.approvals.filter(a => a.decision === 'pending').length}</span>` : ''}</button>`).join('')}</nav>

<div class="sidebar-bottom">
<div class="together-card">${icon('spark')}<strong>Хорошие дела начинаются<br>с небольшой команды</strong>
<p>Находите людей для того,<br>что важно университету.</p></div><button class="nav-item" data-page="help">${icon('info')}<span>Как это работает</span></button><button class="profile-button" data-page="profile"><span class="avatar">${esc(initials(u.name))}</span><span><strong>${esc(u.name)}</strong><small>${u.roles.map(r => roleNames[r]).join(' · ')}</small></span>${icon('chevron')}</button></div></aside>

<div class="main-shell">
<header class="topbar"><button class="icon-button mobile-menu" data-action="menu" aria-label="Открыть навигацию" aria-controls="sidebar" aria-expanded="false">${icon('menu')}</button>
<div class="breadcrumb">Университет <span>/</span> <strong>${esc(applicationState.page === 'detail' ? 'Карточка заявки' : applicationState.navigation.find(n => n[0] === applicationState.page)?.[2] || {
    profile: 'Профиль',
    notifications: 'Уведомления',
    help: 'Как это работает'
  }[applicationState.page])}</strong></div>
<div class="topbar-actions"><span class="timezone">${icon('clock')} Магадан, UTC+11</span><button class="icon-button notification-button" data-page="notifications" aria-label="Уведомления">${icon('bell')}</button><button class="avatar small" data-page="profile" aria-label="Открыть профиль">${esc(initials(u.name))}</button></div></header>
 ${applicationState.config.mode === 'demo' ? `<div class="demo-bar">
<div><span class="demo-dot"></span><strong>Демонстрационный режим</strong><span class="demo-explanation">Вымышленные данные · изменения сохраняются в этом браузере</span></div><button data-action="demo-settings">Сменить пользователя ${icon('settings')}</button></div>` : `<div class="live-bar"><span role="status">${applicationState.refreshedAt ? `Обновлено в ${esc(time(applicationState.refreshedAt))}` : ''}</span>
<div class="live-actions">${button('Обновить', 'refresh-workspace', 'button secondary')}${button('Выйти', 'logout', 'button secondary')}</div></div>`}

<main id="main" tabindex="-1">${content()}</main>
<footer class="page-footer"><span>ПОКЕМОН · платформа университетских инициатив</span><span>Время указано по Магадану</span></footer></div>`;
}
/**
 * Формирует единый заголовок раздела и его основные действия.
 * @param {string} eyebrow Короткая надпись над заголовком раздела.
 * @param {string} title Заголовок элемента интерфейса.
 * @param {string} description Пояснение раздела или события.
 * @param {string} actions Разметка разрешённых кнопок собственного шаблона.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function pageHeader(eyebrow, title, description, actions = '') {
  return `<div class="page-heading">
<div>
<div class="eyebrow">${eyebrow}</div>
<h1>${title}</h1>
<p>${description}</p></div>
<div class="heading-actions">${actions}</div></div>`;
}
/**
 * Выбирает представление активного раздела без выполнения API-команд.
 * @returns {string} Разметка активного разрешённого раздела.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function content() {
  if (applicationState.page === 'requests') return application.requestsPage();
  if (applicationState.page === 'approvals') return application.approvalsPage();
  if (applicationState.page === 'invitations' || applicationState.page === 'participation') return application.invitationsPage();
  if (applicationState.page === 'detail') return application.detailPage();
  if (applicationState.page === 'feedback') return application.feedbackPage();
  if (applicationState.page === 'analytics') return renderAnalytics(applicationState.analyticsData, {
    filters: applicationState.analyticsFilters,
    loading: applicationState.analyticsLoading,
    error: applicationState.analyticsError
  });
  if (applicationState.page === 'schedules') return applicationState.scheduleManager.render();
  if (applicationState.page === 'mailqueue') return applicationState.emailQueueManager.render();
  if (applicationState.page === 'profiles') return applicationState.participationProfiles.render();
  if (applicationState.page === 'users' || applicationState.page === 'groups') return application.adminPage();
  if (applicationState.page === 'profile') return application.profilePage();
  if (applicationState.page === 'notifications') return `${pageHeader('ЛИЧНЫЙ КАБИНЕТ', 'Уведомления', 'Важное о ваших заявках и участии')}<section class="panel notification-list">${!applicationState.workspace.notifications.length ? emptyState('Уведомлений пока нет', 'Здесь появятся сообщения о ваших заявках и участии.') : ''}${applicationState.workspace.notifications.map(n => `<article>${icon('bell')}<div>
<h3>${esc(n.title)}</h3>${n.createdAt ? `<time class="field-note" datetime="${esc(n.createdAt)}">${esc(date(n.createdAt, {
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit'
  }))}</time>` : ''}<p>${esc(n.text)}</p>${n.requestId ? `<button class="text-button" data-detail="${esc(n.requestId)}">Открыть заявку ${icon('arrow')}</button>` : ''}</div></article>`).join('')}</section>`;
  return application.helpPage();
}
/**
 * Выбирает разделы по роли; в SDO создание заявок доступно в интерфейсе только администратору.
 * @returns {Array<Array<string>>} Пункты меню, допустимые для роли и режима приложения.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function allowedNavigation() {
  return applicationState.navigation.filter(n => !(applicationState.config.mode === 'demo' && ['feedback', 'analytics', 'schedules', 'mailqueue', 'profiles'].includes(n[0]))).filter(n => n[3] === 'representative' ? applicationState.workspace.viewer.roles.some(r => ['curator', 'leader'].includes(r)) : n[3] === 'teacher' ? mayCreateRequest(applicationState.config, applicationState.workspace.viewer) : applicationState.workspace.viewer.roles.includes(n[3]));
}
/**
 * Получает название группы из текущего рабочего пространства.
 * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function nameOfGroup(id) {
  return groupName(applicationState.workspace.groups, id);
}
/**
 * Создаёт кнопку декларативной команды без inline-обработчика.
 * @param {string} text Текст поля либо безопасного уведомления.
 * @param {string} action Допустимое доменное действие либо команда интерфейса.
 * @param {string} cls CSS-классы собственного элемента управления.
 * @param {string} extra Дополнительные атрибуты собственного шаблона; не принимать сырой пользовательский HTML.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function button(text, action, cls = 'button secondary', extra = '') {
  return `<button class="${cls}" data-action="${action}" ${extra}>${text}</button>`;
}
/**
 * Перерисовывает кабинет и обновляет индикаторы заполнения.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Может менять состояние интерфейса или DOM; сетевые изменения проходят через API.
 */
function paint() {
  shell();
  for (const el of document.querySelectorAll('[data-progress]')) el.style.width = `${el.dataset.progress}%`;
}
/**
 * Применяет рассчитанные значения ширины к индикаторам набора.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function setProgress() {
  for (const el of document.querySelectorAll('[data-progress]')) el.style.width = `${el.dataset.progress}%`;
}
Object.assign(application, {
  shell,
  pageHeader,
  content,
  allowedNavigation,
  nameOfGroup,
  button,
  paint,
  setProgress
});
