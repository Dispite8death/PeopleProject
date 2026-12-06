/**
 * Обработчики декларативных действий интерфейса.
 * @module application/events/fields.js
 */

import { applicationState, application } from "../context.js";
import { filterRequestGroups } from "../../request-groups-ui.js";
import { toast } from "../../ui.js";
/**
 * Очищает одноразовые секреты и состояние MAX после закрытия диалога.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function onDialogClosed() {
  if (!document.querySelector('#modal').open) applicationState.issuedAccess = null;
}
/**
 * Обрабатывает изменение поля, требующее немедленной реакции.
 * @param {Event} event Событие DOM; стандартное действие может быть отменено.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function handleChange(event) {
  if (applicationState.scheduleManager.handleChange(event)) return;
  const el = event.target;
  if (el.name === 'audience') application.updateAudience();
  if (['startsAt', 'endsAt'].includes(el.name)) {
    applicationState.availabilitySequence++;
    const target = document.querySelector('#schedule-availability-result');
    if (target) target.innerHTML = '<p class="field-note">Время изменено. Проверьте доступность заново.</p>';
  }
  if (el.id === 'status-filter') {
    applicationState.status = el.value;
    document.querySelector('#results').innerHTML = application.requestResults();
    application.setProgress();
  }
  if (el.id === 'date-filter') {
    applicationState.dateFilter = el.value;
    document.querySelector('#results').innerHTML = application.requestResults();
    application.setProgress();
  }
  if (el.id === 'response-group') {
    applicationState.responseGroup = el.value;
    application.paint();
  }
  if (el.id === 'response-filter') {
    applicationState.responseFilter = el.value;
    application.paint();
  }
}
/**
 * Сохраняет текущий ввод без потери фокуса и перерисовки всей формы.
 * @param {Event} event Событие DOM; стандартное действие может быть отменено.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function handleInput(event) {
  if (applicationState.scheduleManager.handleInput(event)) return;
  const el = event.target;
  if (el.id === 'response-search') {
    const pos = el.selectionStart;
    applicationState.responseSearch = el.value;
    application.paint();
    const field = document.querySelector('#response-search');
    field.focus();
    field.setSelectionRange(pos, pos);
    return;
  }
  if (el.id === 'search') {
    applicationState.search = el.value;
    document.querySelector('#results').innerHTML = application.requestResults();
    application.setProgress();
  }
  if (el.id === 'group-search') filterRequestGroups(el.closest('#group-picker'), el.value);
  if (el.id === 'admin-search') {
    const pos = el.selectionStart;
    applicationState.search = el.value;
    application.paint();
    const field = document.querySelector('#admin-search');
    field.focus();
    field.setSelectionRange(pos, pos);
  }
}
/**
 * Обрабатывает данные доступа.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function handleAccessHash() {
  const incoming = application.takeAccessFromAddress();
  if (!incoming.present) return;
  if (applicationState.busy) {
    toast('Дождитесь завершения текущего действия, затем откройте ссылку доступа ещё раз.');
    return;
  }
  if (document.querySelector('#modal').open) {
    toast('Сначала закройте текущую форму, затем откройте ссылку доступа ещё раз.');
    return;
  }
  applicationState.accessToken = incoming.token;
  application.renderAccessPage();
}
