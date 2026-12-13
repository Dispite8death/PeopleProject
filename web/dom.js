export const $ = id => document.getElementById(id);

/** Создаёт текстовый узел интерфейса. Данные API никогда не становятся HTML. */
export function node(tag, className = '', text = '') {
  const element = document.createElement(tag);
  if (className) element.className = className;
  if (text !== undefined && text !== null) element.textContent = String(text);
  return element;
}

/** Показывает локальное сообщение; пустой текст скрывает его. */
export function notice(id, text = '', error = false) {
  const element = $(id);
  element.textContent = text;
  element.hidden = !text;
  element.classList.toggle('error', error);
}

let toastTimer;
/** Непостоянное уведомление только в текущей открытой странице. */
export function toast(text) {
  notice('toast', text);
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { $('toast').hidden = true; }, 5500);
}

/** Поддерживает ISO и UNIX seconds из desktop DTO; время показывается в поясе браузера. */
export function date(value) {
  if (!value) return '';
  const input = typeof value === 'number' ? value * (value < 1e12 ? 1000 : 1) : value;
  const time = new Date(input);
  if (Number.isNaN(time.getTime())) return '';
  return new Intl.DateTimeFormat('ru-RU', {day:'2-digit', month:'short', hour:'2-digit', minute:'2-digit'}).format(time);
}

/** Размер файла из подтверждённых байтов, без внешних ресурсов. */
export function bytes(value) {
  const size = Number(value) || 0;
  if (size < 1024) return size + ' Б';
  if (size < 1024 ** 2) return (size / 1024).toFixed(1) + ' КБ';
  if (size < 1024 ** 3) return (size / 1024 ** 2).toFixed(1) + ' МБ';
  return (size / 1024 ** 3).toFixed(1) + ' ГБ';
}

/** Кнопка с безопасной подписью и явным обработчиком действия. */
export function action(text, handler, className = '') {
  const button = node('button', className, text);
  button.type = 'button';
  button.addEventListener('click', handler);
  return button;
}

/** Добавляет миниатюры только в тело сообщения пользователя в Windows-панели. */
export function appendPreviews(body,previews) {
  for (const preview of previews || []) {
    if (typeof preview.jpeg !== 'string' || preview.jpeg.length > 180000 || !preview.jpeg.startsWith('/9j/')) continue;
    const picture = document.createElement('img');
    picture.alt = 'Снимок экрана'; picture.loading = 'lazy'; picture.decoding = 'async';
    picture.width = 720; picture.style.maxWidth = '100%'; picture.style.height = 'auto'; picture.src = 'data:image/jpeg;base64,' + preview.jpeg;
    body.append(document.createElement('br'),picture);
  }
}

/** Выводит подсказку, когда пользователь ещё не выбрал чат. */
export function emptyHistory() {
  const empty = node('div','empty-state');
  empty.append(node('span','empty-icon','↗'),node('h2','','Выберите чат'),node('p','','История появится после ответа домашнего компьютера.'));
  $('messages').append(empty);
}

const levels = new Map([
  ['none','Без размышления'], ['minimal','Минимальное'], ['low','Низкое'],
  ['medium','Среднее'], ['high','Высокое'], ['xhigh','Очень высокое'], ['max','Максимальное'], ['ultra','Ultra']
]);

/** Показывает последнюю сохранённую настройку выбранного чата отдельно от выбора на следующую отправку. */
export function renderSavedMode(context,mode) {
  const line = $('chat-mode');
  if (!line) return;
  line.hidden = !context?.windowsPanel || context.source !== 'codex' || !context.threadId;
  let label = '';
  if (!line.hidden) {
    if (!context.host?.online) label = 'Режим неизвестен · ПК не на связи';
    else if (mode === undefined) label = 'Проверяем режим чата…';
    else if (!mode?.model && !mode?.effort) label = 'Режим чата неизвестен';
    else {
      const model = modelName(mode.model);
      const effort = levels.get(mode.effort) || mode.effort || 'Уровень неизвестен';
      label = 'Сохранено в Codex · ' + (model || 'Модель неизвестна') + ' · ' + effort;
    }
  }
  if (line.textContent !== label) line.textContent = label;
}

/** Форматирует публичные названия из каталога без изменения передаваемого идентификатора. */
function modelName(id) {
  return id?.replace(/^gpt-/i,'GPT-').replace(/-(astra|sol|luna|terra)$/i,(_,name) =>
    ' ' + name[0].toUpperCase() + name.slice(1));
}

/** Отдельный выбор каждого чата хранится только до закрытия страницы или выхода. */
export class ModePicker {
  choices = new Map();
  rows = [];
  key = '';
  signature = '';

  /** Очищает видимые значения и обработчики, сохраняя выбор других чатов. */
  reset() {
    this.key = this.signature = '';
    this.rows = [];
    $('effort-field').hidden = true;
    for (const id of ['reasoning-model','reasoning-effort']) {
      const field = $(id);
      field.replaceChildren();
      field.onchange = null;
    }
  }

  /** Не меняет выбор при тихом обновлении истории и не подменяет исчезнувший вариант. */
  show(key,page) {
    const legacy = page?.effortChoices;
    const rows = page?.modelChoices || (legacy?.levels?.length ? [{...legacy,default:legacy.current}] : []);
    const current = page?.savedMode || {model:legacy?.model,effort:legacy?.current};
    const previous = this.choices.get(key);
    const signature = JSON.stringify([key,rows,current]);
    if (this.signature === signature) return;
    this.reset();
    if (!rows.length && !previous) return;
    this.signature = signature;
    this.key = key;
    this.rows = rows;
    const model = $('reasoning-model');
    $('effort-field').hidden = false;
    model.append(new Option('Как в чате',''));
    for (const row of rows) model.append(new Option(modelName(row.model),row.model));
    if (previous && !rows.some(row=>row.model===previous.model)) {
      const unavailable = new Option(modelName(previous.model) + ' · недоступна',previous.model);
      unavailable.disabled = true;
      model.append(unavailable);
    }
    model.value = previous?.model || '';
    model.onchange = () => {
      const row = rows.find(item=>item.model===model.value);
      if (row) {
        const effort = row.model===current.model && row.levels.includes(current.effort) ? current.effort : row.default;
        this.choices.set(key,{model:row.model,effort:effort || ''});
      } else if (!model.value) this.choices.delete(key);
      this.efforts(current);
    };
    this.efforts(current);
  }

  /** Явный уровень фиксирует также модель, чтобы её смена в Desktop не меняла смысл ввода. */
  efforts(current) {
    const choice = this.choices.get(this.key);
    const row = this.rows.find(item=>item.model===(choice?.model || current.model));
    const field = $('reasoning-effort');
    field.replaceChildren();
    if (!choice || !choice.effort) field.append(new Option(choice ? 'Выберите уровень' : 'Как в чате',''));
    for (const level of row?.levels || []) field.append(new Option(levels.get(level) || level,level));
    if (choice?.effort && !row?.levels.includes(choice.effort)) {
      field.append(new Option('Недоступно',choice.effort));
    }
    field.value = choice?.effort || '';
    field.disabled = !row;
    field.onchange = () => {
      if (!field.value || !row) return;
      this.choices.set(this.key,{model:row.model,effort:field.value});
      $('reasoning-model').value = row.model;
      this.efforts(current);
    };
  }

  /** Запрещает скрытый сброс выбора при пропавшем подключении или устаревшем каталоге. */
  valid(key,context) {
    const choice = this.choices.get(key);
    if (!choice) return true;
    const caps = context.host?.capabilities || [];
    return this.key === key && context.source === 'codex' && context.host?.online &&
      (caps.includes('model_choice') || caps.includes('direct_turns')) &&
      this.rows.some(row=>row.model===choice.model && row.levels.includes(choice.effort));
  }
}
