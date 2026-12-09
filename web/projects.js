import {query} from './api.js';
import {$,node,notice,toast} from './dom.js';
import * as jobs from './jobs.js';

let getContext;
let onRegistered;
let snapshot = null;
let canWrite = false;
let lastOperation = null;
let version = 0;

/** Показывает только подпапки разрешённого домашнего каталога, полученные от агента. */
async function open() {
  snapshot = getContext();
  if (!snapshot.hostId || snapshot.source !== 'codex') return;
  const epoch = ++version;
  canWrite = false; lastOperation = null;
  $('project-mode').value = 'existing'; $('new-project-name').value = '';
  $('project-directory').replaceChildren(); $('project-submit').disabled = true;
  $('project-base').textContent = '';
  $('project-dialog').showModal(); modeChanged();
  notice('project-dialog-notice','Читаем папки на домашнем компьютере…');
  try {
    const result = await jobs.remote(query('/api/directories',{hostId:snapshot.hostId}),'Папки проектов');
    if (epoch !== version || !$('project-dialog').open) return;
    $('project-base').textContent = result?.baseDirectory || '';
    canWrite = result?.canCreate === true;
    for (const directory of result?.directories || []) {
      const option = new Option(directory.name + (directory.registered ? ' · уже в Codex' : ''),directory.name);
      option.disabled = directory.registered === true;
      $('project-directory').append(option);
    }
    notice('project-dialog-notice',canWrite ? 'Будет открыт проект в Codex на выбранном компьютере.' : 'Подключение и создание проектов на домашнем агенте пока выключены.');
    modeChanged();
  } catch (error) { if (epoch === version) notice('project-dialog-notice',error.message,true); }
}

/** Выбор относится к папке ПК, не к локальной файловой системе телефона. */
function modeChanged() {
  const create = $('project-mode').value === 'create';
  $('existing-directory-label').hidden = create;
  $('new-directory-label').hidden = !create;
  $('project-submit').textContent = create ? 'Создать и добавить проект' : 'Добавить проект';
  $('project-submit').disabled = !canWrite || (!create && !$('project-directory').value);
}

/** Имя одной подпапки: сервер независимо проверяет базовый каталог и отсутствие обхода пути. */
function directoryName() {
  const value = ($('project-mode').value === 'create' ? $('new-project-name').value : $('project-directory').value).trim();
  if (!value || value.startsWith('.') || /[\\/:\u0000-\u001f\u007f]/.test(value)) throw new Error('Укажите имя подпапки без слешей, двоеточий и начальной точки.');
  return value;
}

/** Фиксирует один пакет регистрации; uncertain не запускает автоматическую повторную запись. */
async function submit(event) {
  event.preventDefault();
  if (!canWrite) return;
  const epoch = version;
  $('project-submit').disabled = true;
  try {
    const body = {hostId:snapshot.hostId,directoryName:directoryName(),mode:$('project-mode').value};
    const signature = JSON.stringify(body);
    if (lastOperation?.signature !== signature) lastOperation = {signature,requestId:crypto.randomUUID()};
    if (lastOperation.uncertain) throw new Error('Результат неизвестен. Сначала проверьте список проектов.');
    const job = await jobs.start('/api/projects',{...body,requestId:lastOperation.requestId},'Проект · ' + body.directoryName);
    if (epoch !== version) return;
    notice('project-dialog-notice','Ожидаем подтверждение домашнего компьютера…');
    const result = await jobs.wait(job.id);
    if (epoch !== version) return;
    $('project-dialog').close(); toast('Проект подключён.');
    const current = getContext();
    if (current.hostId === body.hostId && current.source === 'codex') await onRegistered(result);
  } catch (error) {
    if (error.code === 'uncertain' && lastOperation) lastOperation.uncertain = true;
    if (epoch === version) notice('project-dialog-notice',error.message,true);
  } finally { if (epoch === version) modeChanged(); }
}

/** Регистрация доступна только в Codex; создание обычного ChatGPT не подменяется WorkCloud. */
export function initialize(context,registered) {
  getContext = context; onRegistered = registered;
  $('add-project').addEventListener('click',open);
  $('project-dialog-close').addEventListener('click',() => { version++; $('project-dialog').close(); });
  $('project-mode').addEventListener('change',modeChanged);
  $('project-directory').addEventListener('change',modeChanged);
  $('project-form').addEventListener('submit',submit);
  window.addEventListener('remote-session-ended',() => { version++; if ($('project-dialog').open) $('project-dialog').close(); snapshot = null; lastOperation = null; });
}
