/**
 * Оркестрация состояния и сценариев приложения.
 * @module application/auth.js
 */

import { applicationState, application } from "./context.js";
import { icon, esc } from "../ui.js";
import { readAccessFragment, passwordError } from "../account-access.js";
import { createDataSource } from "../data-source.js";
/**
 * Показывает безопасную ошибку загрузки либо возвращает к входу.
 * @param {Error|Object} error Ошибка с безопасными message, code и полями валидации.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
 */
function renderLoadError(error) {
  if (error.code === 'UNAUTHORIZED') {
    renderLogin();
    return;
  }
  applicationState.root.innerHTML = `<main class="initial-loading">
<div class="error-symbol">${icon('info')}</div>
<h1>Не удалось загрузить кабинет</h1>
<p>${esc(error.message)}</p>${application.button('Повторить попытку', 'retry', 'button primary')}</main>`;
}
/**
 * Извлекает секрет ссылки из фрагмента и удаляет его из адресной строки.
 * @returns {{present:boolean,token:string|null}} Признак ссылки и проверенный секрет; адресная строка уже очищена.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function takeAccessFromAddress() {
  const incoming = readAccessFragment(location.hash);
  if (incoming.present) history.replaceState(null, '', location.pathname + location.search);
  return incoming;
}
/**
 * Создаёт источник данных, открывает кабинет или форму доступа и сообщает о готовности.
 * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
async function initialize() {
  try {
    const incomingAccess = takeAccessFromAddress();
    applicationState.api = await createDataSource(applicationState.config);
    if (incomingAccess.present) {
      applicationState.accessToken = incomingAccess.token;
      renderAccessPage();
    } else {
      if (applicationState.config.mode === 'demo') applicationState.actors = await applicationState.api.getDemoActors();
      await application.reload();
    }
  } catch (error) {
    renderLoadError(error);
  }
  window.dispatchEvent(new Event('pokemon:ready'));
}
// Серверный вход использует ту же сессию, что и все запросы API.
/**
 * Отрисовывает общую оболочку входа и установки пароля.
 * @param {string} content Разметка собственного шаблона; пользовательские значения предварительно экранируются.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
 */
function renderAuthScreen(content) {
  applicationState.authView = true;
  applicationState.maxCode = null;
  applicationState.root.innerHTML = `<main class="auth-page" id="main" tabindex="-1">

<section class="auth-identity" aria-labelledby="auth-intro-title">

<div class="brand auth-brand"><span class="brand-symbol" aria-hidden="true">П<span></span></span><span>ПОКЕМОН<small>университет вместе</small></span></div>

<div class="auth-intro">
<p class="auth-eyebrow">ЗАЯВКИ И МЕРОПРИЯТИЯ</p>
<h2 id="auth-intro-title">Общее дело начинается с людей.</h2>
<p class="auth-description">Находите помощь, собирайте участников и следите за ответами в одном пространстве.</p>

<ol class="auth-journey"><li><span>01</span>Заявка о помощи или мероприятии</li><li><span>02</span>Согласование с представителем группы</li><li><span>03</span>Добровольное участие студентов</li></ol>
   </div>

<p class="auth-tagline">Для тех, кто организует.<br>И тех, кто готов помочь.</p>
  </section>

<section class="auth-access" aria-labelledby="auth-login-title">
<div class="auth-form-wrap">${content}</div></section>
 </main>`;
}
/**
 * Показывает форму входа и, когда настроено, ссылку университетской авторизации.
 * @param {string} message Текст результата или ошибки для пользователя.
 * @param {string} email Адрес электронной почты профиля.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
 */
function renderLogin(message = '', email = '') {
  applicationState.accessToken = null;
  const institutional = applicationState.config.portal?.mode === 'sdo';
  const introduction = institutional ? 'Кабинет студентов, кураторов и администраторов. Преподаватели подают заявки через 1С.' : 'Войдите, чтобы увидеть свои заявки и приглашения.';
  const institutionalLink = applicationState.config.portal?.institutionalLogin ? '<a class="button primary auth-submit" href="/api/v1/auth/institutional/start">Войти через вуз</a>' : '';
  renderAuthScreen(`<p class="auth-eyebrow">ЛИЧНЫЙ КАБИНЕТ</p>
<h1 id="auth-login-title">Вход в платформу</h1>
<p class="auth-form-intro">${esc(introduction)}</p>${institutionalLink}

<form id="login-form" class="auth-form" aria-describedby="auth-access-note${message ? ' login-error' : ''}">

<p class="auth-error" id="login-error" role="alert" aria-live="polite" aria-atomic="true" ${message ? '' : 'hidden'}>${esc(message)}</p>

<label for="login-email">Email<input id="login-email" name="email" type="email" required autocomplete="username" autocapitalize="none" spellcheck="false" placeholder="name@example.ru" value="${esc(email)}"></label>

<label for="login-password">Пароль<input id="login-password" name="password" type="password" required autocomplete="current-password" placeholder="Введите пароль"></label>
    <button class="button primary auth-submit" type="submit">Войти</button>
   </form>
   ${application.button('Не получается войти?', 'access-help', 'text-button auth-help')}

<p class="auth-access-note" id="auth-access-note">Доступ предоставляет администратор платформы.</p>
 `);
}
/**
 * Показывает установку пароля либо объяснение некорректной ссылки.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
 */
function renderAccessPage() {
  if (!applicationState.accessToken || applicationState.config.mode !== 'http') {
    applicationState.accessToken = null;
    renderAuthScreen(`<p class="auth-eyebrow">ДОСТУП К ПЛАТФОРМЕ</p>
<h1 id="auth-login-title">Ссылка недействительна</h1>
<p class="auth-form-intro">Проверьте, что скопировали ссылку целиком. Если срок действия истёк, попросите администратора выдать новую.</p>
<div class="auth-form">${application.button('Перейти ко входу', 'access-login', 'button primary auth-submit')}</div>`);
    return;
  }
  renderAuthScreen(`<p class="auth-eyebrow">ПЕРВЫЙ ВХОД И ВОССТАНОВЛЕНИЕ</p>
<h1 id="auth-login-title">Установите пароль</h1>
<p class="auth-form-intro">Задайте пароль для своей учётной записи. После сохранения войдите с ним и своим email.</p>
<form id="access-form" class="auth-form" aria-describedby="access-note">
<p id="access-error" class="auth-error" role="alert" tabindex="-1" hidden></p>
<label for="access-password">Новый пароль<input id="access-password" name="password" type="password" required minlength="12" maxlength="72" autocomplete="new-password" aria-describedby="access-note"></label>
<label for="access-password-repeat">Повторите пароль<input id="access-password-repeat" name="confirmation" type="password" required minlength="12" maxlength="72" autocomplete="new-password"></label>
<p class="field-note" id="access-note">Не менее 12 символов. Можно использовать длинную фразу, которую легко запомнить.</p><button class="button primary auth-submit" type="submit">Сохранить пароль</button></form>${application.button('Вернуться ко входу', 'access-login', 'text-button auth-help')}<p class="auth-access-note">Ссылка одноразовая. После установки пароля прежние сеансы этой учётной записи завершатся.</p>`);
}
/**
 * Проверяет повтор пароля и погашает одноразовую ссылку через API.
 * @param {HTMLFormElement} form Форма, значения которой читаются через FormData.
 * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Может менять состояние интерфейса или DOM; сетевые изменения проходят через API.
 */
async function submitAccess(form) {
  if (applicationState.busy) return;
  const values = new FormData(form),
    password = values.get('password'),
    problem = passwordError(password, values.get('confirmation'));
  const holder = form.querySelector('#access-error');
  /**
   * Выводит ошибку установки пароля в выделенный блок формы без вставки HTML.
   * @param {string} message Текст результата или ошибки для пользователя.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
   */
  const report = message => {
    holder.textContent = message;
    holder.hidden = false;
    holder.focus();
  };
  if (problem) {
    report(problem);
    return;
  }
  const submit = form.querySelector('[type="submit"]');
  applicationState.busy = true;
  submit.disabled = true;
  try {
    await applicationState.api.completeAccess(applicationState.accessToken, password);
    applicationState.accessToken = null;
    applicationState.workspace = null;
    applicationState.detail = null;
    applicationState.feedbackItems = [];
    renderAuthScreen(`<p class="auth-eyebrow">ДОСТУП ГОТОВ</p>
<h1 id="auth-login-title">Пароль установлен</h1>
<p class="auth-form-intro">Теперь войдите в платформу со своим email и новым паролем.</p>
<div class="auth-form">${application.button('Перейти ко входу', 'access-login', 'button primary auth-submit')}</div>`);
  } catch (error) {
    const fields = Object.values(error.fields || {}).flat().filter(value => typeof value === 'string');
    report(fields.length ? fields.join(' ') : error.message || 'Не удалось сохранить пароль.');
    if (error.code === 'NETWORK_ERROR') report('Сохранение не подтверждено. Попробуйте войти с новым паролем; если не получится, используйте ссылку ещё раз или попросите новую.');
  } finally {
    applicationState.busy = false;
    if (submit.isConnected) submit.disabled = false;
  }
}
/**
 * Отправляет учётные данные и после входа загружает разрешённый кабинет.
 * @param {HTMLFormElement} form Форма, значения которой читаются через FormData.
 * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Может менять состояние интерфейса или DOM; сетевые изменения проходят через API.
 */
async function submitLogin(form) {
  const submit = form.querySelector('[type="submit"]');
  submit.disabled = true;
  const values = new FormData(form);
  try {
    await applicationState.api.login(values.get('email'), values.get('password'));
    applicationState.page = 'requests';
    applicationState.tab = 'all';
    applicationState.search = '';
    applicationState.status = '';
    applicationState.dateFilter = '';
    applicationState.detail = null;
    await application.reload();
  } catch (error) {
    if (error.code === 'INVALID_CREDENTIALS' || error.code === 'CSRF_FAILED' || error.code === 'TOO_MANY_ATTEMPTS' || error.code === 'EXTERNAL_TEACHER_PORTAL') renderLogin(error.message, values.get('email'));else renderLoadError(error);
  } finally {
    submit.disabled = false;
  }
}
Object.assign(application, {
  renderLoadError,
  takeAccessFromAddress,
  initialize,
  renderAuthScreen,
  renderLogin,
  renderAccessPage,
  submitAccess,
  submitLogin
});
