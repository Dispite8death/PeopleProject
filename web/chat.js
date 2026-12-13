import {query} from './api.js';
import {$,node,date,notice,toast} from './dom.js';
import * as jobs from './jobs.js';
import {renderMarkdown} from './markdown.js';

let getContext;
let onCreated;
let activeKey = '';
let messages = new Map();
let nextCursor = null;
let generation = 0;
const reads = new Set();
let attached = [];
let lastOperation = null;
let renderedSignature = '';
let sending = false;
let uploading = false;
const drafts = new Map();
const latestPages = new Map();

/** Последняя страница четырёх открытых разговоров хранится до выхода только в памяти вкладки. */
function rememberPage(id,page) {
  latestPages.delete(id); latestPages.set(id,page);
  if (latestPages.size > 4) latestPages.delete(latestPages.keys().next().value);
}

/** Ключ черновика существует только в памяти текущей страницы. */
function key(context) { return [context.hostId,context.source,context.threadId || 'new:' + context.projectId].join(':'); }

/** Сохраняет незавершённый ввод при переключении чатов, не записывая его в localStorage. */
function saveDraft() {
  if (activeKey) drafts.set(activeKey,{text:$('message-text').value,files:attached});
}

/** Пустая лента не выдаётся за загруженную историю существующего чата. */
export function clear() {
  renderedSignature = '';
  saveDraft(); generation++; activeKey = ''; messages.clear(); nextCursor = null; attached = [];
  $('messages').replaceChildren();
  const empty = node('div','empty-state');
  empty.append(node('span','empty-icon','↗'),node('h2','','Выберите чат'),node('p','','История появится после ответа домашнего компьютера.'));
  $('messages').append(empty);
  $('thread-title').textContent = 'Выберите чат';
  $('load-older').hidden = true;
  $('message-text').value = '';
  $('message-text').disabled = true; $('send').disabled = true;
  $('attachment-input').disabled = true; $('refresh-thread').disabled = true;
  renderAttachments(); notice('chat-notice');
}

/** Открывает реальный чат либо форму первой команды нового чата. */
export async function open() {
  clear();
  const context = getContext();
  activeKey = key(context);
  const draft = drafts.get(activeKey);
  $('message-text').value = draft?.text || '';
  attached = draft?.files || [];
  $('thread-title').textContent = context.threadTitle;
  $('project-caption').textContent = context.source === 'chatgpt' ? 'ChatGPT' : 'Codex · ' + (context.projects.find(p => (p.id || p.cwd) === context.projectId)?.name || 'Проект');
  $('message-text').disabled = false; $('send').disabled = false;
  $('attachment-input').disabled = context.source === 'chatgpt';
  $('refresh-thread').disabled = !context.threadId;
  $('message-text').placeholder = context.newThread ? 'С чего начнём новый чат?' : 'Напишите сообщение…';
  $('messages').replaceChildren(); renderAttachments(); hostChanged();
  if (context.newThread) {
    notice('chat-notice','Новый чат будет создан после отправки первого сообщения.');
    $('message-text').focus();
    return;
  }
  const cached = context.fastHistory && latestPages.get(activeKey);
  if (cached) {
    messages = new Map(cached.messages.map(m => [m.id,m]));
    nextCursor = cached.nextCursor || null; $('load-older').hidden = !nextCursor;
    renderMessages(); $('history').scrollTop = $('history').scrollHeight;
  }
  await refresh(false,Boolean(cached));
}

/** Обновляет текущую страницу или добавляет старую, сохраняя уже загруженную историю. */
async function refresh(older = false, quiet = false) {
  const context = getContext();
  const pageKey = activeKey;
  const readKey = generation + '/' + pageKey;
  if (!context.threadId || reads.has(readKey) || !pageKey) return;
  const version = generation;
  const previousHeight = $('history').scrollHeight;
  const nearBottom = $('history').scrollHeight - $('history').scrollTop - $('history').clientHeight < 180;
  reads.add(readKey); $('load-older').disabled = true;
  if (!quiet) notice('chat-notice',older ? 'Загружаем предыдущие сообщения…' : 'Читаем чат на домашнем компьютере…');
  try {
    const cached = context.fastHistory && latestPages.get(pageKey);
    const cursor = older ? nextCursor : context.fastHistory ? (cached ? cached.revision || null : 'w-text') : null;
    const result = await jobs.remote(query('/api/thread',{hostId:context.hostId,threadId:context.threadId,source:context.source,cursor}),'История · ' + context.threadTitle);
    if (version !== generation) return;
    if (result?.unchanged && cached && result.revision === cached.revision) {
      if (!quiet) notice('chat-notice','');
      return;
    }
    const incoming = [...(result?.messages || [])];
    if (context.windowsPanel && !older) {
      for (const [id,item] of messages) if (item.origin === 'windows_queue') messages.delete(id);
      for (const item of result?.pendingInputs || []) {
        if (item.id && typeof item.text === 'string') incoming.push({...item,id:'pending-' + item.id,role:'user',origin:'windows_queue'});
      }
    }
    if (context.fastHistory && !older) {
      rememberPage(pageKey,{messages:incoming,revision:result?.revision,nextCursor:result?.nextCursor});
      if (result?.previewsFollow) setTimeout(() => { if (generation === version) refresh(false,true); },0);
    }
    const ordered = older ? [...incoming,...messages.values()] : [...messages.values(),...incoming];
    messages = new Map(ordered.map(message => [message.id,message]));
    if (older || !nextCursor) nextCursor = result?.nextCursor || null;
    $('load-older').hidden = !nextCursor;
    renderMessages();
    const warning = result?.missingLinkedMessages ? 'Часть сообщений из панели не удалось прочитать: слишком большой фрагмент истории.' : '';
    notice('chat-notice',warning || ((result?.pendingInputs?.length || 0) ? 'В чате есть сообщение, ожидающее обработки.' : ''));
    if (older) $('history').scrollTop += $('history').scrollHeight - previousHeight;
    else if (nearBottom || messages.size === incoming.length) $('history').scrollTop = $('history').scrollHeight;
  } catch (error) { if (version === generation && !quiet) notice('chat-notice',error.message,true); }
  finally { reads.delete(readKey); if (version === generation) $('load-older').disabled = false; }
}

/** Выводит только публичные role/text/time; произвольный HTML и скрытые метаданные игнорируются. */
function renderMessages() {
  const list = [...messages.values()].sort((a,b) => Number(a.createdAt || 0) - Number(b.createdAt || 0));
  const signature = JSON.stringify(list.map(item => [item.id,item.role,item.text,item.createdAt,item.origin,item.previews?.map(p => [p.id,p.jpeg?.length])]));
  if (signature === renderedSignature) return;
  renderedSignature = signature;
  $('messages').replaceChildren();
  if (!list.length) $('messages').append(node('p','muted small','Сообщений в полученной истории пока нет.'));
  for (const item of list) {
    if (typeof item.text !== 'string' || !item.text.trim()) continue;
    const user = item.role === 'user';
    const article = node('article','message ' + (user ? 'user' : 'assistant'));
    const heading = node('div','message-head');
    const author = user ? item.origin === 'linked_chat' ? 'Через панель / другой чат' : 'Вы' : getContext().source === 'chatgpt' ? 'ChatGPT' : 'Codex';
    const name = item.origin === 'windows_queue' ? 'Вы · передано в очередь Codex' :
      item.phase === 'commentary' ? 'Codex · промежуточный ответ' : author;
    heading.append(node('strong','',name));
    if (item.createdAt) heading.append(node('time','',date(item.createdAt)));
    const body = node('div','message-body' + (user ? '' : ' markdown-body'));
    if (user) body.textContent = item.text;
    else body.append(renderMarkdown(item.text));
    if (user && getContext().windowsPanel) {
      for (const preview of item.previews || []) {
        if (typeof preview.jpeg !== 'string' || preview.jpeg.length > 180000 || !preview.jpeg.startsWith('/9j/')) continue;
        const picture = document.createElement('img');
        picture.alt = 'Снимок экрана'; picture.loading = 'lazy'; picture.decoding = 'async';
        picture.width = 720; picture.style.maxWidth = '100%'; picture.style.height = 'auto'; picture.src = 'data:image/jpeg;base64,' + preview.jpeg;
        body.append(document.createElement('br'),picture);
      }
    }
    article.append(heading,body);
    $('messages').append(article);
  }
}

/** Прикрепляет подтверждённый сервером файл только к поддерживаемому Codex-режиму. */
export function attach(files,expectedContext = null) {
  if (expectedContext && key(expectedContext) !== activeKey) return toast('Файлы сохранены в библиотеке. Прикрепите их к нужному чату.');
  if (getContext().windowsPanel && !getContext().host?.capabilities?.includes('uploads')) {
    return toast('Этот Windows-компьютер принимает текстовые сообщения.');
  }
  if (!activeKey || getContext().source === 'chatgpt') return toast('Выберите чат Codex для прикрепления файла.');
  attached = [...new Map([...attached,...files].map(file => [file.id,file])).values()];
  renderAttachments(); saveDraft();
}

/** Чипы не читают файл повторно и не добавляют его содержимое в HTML. */
function renderAttachments() {
  $('attachments').replaceChildren();
  for (const file of attached) {
    const chip = node('div','attachment-chip');
    const remove = node('button','','✕'); remove.type = 'button'; remove.setAttribute('aria-label','Убрать ' + file.name);
    remove.addEventListener('click',() => { attached = attached.filter(item => item.id !== file.id); renderAttachments(); saveDraft(); });
    chip.append(node('span','',file.name),remove); $('attachments').append(chip);
  }
}

/** Создаёт стабильный ID операции и сохраняет тот же пакет при потерянном ответе POST. */
async function send(event) {
  event.preventDefault();
  if (sending || uploading) return;
  const context = getContext();
  const text = $('message-text').value.trim();
  if (!activeKey || (!text && !attached.length)) return;
  if (context.windowsPanel && !context.host?.capabilities?.includes(context.source === 'codex' ? 'message' : 'chatgpt_message')) return;
  if (context.source === 'chatgpt' && (context.newThread || attached.length)) return toast('В ChatGPT сейчас поддерживается только текст существующих чатов.');
  const payload = {hostId:context.hostId,source:context.source,text,attachmentIds:attached.map(file => file.id)};
  if (context.newThread) payload.projectId = context.projectId;
  else payload.threadId = context.threadId;
  const signature = JSON.stringify(payload);
  const operation = lastOperation?.signature === signature ? lastOperation : {signature,requestId:crypto.randomUUID(),payload};
  if (operation.uncertain) return notice('chat-notice','Результат этой отправки не подтверждён. Проверьте чат; повтор заблокирован.',true);
  lastOperation = operation;
  sending = true; $('send').disabled = true;
  if (context.windowsPanel) notice('chat-notice','Отправляем сообщение на сервер…');
  $('message-text').disabled = true; $('attachment-input').disabled = true;
  const version = generation;
  try {
    const job = await jobs.start(context.newThread ? '/api/threads' : '/api/messages',{...payload,requestId:operation.requestId},context.threadTitle);
    if (job.state === 'uncertain') { operation.uncertain = true; throw new Error('Результат не подтверждён. Проверьте чат, не повторяйте сообщение.'); }
    if (version === generation) { $('message-text').value = ''; attached = []; renderAttachments(); saveDraft(); }
    if (context.windowsPanel && version === generation) notice('chat-notice','Сервер принял сообщение. Ожидаем квитанцию Codex.');
    toast('Сохранено в очереди доставки.');
    followSend(job,context,version);
  } catch (error) { notice('chat-notice',error.message + ' Ввод сохранён; повтор использует тот же идентификатор.',true); }
  finally {
    sending = false;
    if (version === generation) { $('send').disabled = uploading; $('message-text').disabled = false; $('attachment-input').disabled = context.source === 'chatgpt'; if (context.windowsPanel) hostChanged(); }
  }
}

/** Отслеживает доставку без автоповтора; только затем перечитывает реальную историю. */
async function followSend(job,context,version) {
  try {
    const result = await jobs.wait(job.id);
    if (version !== generation) return;
    lastOperation = null;
    if (!context.windowsPanel) {
      if (context.newThread) await onCreated(result);
      else await refresh(false,true);
    }
    if (context.windowsPanel && result?.queued) notice('chat-notice','Codex принял сообщение в очередь этого чата.');
    toast(context.windowsPanel && result?.queued ? 'Codex принял сообщение в очередь выбранного чата.' :
      'Доставлено в ' + (context.source === 'chatgpt' ? 'ChatGPT' : 'Codex') + '.');
    if (context.windowsPanel) {
      if (context.newThread) await onCreated(result);
      else await refresh(false,true);
    }
  } catch (error) {
    if (error.code === 'uncertain' && lastOperation?.requestId === job.id) lastOperation.uncertain = true;
    if (version === generation) notice('chat-notice',error.message,true);
  }
}

/** Компактно предупреждает о реально отсутствующем домашнем компьютере перед загрузкой. */
export function hostChanged() {
  if (!getContext) return;
  const context = getContext();
  if (context.windowsPanel) {
    const caps = context.host?.capabilities || [];
    const writable = context.source === 'codex' ? caps.includes('message') : caps.includes('chatgpt_message');
    $('attachment-input').disabled = true;
    $('message-text').disabled = !activeKey || !writable || sending;
    $('send').disabled = !activeKey || !writable || sending || uploading;
    $('composer-hint').textContent = !writable ? 'Этот раздел доступен для чтения.' :
      'Если Codex уже отвечает, он возьмёт сообщение из очереди после текущего ответа.';
    return;
  }
  $('composer-hint').textContent = context.source === 'chatgpt' ? 'Только текст в существующий чат.' : context.host?.online ? 'Файлы: до 20 МБ каждый.' : 'Компьютер оффлайн. Задача будет ждать на VPS.';
}

/** Однократные подписки; запросы истории продолжаются только при видимой авторизованной странице. */
export function initialize(context,created) {
  getContext = context; onCreated = created;
  $('composer').addEventListener('submit',send);
  $('message-text').addEventListener('input',saveDraft);
  window.addEventListener('remote-upload-state',event => { uploading = event.detail.busy; $('send').disabled = uploading || sending || !activeKey; });
  $('refresh-thread').addEventListener('click',() => refresh());
  $('load-older').addEventListener('click',() => refresh(true));
  setInterval(() => { if (!$('app').hidden && !document.hidden && getContext().host?.online) refresh(false,true); },12000);
  window.addEventListener('remote-session-ended',() => { clear(); drafts.clear(); latestPages.clear(); lastOperation = null; });
}
