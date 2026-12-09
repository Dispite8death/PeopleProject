import {api, session} from './api.js';
import {$, notice, toast} from './dom.js';

let setupToken = '';
let setupId = '';
let qrUrl = '';
let onAuthenticated = () => {};

/** Очищает одноразовые секреты из DOM и памяти после завершения настройки. */
function clearFactor() {
  setupToken = '';
  setupId = '';
  $('setup-secret').textContent = '';
  $('setup-uri').textContent = '';
  $('factor-form').reset();
  $('setup-form').reset();
  $('setup-qr').removeAttribute('src');
  $('setup-qr').hidden = true;
  if (qrUrl) URL.revokeObjectURL(qrUrl);
  qrUrl = '';
}

/** Переключает оболочку только после подтверждённой сервером сессии. */
function authenticated(value) {
  session(value);
  clearFactor();
  $('login-form').reset();
  $('auth').hidden = true;
  $('app').hidden = false;
  notice('auth-notice');
  onAuthenticated(value);
}

/** Общая защита формы от повторного submit; пароль не сохраняется вне неё. */
async function submit(form, operation) {
  const button = form.querySelector('button[type="submit"]');
  button.disabled = true;
  notice('auth-notice');
  try { await operation(new FormData(form)); }
  catch (error) { notice('auth-notice', error.message, true); }
  finally { button.disabled = false; }
}

/** Двухэтапная настройка: QR только локальный SVG в img, никогда не innerHTML. */
async function beginSetup(data) {
  if (data.get('password') !== data.get('confirmation')) throw new Error('Пароли не совпадают.');
  const result = await api('/api/setup/begin', {method:'POST', body:{
    token:setupToken, username:data.get('username'), password:data.get('password')
  }});
  setupId = result.setupId;
  setupToken = '';
  $('setup-form').reset();
  $('setup-form').hidden = true;
  $('setup-factor').hidden = false;
  $('auth-title').textContent = 'Подключите аутентификатор';
  $('setup-secret').textContent = result.secret || '';
  $('setup-uri').textContent = result.otpauthUri || '';
  if (typeof result.qrSvg === 'string' && result.qrSvg.length < 200000) {
    qrUrl = URL.createObjectURL(new Blob([result.qrSvg], {type:'image/svg+xml'}));
    $('setup-qr').src = qrUrl;
    $('setup-qr').hidden = false;
  }
  $('factor-form').elements.totp.focus();
}

/** Читает одноразовый fragment и немедленно удаляет его из адресной строки. */
function readSetup() {
  const fragment = new URLSearchParams(location.hash.slice(1));
  setupToken = fragment.get('setup') || '';
  if (fragment.has('setup')) history.replaceState(null, '', location.pathname + location.search);
  if (!setupToken) return;
  $('login-form').hidden = true;
  $('setup-form').hidden = false;
  $('auth-title').textContent = 'Настройте личный доступ';
  $('auth-intro').textContent = 'Создайте пароль и подключите приложение одноразовых кодов.';
}

/** Проверяет cookie при загрузке; реальных учёток и данных в клиенте нет. */
export async function initAuth(callback) {
  onAuthenticated = callback;
  readSetup();
  $('login-form').addEventListener('submit', event => {
    event.preventDefault();
    submit(event.currentTarget, async data => {
      authenticated(await api('/api/login', {method:'POST', body:Object.fromEntries(data)}));
    });
  });
  $('setup-form').addEventListener('submit', event => {
    event.preventDefault();
    submit(event.currentTarget, beginSetup);
  });
  $('factor-form').addEventListener('submit', event => {
    event.preventDefault();
    submit(event.currentTarget, async data => {
      authenticated(await api('/api/setup/finish', {method:'POST', body:{setupId,totp:data.get('totp')}}));
    });
  });
  $('copy-secret').addEventListener('click', async () => {
    try { await navigator.clipboard.writeText($('setup-secret').textContent); toast('Ключ скопирован.'); }
    catch { notice('auth-notice', 'Выделите ключ и скопируйте его вручную.'); }
  });
  try {
    const value = await api('/api/session');
    session(value);
    if (value.authenticated) authenticated(value);
  } catch (error) { notice('auth-notice', error.message, true); }
}

/** Явный выход завершает серверную сессию; при сетевой ошибке не обещает успешный logout. */
export async function logout() {
  await api('/api/logout', {method:'POST', body:{}});
  lock();
}

/** Закрывает приватный интерфейс после истечения cookie без повторной передачи пароля. */
export function lock() {
  session(null);
  clearFactor();
  $('app').hidden = true;
  $('auth').hidden = false;
  $('setup-form').hidden = true;
  $('setup-factor').hidden = true;
  $('login-form').hidden = false;
  $('auth-title').textContent = 'Войдите в Codex Remote';
  $('auth-intro').textContent = 'Нужны пароль и код из приложения-аутентификатора.';
}
