/**
 * Редактор учебного расписания: отдельная механика.
 * @module schedule/model.js
 */

import { formSnapshot } from "../form-guard.js";
import { clone, WEEKDAYS } from "./common.js";
/**
 * Фиксирует значимое состояние расписания для проверки несохранённых изменений.
 * @param {unknown} value Значение, допустимость которого определяется проверкой функции.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Не отправляет запросов и не изменяет исходный объект без явно описанного результата.
 */
export function scheduleSnapshot(value) {
  return formSnapshot([['schedule', JSON.stringify(value)]]);
}
/**
 * Заполняет редактор явными днями, сохраняя неизвестность и правило воскресенья.
 * @param {Object} source Исходные данные, которые проверяются или нормализуются.
 * @returns {Object} Результат преобразования или представление данных.
 * @remarks Не отправляет запросов и не изменяет исходный объект без явно описанного результата.
 */
export function normalizeSchedule(source = {}) {
  const result = {
    ...clone(source),
    revision: source.revision ?? 0,
    status: source.status || 'draft',
    validFrom: source.validFrom || '2026-12-05',
    validTo: source.validTo || '2026-12-31',
    reviewNotes: [...(source.reviewNotes || [])],
    reviewConfirmed: Boolean(source.reviewConfirmed),
    datedLessons: clone(source.datedLessons || [])
  };
  result.days = WEEKDAYS.map((_, index) => {
    const day = source.days?.find(item => Number(item.weekday) === index + 1);
    const sundayDefault = !day && index === 6;
    return {
      weekday: index + 1,
      known: sundayDefault || Boolean(day?.known),
      dayOff: {
        numerator: sundayDefault || Boolean(day?.dayOff?.numerator),
        denominator: sundayDefault || Boolean(day?.dayOff?.denominator)
      },
      lessons: clone(day?.lessons || [])
    };
  });
  return result;
}
/**
 * Собирает разрешённые сервером поля расписания без состояния интерфейса.
 * @param {Object} schedule Документ расписания с днями, сроком и версией.
 * @returns {Object} Результат преобразования или представление данных.
 * @remarks Не отправляет запросов и не изменяет исходный объект без явно описанного результата.
 */
export function schedulePayload(schedule) {
  const {
    revision,
    status,
    validFrom,
    validTo,
    reviewNotes,
    reviewConfirmed
  } = schedule;
  return {
    revision,
    status,
    validFrom,
    validTo,
    source: schedule.source || null,
    reviewNotes: [...reviewNotes],
    reviewConfirmed,
    days: schedule.days.map(scheduleDayPayload),
    datedLessons: schedule.datedLessons.map(datedLessonPayload)
  };
}
/**
 * Объединяет половины пары только после явного выбора сохраняемого значения.
 * @param {Object} cell Ячейка пары: period и subject либо split с numerator/denominator.
 * @param {string} choice Явно выбранная сохраняемая половина или общий текст.
 * @param {string} commonText Общее описание после объединения половин пары.
 * @returns {Object|null} Результат преобразования или представление данных.
 * @remarks Не отправляет запросов и не изменяет исходный объект без явно описанного результата.
 */
export function mergeScheduleCell(cell, choice, commonText = '') {
  const top = String(cell.numerator ?? ''),
    bottom = String(cell.denominator ?? '');
  if (!cell.split) return {
    ...cell
  };
  if (top === bottom) return {
    period: cell.period,
    split: false,
    subject: top
  };
  if (choice === 'cancel' || !choice) return null;
  if (!['numerator', 'denominator', 'common'].includes(choice)) throw new Error('Неизвестный способ объединения ячейки');
  return {
    period: cell.period,
    split: false,
    subject: choice === 'common' ? commonText : choice === 'numerator' ? top : bottom
  };
}
/**
 * Меняет известность или выходной день, не удаляя занятия без подтверждения.
 * @param {Object} day День расписания с известностью и половинами недели.
 * @param {string} key Имя разрешённого свойства состояния.
 * @param {unknown} value Значение, допустимость которого определяется проверкой функции.
 * @param {boolean} allowDiscard Явное разрешение удаления конфликтующих занятий.
 * @returns {Object|null} Результат преобразования или представление данных.
 * @remarks Не отправляет запросов и не изменяет исходный объект без явно описанного результата.
 */
export function changeScheduleDay(day, key, value, allowDiscard = false) {
  const next = clone(day);
  /**
   * Проверяет наличие непустого текста в общей паре или любой половине разделённой ячейки.
   * @param {Object} cell Ячейка пары: period и subject либо split с numerator/denominator.
   * @returns {string} Первый непустой текст ячейки либо пустая строка.
   * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
   */
  const hasText = cell => cell.split ? String(cell.numerator ?? '').trim() || String(cell.denominator ?? '').trim() : String(cell.subject ?? '').trim();
  if (key === 'known') {
    if (!value && (next.lessons.some(hasText) || next.dayOff.numerator || next.dayOff.denominator) && !allowDiscard) return null;
    next.known = value;
    if (!value) {
      next.lessons = [];
      next.dayOff = {
        numerator: false,
        denominator: false
      };
    }
    return next;
  }
  const types = key === 'off-both' ? ['numerator', 'denominator'] : [key.slice(4)];
  const conflicts = value && next.lessons.some(cell => types.some(type => String((cell.split ? cell[type] : cell.subject) ?? '').trim()));
  if (conflicts && !allowDiscard) return null;
  if (conflicts) {
    next.lessons = next.lessons.map(cell => {
      const copy = cell.split ? {
        ...cell
      } : {
        period: cell.period,
        split: true,
        numerator: cell.subject,
        denominator: cell.subject
      };
      for (const type of types) copy[type] = null;
      return copy;
    }).filter(hasText);
  }
  for (const type of types) next.dayOff[type] = value;
  return next;
}
/**
 * Разрешает применение только неизменённого проверенного плана импорта.
 * @param {Object} preview Серверный план импорта с ошибками, изменениями и сопоставлениями.
 * @param {string} currentFingerprint Отпечаток текущего JSON и всех настроек импорта.
 * @param {string} previewFingerprint Отпечаток параметров, при которых получен показанный план.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function importCanApply(preview, currentFingerprint, previewFingerprint) {
  return Boolean(preview?.canApply && preview?.previewToken && currentFingerprint === previewFingerprint);
}
/**
 * Собирает известность дня и непустые недельные ячейки для API.
 * @param {Object} day День расписания с известностью и половинами недели.
 * @returns {Object} Результат преобразования или представление данных.
 * @remarks Не отправляет запросов и не изменяет исходный объект без явно описанного результата.
 */
function scheduleDayPayload(day) {
  return {
    weekday: day.weekday,
    known: day.known,
    dayOff: {
      ...day.dayOff
    },
    lessons: day.lessons.filter(cell => cell.split ? String(cell.numerator ?? '').trim() || String(cell.denominator ?? '').trim() : String(cell.subject ?? '').trim()).map(cell => cell.split ? {
      period: Number(cell.period),
      split: true,
      numerator: cell.numerator?.trim() || null,
      denominator: cell.denominator?.trim() || null
    } : {
      period: Number(cell.period),
      split: false,
      subject: String(cell.subject ?? '').trim()
    })
  };
}
/**
 * Собирает занятие по дате с номером пары либо явным временем.
 * @param {Object} row Текущая запись отчёта либо занятие по конкретной дате.
 * @returns {Object} Разрешённые поля занятия по дате: дата, предмет и пара либо интервал.
 * @remarks Не отправляет запросов и не изменяет исходный объект без явно описанного результата.
 */
function datedLessonPayload(row) {
  const data = {
    date: row.date,
    subject: String(row.subject ?? '').trim()
  };
  return row.period !== undefined && row.period !== null && row.period !== '' ? {
    ...data,
    period: Number(row.period)
  } : {
    ...data,
    startTime: row.startTime || null,
    endTime: row.endTime || null
  };
}
