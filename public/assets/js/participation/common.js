/**
 * Преобразует счётчик отчёта в конечное неотрицательное число.
 * @module participation/common.js
 */

/**
 * Преобразует счётчик отчёта в конечное неотрицательное число.
 * @param {unknown} value Значение, допустимость которого определяется проверкой функции.
 * @returns {number} Конечный неотрицательный счётчик отчёта.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */export const count = value => Number.isInteger(value) && value >= 0 ? value : 0;
export const kinds = new Set(['students', 'groups']);
/**
 * Формирует кнопку навигации по профилям без inline-обработчика.
 * @param {string} name Имя локальной команды или поля из фиксированного набора.
 * @param {string} label Понятная подпись элемента интерфейса.
 * @param {string} extra Дополнительные атрибуты собственного шаблона; не принимать сырой пользовательский HTML.
 * @param {boolean} primary Выделить кнопку как основное действие.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const action = (name, label, extra = '', primary = false) => `<button type="button" class="button ${primary ? 'primary' : 'secondary'}" data-participation-action="${name}" ${extra}>${label}</button>`;
/**
 * Возвращает название списка для студентов либо групп.
 * @param {string} kind Тип профиля или сообщения из разрешённого набора.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const plural = kind => kind === 'groups' ? 'групп' : 'студентов';
/**
 * Форматирует дату исторического ответа либо показывает отсутствие даты.
 * @param {unknown} value Значение, допустимость которого определяется проверкой функции.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const recordDate = value => {
  if (!value || !Number.isFinite(Date.parse(value))) return 'Дата не указана';
  return new Intl.DateTimeFormat('ru-RU', {
    timeZone: 'Asia/Magadan',
    day: 'numeric',
    month: 'long',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit'
  }).format(new Date(value));
};
export const PROFILE_RESPONSES = {
  accepted: 'Подтверждено участие',
  declined: 'Отказ',
  withdrawn: 'Участие отменено',
  pending: 'Нет ответа',
  reserved: 'Остался в резерве'
};
export const decisions = {
  approved: 'Рассылка разрешена',
  rejected: 'Рассылка отклонена',
  pending: 'Решение не принято'
};
/**
 * Собирает читаемые сообщения ошибки профилей, не вставляя серверный HTML.
 * @param {Error|Object} error Ошибка с безопасными message, code и полями валидации.
 * @returns {string[]} Все ошибки; пустой массив означает отсутствие ошибок.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function errors(error) {
  const messages = [error?.message || 'Не удалось загрузить профили.'];
  for (const value of Object.values(error?.fields || {})) for (const part of Array.isArray(value) ? value : [value]) {
    const text = typeof part === 'string' ? part : part?.message;
    if (text) messages.push(text);
  }
  return [...new Set(messages)];
}
