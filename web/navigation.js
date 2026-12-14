import {api,query} from './api.js';
import {$,node,date,notice,action} from './dom.js';
import * as jobs from './jobs.js';
import * as chat from './chat.js';
import * as files from './files.js';
import * as projects from './projects.js';

const state = {hosts:[],hostId:'',source:'codex',projects:[],projectId:'',threads:[],threadId:'',threadTitle:'',newThread:false,cursor:null};
let initialized = false;
let generation = 0;
let refreshingWindows = false;
let threadIndex = null;

/** Полный список из того же ответа, что проекты, можно фильтровать сразу на телефоне. */
function indexedThreads(projectId) {
  if (!threadIndex || threadIndex.nextCursor || !Array.isArray(threadIndex.threads)) return null;
  const threads = threadIndex.threads.filter(row => !projectId || projectId === 'all-windows' || row.projectId === projectId);
  return {threads,nextCursor:null};
}
state.windowsPanel = false;

/** Текущий контекст используется только для явных API-полей, не для авторизации. */
export function context() { return {...state,host:state.hosts.find(item => item.id === state.hostId)}; }

/** Полностью обновляет список после смены компьютера/сервиса; старый async-ответ игнорируется. */
async function loadProjects(preferredId = '') {
  const version = ++generation;
  state.linuxPanel = false;
  state.windowsPanel = false; state.fastHistory = false; threadIndex = null;
  delete $('app').dataset.windowsPanel;
  state.projects = []; state.projectId = ''; state.threads = []; state.threadId = ''; state.newThread = false;
  chat.clear(); renderThreads();
  $('project-select').replaceChildren(node('option','','Загрузка проектов…'));
  notice('navigation-notice','Запрос отправлен домашнему компьютеру.');
  $('new-thread').disabled = true;
  sourceHint();
  try {
    const value = await jobs.remote(query('/api/projects',{hostId:state.hostId,source:state.source}),'Загрузить проекты');
    if (version !== generation) return;
    state.linuxPanel = value?.linuxPanel === true;
    state.windowsPanel = value?.windowsPanel === true || state.linuxPanel;
    if (state.windowsPanel) $('app').dataset.windowsPanel = 'true';
    state.fastHistory = state.windowsPanel && value.fastHistory === true;
    threadIndex = state.windowsPanel ? value.threadIndex : null;
    try {
      if (state.windowsPanel) localStorage.setItem('codex-panel-last-windows',state.hostId);
      else localStorage.removeItem('codex-panel-last-windows');
    } catch {}
    jobs.scopeHost?.(state.windowsPanel ? state.hostId : '');
    $('source-select').querySelector('option[value="chatgpt"]').textContent = state.windowsPanel && !state.linuxPanel ? 'ChatGPT Work' : 'ChatGPT';
    state.projects = value?.projects || [];
    $('project-select').replaceChildren();
    for (const project of state.projects) {
      const option = node('option','',project.name || project.cwd || project.path || project.id);
      option.value = project.id || project.cwd || project.path;
      $('project-select').append(option);
    }
    state.projectId = $('project-select').value;
    if (preferredId && state.projects.some(project => (project.id || project.cwd) === preferredId)) {
      $('project-select').value = preferredId; state.projectId = preferredId;
    }
    if (!state.projects.length) $('project-select').append(new Option(state.source === 'chatgpt' ? 'Личные чаты' : 'Проекты не найдены',''));
    $('new-thread').disabled = state.source !== 'codex' || !state.projectId || (state.windowsPanel && !value.newThreadSupported);
    await loadThreads();
  } catch (error) { if (version === generation) notice('navigation-notice',error.message,true); }
}

/** Запрашивает следующую страницу, не подменяя старый список вымышленными чатами. */
async function loadThreads(append = false, force = false) {
  const version = generation;
  if (!state.hostId) return;
  $('more-threads').disabled = true;
  notice('navigation-notice',append ? 'Загружаем ещё чаты…' : 'Получаем список чатов…');
  try {
    const value = (!append && !force && indexedThreads(state.projectId)) || await jobs.remote(query('/api/threads',{hostId:state.hostId,projectId:state.projectId,source:state.source,cursor:append ? state.cursor : null}),'Загрузить чаты');
    if (version !== generation) return;
    const items = value?.threads || [];
    const combined = append ? [...state.threads,...items] : items;
    state.threads = [...new Map(combined.map(item => [item.id,item])).values()];
    state.cursor = value?.nextCursor || null;
    $('more-threads').hidden = !state.cursor;
    renderThreads();
    notice('navigation-notice',state.threads.length ? '' : state.cursor
      ? 'На этой странице чатов проекта нет. Загрузите более старые.'
      : 'В этом разделе пока нет доступных чатов.');
  } catch (error) { notice('navigation-notice',error.message,true); }
  finally { $('more-threads').disabled = false; }
}

/** Показывает названия и время только полученных чатов. */
function renderThreads() {
  $('thread-list').replaceChildren();
  for (const item of state.threads) {
    const button = action('',() => selectThread(item),'thread-button' + (item.id === state.threadId ? ' active' : ''));
    button.append(node('strong','',item.title || 'Без названия'));
    if (item.updatedAt) button.append(node('time','',date(item.updatedAt)));
    $('thread-list').append(button);
  }
}

/** Открывает один реальный чат; личность и доступ по-прежнему проверяет сервер. */
async function selectThread(item) {
  state.threadId = item.id; state.threadTitle = item.title || 'Без названия'; state.newThread = false;
  renderThreads();
  window.dispatchEvent(new Event('remote-close-drawers'));
  await chat.open();
}

/** Новый чат создаётся первой отправкой, а не нажатием кнопки просмотра. */
function newThread() {
  if (state.source !== 'codex' || !state.projectId) return;
  state.threadId = ''; state.threadTitle = 'Новый чат'; state.newThread = true;
  renderThreads(); chat.open();
  window.dispatchEvent(new Event('remote-close-drawers'));
}

/** Не обещает неподдерживаемые действия обычного ChatGPT. */
function sourceHint() {
  const registration = context().host?.capabilities?.includes('register_project') === true;
  $('add-project').disabled = state.source !== 'codex' || !registration;
  $('source-hint').textContent = state.source === 'chatgpt' ? 'Существующие чаты и текст. Создание чата и вложения пока недоступны.' : registration ? '' : 'Доступны проекты, уже добавленные в домашний Codex.';
  $('project-caption').textContent = state.source === 'chatgpt' ? 'ChatGPT' : 'Codex';
}

/** Обновляет списки видимой Windows-панели, сохраняя активный чат, прокрутку истории и черновик. */
async function refreshWindowsLists() {
  if (!state.windowsPanel || refreshingWindows || document.hidden || !context().host?.online) return;
  const version = generation;
  const {hostId,source,projectId} = state;
  refreshingWindows = true;
  try {
    const projects = await jobs.remote(query('/api/projects',{hostId,source}),'Обновить проекты');
    if (version !== generation || !state.windowsPanel || !projects?.windowsPanel) return;
    const rows = projects.projects || [];
    if (JSON.stringify(rows) !== JSON.stringify(state.projects)) {
      if (!rows.some(p => p.id === projectId)) { await loadProjects(); return; }
      state.projects = rows;
      $('project-select').replaceChildren(...rows.map(p => new Option(p.name || p.cwd || p.id,p.id)));
      $('project-select').value = projectId;
    }
    threadIndex = projects.threadIndex || null;
    const result = indexedThreads(projectId) || await jobs.remote(query('/api/threads',{hostId,source,projectId}),'Обновить чаты');
    if (version !== generation || !state.windowsPanel) return;
    const first = result.threads || [];
    const merged = result.nextCursor ? [...first,...state.threads.filter(row => !first.some(p => p.id === row.id))] : first;
    if (JSON.stringify(merged) !== JSON.stringify(state.threads)) {
      state.threads = merged;
      const selected = merged.find(row => row.id === state.threadId);
      if (selected) {
        state.threadTitle = selected.title || 'Без названия';
        $('thread-title').title = $('thread-title').textContent = state.threadTitle;
      } else if (state.threadId && !result.nextCursor) {
        state.threadId = ''; chat.clear();
      }
      renderThreads();
    }
    state.cursor = result.nextCursor ? (state.cursor || result.nextCursor) : null;
    $('more-threads').hidden = !state.cursor;
  } finally { refreshingWindows = false; }
}

/** Состояние онлайн приходит с VPS; отсутствие сведений не считается подключением. */
async function refreshHosts(first = false) {
  const value = await api('/api/hosts');
  state.hosts = value.hosts || [];
  const previous = state.hostId;
  $('host-select').replaceChildren();
  for (const host of state.hosts) {
    const option = new Option(host.name || host.id,host.id);
    $('host-select').append(option);
  }
  if (state.hosts.some(host => host.id === previous)) $('host-select').value = previous;
  else if (first && state.hosts.length) {
    let saved = '';
    try { saved = localStorage.getItem('codex-panel-last-windows') || ''; } catch {}
    const preferred = state.hosts.find(h => h.id === saved && h.online) ||
      (!state.hosts[0].online && state.hosts.find(h => h.online && /windows/i.test(h.name || '')));
    if (preferred) $('host-select').value = preferred.id;
  }
  state.hostId = $('host-select').value;
  const host = context().host;
  $('host-status').className = 'host-status ' + (host?.online ? 'online' : 'offline');
  $('host-status').textContent = host ? (host.online ? 'Компьютер на связи' : 'Компьютер оффлайн') : 'Компьютер ещё не подключён';
  $('host-status').title = host?.lastSeen ? 'Последний ответ: ' + date(host.lastSeen) : '';
  chat.hostChanged();
  $('add-project').disabled = state.source !== 'codex' || !host?.capabilities?.includes('register_project');
  if (first && state.hostId) await loadProjects();
  else if (state.windowsPanel && previous === state.hostId) await refreshWindowsLists();
  if (!state.hostId) notice('navigation-notice','Подключите домашний агент. Доступных компьютеров пока нет.');
}

/** Подписки устанавливаются один раз; повторный вход не создаёт повторные обработчики отправки. */
export async function initialize() {
  if (!initialized) {
    initialized = true;
    chat.initialize(context,created);
    files.initialize(context,chat.attach);
    projects.initialize(context,result => loadProjects(result?.projectId || ''));
    $('host-select').addEventListener('change',() => { state.hostId = $('host-select').value; loadProjects(); });
    $('source-select').addEventListener('change',() => { state.source = $('source-select').value; loadProjects(); });
    $('project-select').addEventListener('change',() => { state.projectId = $('project-select').value; state.threadId = ''; state.newThread = false; generation++; chat.clear(); loadThreads(); });
    $('refresh-threads').addEventListener('click',() => loadThreads(false,true));
    $('more-threads').addEventListener('click',() => loadThreads(true));
    $('new-thread').addEventListener('click',newThread);
    setInterval(() => { if (!$('app').hidden) refreshHosts().catch(() => {}); },20000);
  }
  notice('chat-notice');
  await refreshHosts(true);
}

/** Подтверждённый ID нового чата приходит от домашнего агента, не вычисляется браузером. */
async function created(result) {
  const id = result?.threadId || result?.thread?.id;
  if (id) {
    state.threadId = id; state.threadTitle = result?.thread?.title || 'Новый чат'; state.newThread = false;
    await chat.open();
  }
  await loadThreads();
}
