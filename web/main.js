import {$, notice} from './dom.js';
import {initAuth, logout, lock} from './auth.js';
import * as jobs from './jobs.js';

/** Первый рабочий вход: приватные панели догружаются после подтверждённой сессии. */
async function boot() {
  notice('chat-notice','Подключаем рабочие панели…');
  try {
    const {initialize} = await import('./navigation.js');
    await initialize();
    jobs.restore().catch(error => notice('chat-notice',error.message,true));
  } catch (error) { notice('chat-notice',error.message,true); }
}

$('logout').addEventListener('click',async () => {
  try { await logout(); jobs.stop(); window.dispatchEvent(new Event('remote-session-ended')); }
  catch (error) { notice('chat-notice',error.message,true); }
});
window.addEventListener('remote-auth-required',() => { jobs.stop(); lock(); window.dispatchEvent(new Event('remote-session-ended')); });
window.addEventListener('remote-close-drawers',closeDrawers);
$('menu-toggle').addEventListener('click',() => toggle('menu'));
$('queue-toggle').addEventListener('click',() => toggle('queue'));
$('queue-close').addEventListener('click',() => closeDrawers());
$('drawer-backdrop').addEventListener('click',() => closeDrawers());

/** Управляет только адаптивными панелями, не правами API. */
function toggle(panel) {
  const key = panel + 'Open';
  const value = document.body.dataset[key] !== 'true';
  if (panel === 'menu') document.body.dataset.queueOpen = 'false';
  else document.body.dataset.menuOpen = 'false';
  document.body.dataset[key] = String(value);
  $('drawer-backdrop').hidden = !value || innerWidth > 1100;
}

/** Закрывает панели телефона после выбора чата или нажатия подложки. */
export function closeDrawers() {
  document.body.dataset.menuOpen = 'false';
  if (innerWidth <= 1100) document.body.dataset.queueOpen = 'false';
  $('drawer-backdrop').hidden = true;
}

initAuth(boot);
