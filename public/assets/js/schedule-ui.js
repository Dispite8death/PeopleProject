/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module schedule-ui.js
 */

// Публичный фасад: существующие импорты редактора сохраняют совместимость.
export { ScheduleManager } from './schedule/controller.js';
export { WEEKDAYS } from './schedule/common.js';
export { scheduleSnapshot, normalizeSchedule, schedulePayload, mergeScheduleCell, changeScheduleDay, importCanApply } from './schedule/model.js';
export { validateBells, validateCalendar, validateGroupSchedule, errorMessages } from './schedule/validation.js';
export { renderAvailability } from './schedule/availability.js';
