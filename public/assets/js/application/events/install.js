/**
 * Обработчики декларативных действий интерфейса.
 * @module application/events/install.js
 */

import { application } from '../context.js';
import { handleClick } from './click.js';
import { onDialogClosed, handleChange, handleInput, handleAccessHash } from './fields.js';
import { handleSubmit } from '../forms/submit.js';
/**
 * Подписывает единые обработчики DOM после создания менеджеров.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function installEvents() {
  document.querySelector('#modal').addEventListener('close', onDialogClosed);
  document.addEventListener('visibilitychange', application.refreshOnReturn);
  window.addEventListener('focus', application.refreshOnReturn);
  document.addEventListener('click', handleClick);
  document.addEventListener('change', handleChange);
  document.addEventListener('input', handleInput);
  document.addEventListener('submit', handleSubmit);
  window.addEventListener('hashchange', handleAccessHash);
}
