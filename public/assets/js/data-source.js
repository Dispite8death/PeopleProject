/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module data-source.js
 */

import { HttpProvider } from './http-provider.js';
/**
 * Выбирает HTTP-источник по конфигурации; демоданные доступны только в явно заданном demo-режиме.
 * @param {Object} config Публичная конфигурация режима без секретов.
 * @returns {Promise<HttpProvider|DemoProvider>} Выбранный адаптер; HTTP-ошибка никогда не подменяется демоданными.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export async function createDataSource(config) {
  if (config.mode === 'demo') {
    const {
      DemoProvider
    } = await import('./demo-provider.js');
    return new DemoProvider();
  }
  if (config.mode === 'http') return new HttpProvider(config.apiBase);
  throw new Error('Неизвестный источник данных. Проверьте конфигурацию.');
}
