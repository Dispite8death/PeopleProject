/**
 * Редактор учебного расписания: отдельная механика.
 * @module schedule/validation.js
 */

import { WEEKDAYS } from "./common.js";
/**
 * Проверяет реальную календарную дату в строгом формате YYYY-MM-DD.
 * @param {unknown} value Значение, допустимость которого определяется проверкой функции.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function isoDate(value) {
  return /^\d{4}-\d{2}-\d{2}$/.test(value || '') && !Number.isNaN(Date.parse(value)) && new Date(value + 'T00:00:00Z').toISOString().slice(0, 10) === value;
}
/**
 * Переводит корректное время HH:mm в минуты от начала дня для сравнения интервалов.
 * @param {unknown} value Значение, допустимость которого определяется проверкой функции.
 * @returns {number|null} Минуты от начала суток либо null при неверном HH:mm.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const minutes = value => /^([01]\d|2[0-3]):[0-5]\d$/.test(value || '') ? Number(value.slice(0, 2)) * 60 + Number(value.slice(3)) : null;
/**
 * Собирает ошибки номеров пар, времён и пересечений звонков.
 * @param {Object[]} bells Пары со временем начала и окончания.
 * @returns {string[]} Все ошибки; пустой массив означает отсутствие ошибок.
 * @remarks Не отправляет запросов и не изменяет исходный объект без явно описанного результата.
 */
export function validateBells(bells) {
  const errors = [],
    periods = new Set(),
    valid = [];
  if (!bells.length) errors.push('Добавьте хотя бы одну пару.');
  for (const [index, row] of bells.entries()) {
    const n = index + 1,
      period = Number(row.period),
      start = minutes(row.start),
      end = minutes(row.end);
    if (!Number.isInteger(period) || period < 1 || period > 20) errors.push(`Строка ${n}: номер пары должен быть целым от 1 до 20.`);
    if (periods.has(period)) errors.push(`Номер пары ${period} указан несколько раз.`);
    periods.add(period);
    if (start === null || end === null) errors.push(`Пара ${period || n}: укажите начало и конец в формате ЧЧ:ММ.`);else if (start >= end) errors.push(`Пара ${period}: конец должен быть позже начала в тот же день.`);else valid.push({
      period,
      start,
      end
    });
  }
  valid.sort((a, b) => a.start - b.start);
  for (let i = 1; i < valid.length; i++) if (valid[i].start < valid[i - 1].end) errors.push(`Пары ${valid[i - 1].period} и ${valid[i].period} пересекаются по времени.`);
  const byPeriod = [...valid].sort((a, b) => a.period - b.period);
  for (let i = 1; i < byPeriod.length; i++) if (byPeriod[i].start < byPeriod[i - 1].start) errors.push('Время должно возрастать вместе с номером пары.');
  return [...new Set(errors)];
}
/**
 * Проверяет режим недель, часовой пояс и опорный понедельник.
 * @param {Object} settings Настройки часов, недель или выбранного раздела.
 * @returns {string[]} Все ошибки; пустой массив означает отсутствие ошибок.
 * @remarks Не отправляет запросов и не изменяет исходный объект без явно описанного результата.
 */
export function validateCalendar(settings) {
  const errors = [];
  if (!['single', 'alternating'].includes(settings.weekMode)) errors.push('Выберите режим недель.');
  if (!settings.timezone?.trim()) errors.push('Укажите часовой пояс.');else try {
    new Intl.DateTimeFormat('ru-RU', {
      timeZone: settings.timezone
    });
  } catch {
    errors.push('Неизвестный часовой пояс. Например: Asia/Magadan.');
  }
  if (settings.weekMode === 'alternating') {
    if (!isoDate(settings.anchorDate) || new Date(settings.anchorDate + 'T00:00:00Z').getUTCDay() !== 1) errors.push('Начало опорной недели должно быть действительной датой понедельника.');
    if (!['numerator', 'denominator'].includes(settings.anchorType)) errors.push('Выберите тип опорной недели.');
  }
  return errors;
}
/**
 * Собирает ошибки срока, недельных ячеек и занятий по датам.
 * @param {Object} schedule Документ расписания с днями, сроком и версией.
 * @param {Object[]} bells Пары со временем начала и окончания.
 * @returns {string[]} Все ошибки; пустой массив означает отсутствие ошибок.
 * @remarks Не отправляет запросов и не изменяет исходный объект без явно описанного результата.
 */
export function validateGroupSchedule(schedule, bells) {
  const errors = [],
    periods = new Set(bells.map(row => Number(row.period)));
  if (!isoDate(schedule.validFrom) || !isoDate(schedule.validTo)) errors.push('Укажите действительные даты начала и окончания расписания.');else if (schedule.validFrom > schedule.validTo) errors.push('Окончание расписания не может быть раньше начала.');
  if (schedule.status === 'published' && !schedule.days.some(day => day.known) && !schedule.datedLessons.length) errors.push('Нельзя опубликовать расписание без известных дней или занятий по датам.');
  if (schedule.status === 'published' && schedule.reviewNotes.length && !schedule.reviewConfirmed) errors.push('Проверьте замечания и подтвердите ручную проверку перед публикацией.');
  if (String(schedule.source ?? '').length > 500) errors.push('Источник расписания должен быть не длиннее 500 символов.');
  for (const day of schedule.days) {
    for (const cell of day.lessons) {
      if (!periods.has(Number(cell.period))) errors.push(`${WEEKDAYS[day.weekday - 1]}: для пары ${cell.period} не настроены звонки.`);
      const halves = cell.split ? [cell.numerator, cell.denominator] : [cell.subject, cell.subject];
      for (const value of halves) if (String(value ?? '').length > 500) errors.push(`${WEEKDAYS[day.weekday - 1]}, пара ${cell.period}: описание длиннее 500 символов.`);
      if (!day.known && halves.some(value => String(value ?? '').trim())) errors.push(`${WEEKDAYS[day.weekday - 1]}: у неизвестного дня не должно быть подтверждённых занятий.`);
      if (day.dayOff.numerator && String(halves[0] ?? '').trim() || day.dayOff.denominator && String(halves[1] ?? '').trim()) errors.push(`${WEEKDAYS[day.weekday - 1]}, пара ${cell.period}: выходной противоречит указанным занятиям.`);
    }
    if (!day.known && (day.dayOff.numerator || day.dayOff.denominator)) errors.push(`${WEEKDAYS[day.weekday - 1]}: неизвестный день нельзя объявить выходным.`);
  }
  for (const [i, row] of schedule.datedLessons.entries()) {
    if (!isoDate(row.date)) errors.push(`Занятие по дате ${i + 1}: укажите действительную дату.`);else if (row.date < schedule.validFrom || row.date > schedule.validTo) errors.push(`Занятие по дате ${i + 1} выходит за срок действия расписания.`);
    if (!String(row.subject ?? '').trim()) errors.push(`Занятие по дате ${i + 1}: укажите предмет или вид аттестации.`);
    if (String(row.subject ?? '').length > 500) errors.push(`Занятие по дате ${i + 1}: описание длиннее 500 символов.`);
    if (row.period !== undefined && row.period !== null && row.period !== '') {
      if (!periods.has(Number(row.period))) errors.push(`Занятие по дате ${i + 1}: выберите существующую пару.`);
    } else if (minutes(row.startTime) === null || !(schedule.status === 'draft' && !row.endTime) && (minutes(row.endTime) === null || minutes(row.startTime) >= minutes(row.endTime))) errors.push(`Занятие по дате ${i + 1}: укажите время начала и окончания в тот же день.`);
  }
  return [...new Set(errors)];
}
/**
 * Преобразует ошибки расписания и конфликтов в список пояснений.
 * @param {Error|Object} error Ошибка с безопасными message, code и полями валидации.
 * @returns {string[]} Все ошибки; пустой массив означает отсутствие ошибок.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function errorMessages(error) {
  const messages = [error?.message || 'Не удалось выполнить действие.'];
  const labels = {
    validFrom: 'Начало срока',
    validTo: 'Окончание срока',
    anchorDate: 'Опорная неделя',
    anchorType: 'Тип недели',
    timezone: 'Часовой пояс',
    weekMode: 'Режим недель',
    bells: 'Звонки',
    reviewConfirmed: 'Ручная проверка',
    reviewNotes: 'Замечания',
    source: 'Источник',
    revision: 'Версия',
    previewToken: 'Предварительная проверка'
  };
  for (const [name, values] of Object.entries(error?.fields || {})) {
    if (name === 'groupId' && error?.fields?.conflicts) continue;
    for (const value of Array.isArray(values) ? values : [values]) {
      if (name === 'conflicts' && value?.groupName) {
        const details = Object.values(value.fields || {}).flatMap(items => (Array.isArray(items) ? items : [items]).map(item => typeof item === 'string' ? item : item?.message)).filter(Boolean);
        messages.push(`Группа «${value.groupName}»: ${details.join(' ') || 'Исправьте расписание перед изменением общих настроек.'}`);
        continue;
      }
      const text = typeof value === 'string' ? value : value?.message;
      if (text) messages.push(`${labels[name] || name}: ${text}`);
    }
  }
  return [...new Set(messages)];
}
