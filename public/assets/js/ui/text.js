/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module ui/text.js
 */

import { icon } from "./icons.js";
/**
 * Экранирует произвольное значение для безопасного вывода в HTML.
 * @param {unknown} value Значение, допустимость которого определяется проверкой функции.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
 */
export const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({
  '&': '&amp;',
  '<': '&lt;',
  '>': '&gt;',
  '"': '&quot;',
  "'": '&#39;'
})[c]);
/**
 * Составляет инициалы для аватара пользователя.
 * @param {string} name Имя локальной команды или поля из фиксированного набора.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const initials = name => name.split(' ').map(s => s[0]).slice(0, 2).join('');
/**
 * Форматирует дату в часовом поясе Магадана.
 * @param {unknown} value Значение, допустимость которого определяется проверкой функции.
 * @param {Object} options Именованные параметры операции.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function date(value, options = {}) {
  return new Intl.DateTimeFormat('ru-RU', {
    timeZone: 'Asia/Magadan',
    day: 'numeric',
    month: 'short',
    ...options
  }).format(new Date(value));
}
/**
 * Форматирует часы и минуты по Магадану.
 * @param {unknown} value Значение, допустимость которого определяется проверкой функции.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const time = value => date(value, {
  day: undefined,
  month: undefined,
  hour: '2-digit',
  minute: '2-digit'
});
/**
 * Преобразует дату в значение поля datetime-local по Магадану.
 * @param {unknown} value Значение, допустимость которого определяется проверкой функции.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const localDateTime = value => {
  const parts = new Intl.DateTimeFormat('sv-SE', {
    timeZone: 'Asia/Magadan',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    hour12: false
  }).format(new Date(value));
  return parts.replace(' ', 'T');
};
/**
 * Находит название группы либо показывает, что запись отсутствует.
 * @param {Object[]} groups Каталог доступных учебных групп.
 * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const groupName = (groups, id) => groups.find(g => g.id === id)?.name || 'Группа удалена';
/**
 * Формирует объяснение пустого списка и необязательную кнопку действия.
 * @param {string} title Заголовок элемента интерфейса.
 * @param {string} text Текст поля либо безопасного уведомления.
 * @param {string} action Допустимое доменное действие либо команда интерфейса.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function emptyState(title, text, action = '') {
  return `<div class="empty-state">${icon('file')}<h3>${esc(title)}</h3>
<p>${esc(text)}</p>${action}</div>`;
}
/**
 * Формирует текстовую метку состояния с экранированием данных.
 * @param {string} code Безопасный код состояния, не секрет доступа.
 * @param {string} label Понятная подпись элемента интерфейса.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const badge = (code, label) => `<span class="badge ${esc(code)}"><span></span>${esc(label)}</span>`;
/**
 * Показывает краткий результат действия и автоматически скрывает сообщение.
 * @param {string} message Текст результата или ошибки для пользователя.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Может менять состояние интерфейса или DOM; сетевые изменения проходят через API.
 */
export function toast(message) {
  const el = document.querySelector('#toast');
  el.textContent = message;
  el.hidden = false;
  clearTimeout(toast.timer);
  toast.timer = setTimeout(() => el.hidden = true, 4500);
}
