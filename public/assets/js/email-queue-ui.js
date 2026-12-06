/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module email-queue-ui.js
 */

// Публичный фасад сохраняет прежние импорты потребителей и тестов.
export { EmailQueueManager } from './email-queue/controller.js';
export { EMAIL_STATES, emailDeliveryReason, emailItemActions, emailDelay } from './email-queue/common.js';
export { renderQueueItem } from './email-queue/renderers.js';
