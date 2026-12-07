/**
 * Изолированное улучшение PHP-представлений модуля. Реальные hooks подключения/закрытия предоставляет движок ЛК.
 * @module portal-events/index
 */
import {formTarget, formValues, lockForm} from './forms.js';
import {browserNavigate, localURL} from './navigation.js';
import {errorMessage, setStatus} from './status.js';

const instances = new WeakMap();

/**
 * Подключает один обработчик к собственному контейнеру; повторный mount не удваивает запросы.
 * @param {HTMLElement} root Элемент data-events-module; не document/body оболочки.
 * @param {Object} options Необязательные fetch и navigate(url), переданные доверенным кодом движка.
 * @returns {()=>void} Функция отключения данного экземпляра, включая текущие запросы.
 */
export function mount(root, options = {}) {
  if (!root?.matches?.('[data-events-module]')) throw new TypeError('Нужен контейнер модуля мероприятий.');
  if (instances.has(root)) return instances.get(root).release;
  const state = {root, options, alive: true, controller: new AbortController(), pending: new Map()};
  state.release = () => instances.get(root) === state ? unmount(root) : false;
  root.addEventListener('submit', event => handleSubmit(state, event), {signal: state.controller.signal});
  instances.set(root, state);
  return state.release;
}

/**
 * Освобождает только собственные обработчики/запросы; сессия, другие разделы и значения форм не меняются.
 * @param {HTMLElement} root Ранее подключённый контейнер.
 * @returns {boolean} Был ли найден и освобождён экземпляр.
 */
export function unmount(root) {
  const state = instances.get(root);
  if (!state) return false;
  state.alive = false;
  state.controller.abort();
  for (const task of state.pending.values()) {
    task.abort();
    task.restore();
  }
  instances.delete(root);
  return true;
}

/**
 * Обрабатывает только POST собственной формы; обычный POST остаётся fallback при отсутствии fetch.
 * @param {Object} state Внутренний экземпляр данного контейнера.
 * @param {SubmitEvent} event Событие собственной формы; чужое событие не перехватывается.
 * @returns {void} При поддержке улучшения останавливает штатный submit и запускает один запрос.
 */
function handleSubmit(state, event) {
  const form = event.target?.closest?.('form[data-events-form]');
  const request = state.options.fetch === undefined ? globalThis.fetch : state.options.fetch;
  if (!form || !state.root.contains(form) || String(form.method).toUpperCase() !== 'POST' || typeof request !== 'function') return;
  event.preventDefault();
  if (state.pending.has(form)) return;
  const target = localURL(state.root, formTarget(form, event.submitter));
  if (!target) return setStatus(state.root, 'Адрес действия не принадлежит этому разделу.', true);
  const values = formValues(form, event.submitter);
  const controller = new AbortController();
  const restore = lockForm(form);
  state.pending.set(form, {abort: () => controller.abort(), restore});
  setStatus(state.root, 'Выполняем действие…');
  void perform(state, request, target, values, controller).finally(() => {
    state.pending.delete(form);
    if (state.alive) restore();
  });
}

/**
 * Отправляет JSON без повторов/кеша и принимает только согласованный результат контроллера.
 * @param {Object} state Экземпляр; alive проверяется после каждого асинхронного этапа.
 * @param {Function} request Реальный fetch либо тестовый транспорт без сети.
 * @param {string} target Проверенный модульный путь.
 * @param {Object} values Поля формы с CSRF и стабильным operationKey; не сохраняются после запроса.
 * @param {AbortController} controller Сигнал отмены запроса при закрытии раздела.
 * @returns {Promise<void>} Обновляет текст ошибки либо выполняет разрешённую навигацию.
 */
async function perform(state, request, target, values, controller) {
  try {
    const headers = {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': values._csrf || ''};
    if (values.operationKey) headers['Idempotency-Key'] = values.operationKey;
    const response = await request(target, {method: 'POST', credentials: 'same-origin', headers, body: JSON.stringify(values), signal: controller.signal});
    const payload = await response.json();
    if (!state.alive) return;
    if (!response.ok || payload?.ok !== true) return setStatus(state.root, errorMessage(payload), true);
    if (!payload.redirect && typeof payload.message === 'string') return setStatus(state.root, payload.message);
    const next = localURL(state.root, payload.redirect);
    if (!next) return setStatus(state.root, 'Ответ получен. Обновите раздел, чтобы увидеть актуальное состояние.', true);
    const navigate = state.options.navigate || (url => browserNavigate(state.root, url));
    navigate(next);
  } catch {
    if (state.alive) setStatus(state.root, 'Не удалось подтвердить результат. Обновите раздел и проверьте состояние перед повтором.', true);
  }
}
