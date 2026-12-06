/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module domain.js
 */

export class ApiError extends Error {
  /**
   * Создаёт экземпляр и сохраняет явно переданные зависимости.
   * @param {string} code Безопасный код состояния, не секрет доступа.
   * @param {string} message Текст результата или ошибки для пользователя.
   * @param {Object} fields Допустимые изменяемые поля операции.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
   */
  constructor(code, message, fields = {}) {
    super(message);
    this.code = code;
    this.fields = fields;
  }
}
/**
 * Проверяет пересечение двух временных интервалов; касание границ допускается.
 * @param {Object} a Первый временной интервал с startsAt и endsAt.
 * @param {Object} b Второй временной интервал с startsAt и endsAt.
 * @returns {boolean} Интервалы пересекаются хотя бы на положительную длительность.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const overlap = (a, b) => new Date(a.startsAt) < new Date(b.endsAt) && new Date(b.startsAt) < new Date(a.endsAt);
/**
 * Проверяет данные заявки.
 * @param {Object} input Введённые поля операции до серверной проверки.
 * @returns {string[]} Все ошибки; пустой массив означает отсутствие ошибок.
 * @remarks Не отправляет запросов и не изменяет исходный объект без явно описанного результата.
 */
export function validateRequest(input) {
  const fields = {};
  if (!input.title?.trim() || input.title.trim().length > 160) fields.title = 'Введите название от 1 до 160 символов.';
  if (!input.description?.trim() || input.description.length > 5000) fields.description = 'Добавьте описание до 5000 символов.';
  if (!['help', 'event'].includes(input.type)) fields.type = 'Выберите тип заявки.';
  if (!['all', 'selected', 'free'].includes(input.audience)) fields.audience = 'Выберите аудиторию.';
  if (input.audience === 'selected' && !input.groupIds?.length) fields.groupIds = 'Выберите хотя бы одну группу.';
  if (!Number.isFinite(Date.parse(input.startsAt)) || !Number.isFinite(Date.parse(input.endsAt)) || Date.parse(input.endsAt) <= Date.parse(input.startsAt)) fields.endsAt = 'Окончание должно быть позже начала.';
  if (input.limit !== null && (!Number.isInteger(input.limit) || input.limit <= 0)) fields.limit = 'Укажите целое положительное число или оставьте поле пустым.';
  if (Object.keys(fields).length) throw new ApiError('VALIDATION_ERROR', 'Проверьте поля формы.', fields);
  return {
    ...input,
    title: input.title.trim(),
    description: input.description.trim()
  };
}
export const roleNames = {
  teacher: 'Преподаватель',
  curator: 'Куратор',
  leader: 'Староста',
  student: 'Студент',
  admin: 'Администратор'
};
export const statusNames = {
  awaiting_approvals: 'Ожидает согласований',
  open: 'Идёт набор',
  full: 'Места заполнены',
  refill: 'Нужен добор',
  cancelled: 'Отменено',
  completed: 'Завершено'
};
export const responseNames = {
  pending: 'Ожидает ответа',
  accepted: 'Участие подтверждено',
  reserved: 'В резерве',
  declined: 'Отказ',
  withdrawn: 'Участие отменено',
  full: 'Основные места заняты',
  cancelled: 'Мероприятие отменено',
  completed: 'Мероприятие завершено'
};
