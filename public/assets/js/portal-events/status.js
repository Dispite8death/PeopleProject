/** @module portal-events/status Человеческая обратная связь через текстовый DOM API. */

/**
 * Обновляет только предусмотренную строку состояния внутри данного модуля.
 * @param {HTMLElement} root Контейнер, за пределы которого поиск не выходит.
 * @param {string} message Безопасный пользовательский текст; даже HTML-подобная строка выводится буквально.
 * @param {boolean} error Установить alert для ошибки, иначе status.
 * @returns {void} Изменяет textContent/hidden/role только найденного элемента.
 */
export function setStatus(root, message, error = false) {
  const status = root.querySelector('[data-events-status]');
  if (!status) return;
  status.textContent = message;
  status.hidden = !message;
  status.setAttribute('role', error ? 'alert' : 'status');
}

/**
 * Формирует понятное сообщение из согласованной ошибки JSON, не показывая тело HTML/исключение сети.
 * @param {Object|null} payload Ответ {ok:false,error:{message,fields}}.
 * @returns {string} Текст без интерпретации HTML; исходный пароль/запрос сюда не передаётся.
 */
export function errorMessage(payload) {
  const message = typeof payload?.error?.message === 'string' ? payload.error.message : 'Не удалось выполнить действие. Обновите раздел и проверьте его состояние.';
  const fields = Object.values(payload?.error?.fields || {}).filter(value => typeof value === 'string');
  return [message, ...fields].join(' ');
}
