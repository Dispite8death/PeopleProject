import {api, ApiError, safeMessage} from './api.js';
import {$, node, date} from './dom.js';

const records = new Map();
const following = new Map();
const labels = {queued:'В очереди на VPS', running:'Принято компьютером', delivered:'Доставлено', failed:'Ошибка доставки', uncertain:'Результат не подтверждён'};
let enabled = true;
let windowsHost = '';

/** Выбирает доставки текущего Windows-ПК. */
export function scopeHost(host) {
  if (host !== windowsHost) {
    windowsHost = host;
    renderQueue();
  }
}

/** Безопасный текст ошибки очереди; не показывает исходный пакет или служебный стек. */
function errorText(job) {
  const error = job.error;
  return error ? safeMessage(error) : '';
}

/** Обновляет одну операцию, сохраняя локальную понятную подпись и название чата. */
function remember(job, title = '', visible = undefined) {
  if (!job || typeof job.id !== 'string') throw new Error('Сервер не вернул идентификатор доставки.');
  const previous = records.get(job.id) || {};
  const displayVisible = visible ?? previous.displayVisible ?? true;
  records.set(job.id, {...previous, ...job, displayTitle:title || previous.displayTitle || '',displayVisible});
  if (!windowsHost || displayVisible) renderQueue();
  return records.get(job.id);
}

/** Отрисовывает подтверждённые состояния доставки; delivered не называется готовым ответом. */
function renderQueue() {
  const target = $('request-list');
  target.replaceChildren();
  const all = [...records.values()].filter(job => job.displayVisible && (!windowsHost || job.hostId === windowsHost)).sort((a,b) => String(b.createdAt).localeCompare(String(a.createdAt))).slice(0,50);
  $('queue-count').textContent = String(all.filter(job => ['queued','running'].includes(job.state)).length);
  if (!all.length) target.append(node('p','muted small','Операций пока нет.'));
  for (const job of all) {
    const card = node('article','request-card');
    card.append(node('h3','',job.displayTitle || job.threadTitle || kindTitle(job.kind)));
    card.append(node('time','',date(job.createdAt)));
    const queued = windowsHost && job.kind === 'message' && job.state === 'delivered' && job.result?.queued;
    const queuedLabel = job.result?.wakeRequested === false ? 'В очереди Codex · не удалось разбудить чат' : 'Передано в очередь Codex';
    card.append(node('p','request-state ' + job.state,queued ? queuedLabel :
      job.state === 'delivered' && job.result?.modelRequested ? 'Передано с выбором модели' :
      job.state === 'delivered' && job.result?.steered ? 'Принято в текущий ход' : labels[job.state] || 'Состояние уточняется'));
    if (job.state === 'uncertain') card.append(node('p','request-detail','Проверьте чат. Повторная отправка может создать дубликат.'));
    else if (job.state === 'failed' && errorText(job)) card.append(node('p','request-detail',errorText(job)));
    target.append(card);
  }
}

/** Историческая операция не содержит текста сообщения; её тип переводится без выдуманной темы. */
function kindTitle(kind = '') {
  if (kind.includes('project')) return 'Список проектов';
  if (kind.includes('new') || kind.includes('create')) return 'Новый чат';
  if (kind.includes('message')) return 'Сообщение';
  if (kind.includes('threads')) return 'Список чатов';
  if (kind.includes('thread')) return 'История чата';
  return 'Запрос к компьютеру';
}

const pause = delay => new Promise(resolve => setTimeout(resolve,delay));

/** Только опрашивает уже созданную операцию; запись/отправка здесь не повторяются. */
async function poll(id) {
  let checks = 0;
  while (enabled) {
    const current = records.get(id);
    if (current?.state === 'delivered') return current.result;
    if (current && ['failed','uncertain'].includes(current.state)) {
      throw new ApiError(current.state === 'uncertain' ? 'Результат не подтверждён. Проверьте чат перед повторной отправкой.' : errorText(current) || 'Запрос не выполнен.',409,current.state);
    }
    const activeWindows = windowsHost && current?.hostId === windowsHost;
    await pause(activeWindows && checks++ < 5 ? 750 : 2000);
    try { remember(await api('/api/requests/' + encodeURIComponent(id))); }
    catch (error) {
      if (error.status === 401 || error.status === 404) throw error;
      await pause(3000);
    }
  }
  throw new Error('Сеанс завершён.');
}

/** Совместно ожидает один ID, даже если он одновременно виден в истории и открытой форме. */
export function wait(id) {
  if (!following.has(id)) {
    const promise = poll(id).finally(() => following.delete(id));
    following.set(id,promise);
  }
  return following.get(id);
}

/** При потерянном ответе POST сначала читает тот же requestId, не отправляя пакет повторно. */
export async function start(path, body, title) {
  let job;
  try { job = await api(path,{method:'POST',body}); }
  catch (error) {
    if (error.status !== 0 || !body.requestId) throw error;
    try { job = await api('/api/requests/' + encodeURIComponent(body.requestId)); }
    catch { throw error; }
  }
  remember(job,title);
  return job;
}

/** Remote GET тоже проходит через домашний агент; UI ждёт result подтверждённой операции. */
export async function remote(path,title) {
  const job = remember(await api(path),title,false);
  try { return await wait(job.id); }
  finally {
    if (windowsHost && job.hostId === windowsHost && !records.get(job.id)?.displayVisible) records.delete(job.id);
  }
}

/** Восстанавливает последние 50 операций без browser storage и исходного текста сообщений. */
export async function restore() {
  enabled = true;
  const value = await api('/api/requests');
  for (const job of value.requests || []) {
    remember(job);
    if (['queued','running'].includes(job.state)) wait(job.id).catch(() => {});
  }
}

/** Стирает приватные сведения текущей страницы после выхода. */
export function stop() {
  enabled = false;
  records.clear();
  renderQueue();
}
