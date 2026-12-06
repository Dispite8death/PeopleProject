/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module ui/dialog.js
 */

import { FormGuard } from "../form-guard.js";
import { icon } from "./icons.js";
export const modalGuard = new FormGuard();
export let modal = null;
export let pendingDiscard = null;
export let restoreFocus = null;
export let restoreScroll = 0;
/**
 * Очищает локальное состояние формы и отложенного подтверждения.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function clearModalState() {
  modalGuard.clear();
  pendingDiscard = null;
  restoreFocus = null;
  restoreScroll = 0;
}
/**
 * Получает диалог и один раз подключает безопасные обработчики закрытия.
 * @returns {HTMLDialogElement} Результат преобразования или представление данных.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function modalElement() {
  const el = document.querySelector('#modal');
  if (modal === el) return el;
  modal = el;
  // Повторный native cancel у CloseWatcher может быть non-cancelable.
  // Обрабатываем Escape до запроса закрытия, сохраняя тот же путь подтверждения.
  el.addEventListener('keydown', event => {
    if (event.key !== 'Escape' || event.isComposing) return;
    event.preventDefault();
    event.stopPropagation();
    if (pendingDiscard) continueEditing();else requestCloseModal();
  }, {
    capture: true
  });
  el.addEventListener('cancel', event => {
    event.preventDefault();
    if (pendingDiscard) continueEditing();else requestCloseModal();
  });
  el.addEventListener('close', () => {
    // A programmatic close can be followed immediately by a new open before the
    // native close event is delivered. Do not reset that new form's snapshot.
    if (!el.open) {
      clearModalState();
      el.replaceChildren();
    }
  });
  el.addEventListener('click', event => {
    const control = event.target.closest('[data-form-guard-action]');
    if (!control) return;
    event.preventDefault();
    event.stopPropagation();
    if (control.dataset.formGuardAction === 'continue') continueEditing();else if (control.dataset.formGuardAction === 'discard') {
      const proceed = pendingDiscard;
      pendingDiscard = null;
      if (proceed) proceed();
    }
  });
  return el;
}
/**
 * Возвращает неизменённую форму после отмены запроса закрытия.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function continueEditing() {
  const el = modalElement(),
    content = el.querySelector('.modal-content');
  el.querySelector('.form-guard-prompt')?.remove();
  if (content) {
    content.hidden = false;
    content.inert = false;
  }
  el.setAttribute('aria-labelledby', 'dialog-title');
  pendingDiscard = null;
  el.scrollTop = restoreScroll;
  if (restoreFocus?.isConnected && !restoreFocus.disabled) restoreFocus.focus({
    preventScroll: true
  });
  restoreFocus = null;
}
/**
 * Показывает явный выбор перед потерей несохранённых данных.
 * @param {Function} proceed Продолжение после явного разрешения потери изменений.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function confirmDiscard(proceed) {
  const el = modalElement();
  if (pendingDiscard) return false;
  pendingDiscard = proceed;
  restoreFocus = document.activeElement;
  restoreScroll = el.scrollTop;
  const content = el.querySelector('.modal-content');
  if (content) {
    content.inert = true;
    content.hidden = true;
  }
  const prompt = document.createElement('section');
  prompt.className = 'form-guard-prompt';
  prompt.innerHTML = `<h2 id="form-guard-title">Закрыть без сохранения?</h2>
<p id="form-guard-description">В форме есть несохранённые изменения. Если закрыть её, введённые данные будут потеряны.</p>
<div class="form-guard-actions"><button class="button primary" type="button" data-form-guard-action="continue">Продолжить заполнение</button><button class="button secondary danger-quiet" type="button" data-form-guard-action="discard">Закрыть без сохранения</button></div>`;
  el.append(prompt);
  el.setAttribute('aria-labelledby', 'form-guard-title');
  prompt.setAttribute('role', 'alertdialog');
  prompt.setAttribute('aria-labelledby', 'form-guard-title');
  prompt.setAttribute('aria-describedby', 'form-guard-description');
  el.scrollTop = 0;
  prompt.querySelector('[data-form-guard-action="continue"]').focus();
  return false;
}
/**
 * Заменяет содержимое диалога и начинает отслеживание формы.
 * @param {string} html Разметка из доверенного шаблона с экранированными пользовательскими значениями.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function replaceModal(html) {
  const el = modalElement();
  clearModalState();
  el.innerHTML = `<div class="modal-content"><button class="icon-button modal-close" type="button" data-action="close-modal" aria-label="Закрыть">${icon('close')}</button>${html}</div>`;
  el.setAttribute('aria-labelledby', 'dialog-title');
  const form = el.querySelector('form');
  if (form) modalGuard.track(form.id, () => new FormData(form).entries());
  if (!el.open) el.showModal();else el.querySelector('input:not([disabled]),textarea:not([disabled]),select:not([disabled]),button')?.focus();
  return true;
}

// A dirty modal is kept intact while replacement waits for explicit discard.
/**
 * Открывает форму, сохраняя прежние несохранённые данные до явного решения.
 * @param {string} html Разметка из доверенного шаблона с экранированными пользовательскими значениями.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Может менять состояние интерфейса или DOM; сетевые изменения проходят через API.
 */
export function openModal(html) {
  const el = modalElement();
  if (el.open && modalGuard.dirty) return confirmDiscard(() => replaceModal(html));
  return replaceModal(html);
}
/**
 * Запрашивает закрытие формы и подтверждение потери введённых данных.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Может менять состояние интерфейса или DOM; сетевые изменения проходят через API.
 */
export function requestCloseModal() {
  const el = modalElement();
  if (!el.open) return true;
  if (modalGuard.dirty) return confirmDiscard(() => closeModal());
  return closeModal();
}
/**
 * Закрывает форму после успеха либо запускает проверку несохранённых изменений.
 * @param {boolean} force Признак немедленного закрытия после успешной операции.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Может менять состояние интерфейса или DOM; сетевые изменения проходят через API.
 */
export function closeModal(force = true) {
  if (!force) return requestCloseModal();
  const el = modalElement();
  clearModalState();
  el.close();
  el.replaceChildren();
  return true;
}
if (typeof window !== 'undefined') window.addEventListener('beforeunload', event => {
  if (modal?.open && modalGuard.dirty) {
    event.preventDefault();
    event.returnValue = '';
  }
});
