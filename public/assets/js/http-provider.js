/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module http-provider.js
 */

// Публичный фасад сохраняет прежние импорты потребителей и тестов.
export { HttpProvider } from './http/controller.js';
