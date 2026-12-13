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

/** Показывает варианты уровня, полученные от модели текущего чата. */
export function renderEfforts(options,previous) {
  const select = $('reasoning-effort');
  if (!select) return;
  const levels = options?.levels || [];
  $('effort-field').hidden = !levels.length;
  select.replaceChildren();
  if (!levels.length) return;
  select.append(new Option(options.current ? 'Как в чате (' + options.current + ')' : 'Как в чате',''));
  for (const value of levels) select.append(new Option(value,value));
  select.value = levels.includes(previous) ? previous : '';
}
