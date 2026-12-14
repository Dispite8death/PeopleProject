import {api, session} from './api.js';
import {$, notice, toast} from './dom.js';

let pending = null;
let setupToken = '';
let setupId = '';
let qrUrl = '';
let onAuthenticated = () => {};

/** Очищает одноразовые секреты из DOM и памяти после завершения настройки. */
function clearFactor() {
  pending = null;
  $('passkey-form').reset();
  $('passkey-form').hidden = true;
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
  $('key-cancel').addEventListener('click', lock);
  $('passkey-form').addEventListener('submit', event => {
    event.preventDefault();
    submit(event.currentTarget, verifyKey);
  });
  $('login-form').addEventListener('submit', event => {
    event.preventDefault();
    submit(event.currentTarget, async data => {
      nextStep(await api('/api/login', {method:'POST', body:Object.fromEntries(data)}));
    });
  });
  $('setup-form').addEventListener('submit', event => {
    event.preventDefault();
    submit(event.currentTarget, beginSetup);
  });
  $('factor-form').addEventListener('submit', event => {
    event.preventDefault();
    submit(event.currentTarget, async data => {
      nextStep(await api('/api/setup/finish', {method:'POST', body:{setupId,totp:data.get('totp')}}));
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
  $('auth-intro').textContent = 'Введите логин, пароль и одноразовый код. Затем подтвердите вход ключом доступа.';
}

/** Открывает только следующий разрешённый сервером этап, сбрасывает предыдущую форму. */
function nextStep(value) {
  if (value.authenticated === true) return authenticated(value);
  if (!value.ticket || !['pair','create','get'].includes(value.step)) throw new Error('Войдите заново.');
  clearFactor();
  pending = value;
  $('login-form').reset();
  for (const id of ['setup-factor','login-form','setup-form']) $(id).hidden = true;
  const pair = value.step === 'pair';
  const create = value.step === 'create';
  $('auth-title').textContent = pair ? 'Первая привязка' : create ? 'Создайте ключ доступа' : 'Подтвердите вход';
  $('auth-intro').textContent = pair
    ? 'Запустите Passkey.cmd на домашнем ПК. Введите код из его окна в течение трёх минут.'
    : create ? 'Сохраните ключ на своём устройстве. Затем подтвердите им первый вход.'
      : 'Используйте сохранённый ключ доступа. Если ключ на телефоне, можно выбрать другое устройство.';
  $('pair-label').hidden = !pair;
  $('passkey-form').elements.code.required = pair;
  $('key-action').textContent = pair ? 'Проверить код' : create ? 'Создать ключ' : 'Войти с ключом доступа';
  $('passkey-form').hidden = false;
  (pair ? $('passkey-form').elements.code : $('key-action')).focus();
}

/** Переводит данные WebAuthn из base64url в байты браузера и обратно. */
function decode(value) {
  return Uint8Array.from(atob(value.replace(/-/g, '+').replace(/_/g, '/')), c => c.charCodeAt(0));
}
function encode(buffer) {
  return btoa(String.fromCharCode(...new Uint8Array(buffer))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

/** Вызывает системный диалог по нажатию, возвращает серверу только публичный ответ. */
async function credentialFor({options, step}) {
  if (!window.PublicKeyCredential) throw new Error('Откройте сайт в Safari или другом браузере с ключами доступа.');
  const publicKey = {...options, challenge:decode(options.challenge)};
  if (options.user) publicKey.user = {...options.user, id:decode(options.user.id)};
  for (const field of ['allowCredentials','excludeCredentials']) {
    if (options[field]) publicKey[field] = options[field].map(c => ({...c, id:decode(c.id)}));
  }
  let key;
  try {
    key = step === 'create' ? await navigator.credentials.create({publicKey})
      : await navigator.credentials.get({publicKey});
  } catch { throw new Error('Ключ не подтверждён. Повторите или вернитесь ко входу.'); }
  const response = {};
  for (const name of ['clientDataJSON','attestationObject','authenticatorData','signature','userHandle']) {
    if (key.response[name]) response[name] = encode(key.response[name]);
  }
  return {type:key.type, id:key.id, rawId:encode(key.rawId), response};
}

/** Передаёт одноразовый билет текущего шага без записи в хранилище браузера. */
async function verifyKey(data) {
  const current = pending;
  const body = {step:current.step, ticket:current.ticket};
  if (current.step === 'pair') body.code = data.get('code');
  else body.credential = await credentialFor(current);
  if (pending !== current) return;
  $('key-cancel').disabled = true;
  try {
    const result = await api('/api/login', {method:'POST', body});
    if (pending === current) nextStep(result);
  } finally { $('key-cancel').disabled = false; }
}
