import {api} from './api.js';
import {$,node,bytes,date,notice,toast,action} from './dom.js';

let getContext;
let attach;
let uploading = false;

/** Переключает локальную панель, сохраняя уже выбранный чат. */
function showFiles(value) {
  $('chat-navigation').hidden = value;
  $('file-navigation').hidden = !value;
  $('show-files').classList.toggle('active',value);
  $('show-chats').classList.toggle('active',!value);
  if (value) refresh();
}

/** Читает библиотеку VPS; не обещает синхронизацию локальных каталогов компьютера. */
async function refresh() {
  notice('file-notice','Получаем список файлов…');
  try {
    const value = await api('/api/uploads');
    $('file-quota').textContent = bytes(value.usedBytes) + ' из ' + bytes(value.limitBytes) + ' · до 20 МБ на файл';
    $('file-list').replaceChildren();
    for (const file of value.uploads || []) $('file-list').append(fileCard(file));
    notice('file-notice',value.uploads?.length ? '' : 'Загруженных файлов пока нет.');
  } catch (error) { notice('file-notice',error.message,true); }
}

/** Имя и ID файла не используются как HTML или произвольный URL. */
function fileCard(file) {
  const card = node('article','file-card');
  card.append(node('strong','',file.name));
  card.append(node('p','',bytes(file.bytes) + (file.created ? ' · ' + date(file.created) : '')));
  const actions = node('div','file-actions');
  const download = node('a','','Скачать');
  download.href = '/api/uploads/' + encodeURIComponent(file.id);
  download.setAttribute('download',file.name);
  const add = action('В чат',() => attach([file]));
  add.disabled = !getContext().threadId && !getContext().newThread || getContext().source === 'chatgpt';
  actions.append(download,add,action('Удалить',() => remove(file),'delete-file'));
  card.append(actions);
  return card;
}

/** Удаляет только после явного подтверждения; занятые очередью файлы отклоняет сервер. */
async function remove(file) {
  if (!confirm('Удалить файл «' + file.name + '» с VPS?')) return;
  try { await api('/api/uploads/delete',{method:'POST',body:{id:file.id}}); await refresh(); }
  catch (error) { notice('file-notice',error.message,true); }
}

/** Передаёт файлы по одному; при ошибке уже загруженные остаются видны в библиотеке. */
async function upload(input,asAttachment) {
  if (uploading || !input.files?.length) return;
  const context = getContext();
  if (asAttachment && context.source === 'chatgpt') return toast('Вложения для ChatGPT пока не поддерживаются.');
  if (!context.host?.online) toast('Компьютер оффлайн: файлы сохранятся на VPS и будут ждать доставки.');
  const selected = [...input.files];
  if (selected.some(file => file.size > 20 * 1024 * 1024)) {
    input.value = ''; return toast('Каждый файл должен быть не больше 20 МБ.');
  }
  uploading = true; input.disabled = true;
  if (asAttachment) window.dispatchEvent(new CustomEvent('remote-upload-state',{detail:{busy:true}}));
  const uploaded = [];
  try {
    for (const file of selected) {
      notice(asAttachment ? 'chat-notice' : 'file-notice','Загружаем «' + file.name + '»…');
      const body = new FormData(); body.append('file',file);
      const value = await api('/api/uploads',{method:'POST',body});
      uploaded.push(...(value.uploads || []));
    }
    toast('Файлы сохранены на VPS.');
  } catch (error) { toast(error.message); }
  finally {
    if (asAttachment && uploaded.length) attach(uploaded,context);
    uploading = false; input.value = '';
    input.disabled = asAttachment && getContext().source === 'chatgpt';
    if (asAttachment) window.dispatchEvent(new CustomEvent('remote-upload-state',{detail:{busy:false}}));
    notice(asAttachment ? 'chat-notice' : 'file-notice');
    if (!$('file-navigation').hidden) refresh();
  }
}

/** Привязка библиотечных действий без внешних облачных сервисов. */
export function initialize(context,attachFiles) {
  getContext = context; attach = attachFiles;
  $('show-files').addEventListener('click',() => showFiles(true));
  $('show-chats').addEventListener('click',() => showFiles(false));
  $('refresh-files').addEventListener('click',refresh);
  $('attachment-input').addEventListener('change',event => upload(event.target,true));
  $('library-upload').addEventListener('change',event => upload(event.target,false));
  window.addEventListener('remote-session-ended',() => { $('file-list').replaceChildren(); $('file-quota').textContent = ''; });
}
