/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module email-queue/common.js
 */

import { localDateTime } from "../ui.js";
export const EMAIL_STATES = {
  pending: 'Ожидает отправки',
  sending: 'Отправляется',
  sent: 'Отправлено',
  failed: 'Ошибка отправки',
  cancelled: 'Отменено',
  uncertain: 'Доставка не подтверждена'
};
/**
 * Формирует кнопку административного действия над письмом без inline-обработчика.
 * @param {string} name Имя локальной команды или поля из фиксированного набора.
 * @param {string} label Понятная подпись элемента интерфейса.
 * @param {string} extra Дополнительные атрибуты собственного шаблона; не принимать сырой пользовательский HTML.
 * @param {boolean} primary Выделить кнопку как основное действие.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const action = (name, label, extra = '', primary = false) => `<button type="button" class="button ${primary ? 'primary' : 'secondary'}" data-email-queue-action="${name}" ${extra}>${label}</button>`;
/**
 * Форматирует время письма в Магаданском часовом поясе либо показывает прочерк.
 * @param {unknown} value Значение, допустимость которого определяется проверкой функции.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const when = value => {
  if (!value) return '—';
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? 'Неизвестно' : new Intl.DateTimeFormat('ru-RU', {
    timeZone: 'Asia/Magadan',
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit'
  }).format(date);
};
/**
 * Переводит безопасное состояние доставки в читаемую подпись.
 * @param {string} state Код состояния доставки либо ответа.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const stateLabel = state => EMAIL_STATES[state] || 'Неизвестное состояние';
export const DELIVERY_REASONS = {
  ADMIN_CANCELLED: 'Отменено администратором',
  MANUAL_RETRY_REQUESTED: 'Назначена одна ручная попытка отправки',
  POLICY_SUPPRESSED: 'Не отправляется по новым правилам уведомлений',
  CAPACITY_REOPENED: 'Набор снова открыт; сообщение о заполнении больше не актуально',
  NOTIFICATION_OBSOLETE: 'Уведомление устарело',
  STALE: 'Уведомление устарело',
  REQUEST_CLOSED: 'Заявка уже закрыта',
  EMAIL_CHANGED: 'Получатель изменил адрес почты',
  CHANNEL_CHANGED: 'Получатель выбрал другой канал уведомлений',
  USER_INACTIVE: 'Учётная запись получателя неактивна',
  SMTP_AUTH_FAILED: 'Почтовый сервис не принял данные входа',
  SMTP_CONNECTION_FAILED: 'Не удалось соединиться с почтовым сервисом',
  SMTP_CONNECT_FAILED: 'Не удалось соединиться с почтовым сервисом',
  SMTP_TEMPORARY_FAILURE: 'Почтовый сервис временно недоступен',
  SMTP_RECIPIENT_REJECTED: 'Почтовый сервис отклонил адрес получателя',
  SMTP_SENDER_REJECTED: 'Почтовый сервис отклонил адрес отправителя',
  SMTP_REJECTED: 'Почтовый сервис отклонил письмо',
  SMTP_DELIVERY_UNCERTAIN: 'Исход отправки неизвестен',
  WORKER_INTERRUPTED: 'Обработка прервалась; исход отправки неизвестен',
  UNEXPECTED_DELIVERY_ERROR: 'Исход отправки неизвестен',
  SMTP_DELIVERY_ERROR: 'Не удалось подтвердить доставку',
  TEMPLATE_ERROR: 'Не удалось подготовить содержимое письма',
  MAIL_INVALID_MESSAGE: 'Не удалось подготовить содержимое письма',
  MAIL_INVALID_RECIPIENT: 'Некорректный адрес получателя',
  MAIL_TEST_RECIPIENT_BLOCKED: 'Адрес не входит в разрешённый список тестовой отправки',
  MAIL_CONFIG_INVALID: 'Нужно проверить настройки почты',
  MAIL_NOT_CONFIGURED: 'Отправка почты ещё не настроена',
  MAIL_DEPENDENCY_MISSING: 'На сервере недоступен компонент отправки почты',
  MAIL_EXTENSION_MISSING: 'На сервере недоступен компонент отправки почты'
};
/**
 * Переводит безопасный код доставки в понятное пояснение.
 * @param {string} code Безопасный код состояния, не секрет доступа.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const emailDeliveryReason = code => Object.hasOwn(DELIVERY_REASONS, code) ? DELIVERY_REASONS[code] : 'Причину нужно уточнить';
/**
 * Оставляет только действия, совместимые с состоянием письма и правами API.
 * @param {Object} item Запись списка в формате соответствующего API.
 * @returns {string[]} Только совместимые с состоянием письма действия, явно разрешённые API.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function emailItemActions(item) {
  const permitted = {
    pending: ['reschedule', 'cancel'],
    failed: ['cancel', 'retry']
  };
  return (item.allowedActions || []).filter(name => (permitted[item.state] || []).includes(name));
}
/**
 * Проверяет выбранное время отсрочки относительно времени сервера.
 * @param {unknown} value Значение, допустимость которого определяется проверкой функции.
 * @param {number|string} now Опорное время теста либо ISO-время сервера.
 * @returns {string} UTC ISO-время в будущем не далее 30 суток; некорректное значение бросает Error.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function emailDelay(value, now) {
  if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(value || '')) throw new Error('Укажите дату и время отправки по Магадану.');
  const date = new Date(value + ':00+11:00');
  if (Number.isNaN(date.getTime()) || localDateTime(date) !== value) throw new Error('Укажите действительную дату и время.');
  const current = Date.parse(now);
  if (!Number.isFinite(current)) throw new Error('Обновите очередь, чтобы получить актуальное время сервера.');
  if (date.getTime() <= current) throw new Error('Время отправки должно быть в будущем.');
  if (date.getTime() > current + 30 * 86400000) throw new Error('Отложить письмо можно не более чем на 30 дней.');
  return date.toISOString();
}
/**
 * Собирает безопасные текстовые ошибки почтовой очереди.
 * @param {Error|Object} error Ошибка с безопасными message, code и полями валидации.
 * @returns {string[]} Все ошибки; пустой массив означает отсутствие ошибок.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function queueErrors(error) {
  const result = [error?.message || 'Не удалось выполнить действие.'];
  for (const value of Object.values(error?.fields || {})) for (const part of Array.isArray(value) ? value : [value]) {
    const message = typeof part === 'string' ? part : part?.message;
    if (message) result.push(message);
  }
  return [...new Set(result)];
}
