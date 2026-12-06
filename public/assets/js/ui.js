/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module ui.js
 */

// Публичный фасад общих элементов интерфейса.
export { esc, initials, date, time, localDateTime, groupName, emptyState, badge, toast } from './ui/text.js';
export { icon } from './ui/icons.js';
export { openModal, requestCloseModal, closeModal } from './ui/dialog.js';
