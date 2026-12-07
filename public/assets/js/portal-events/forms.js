/** @module portal-events/forms Подготовка собственных POST-форм без кеширования введённых секретов. */

/**
 * Читает только именованные поля собственной формы; checkbox передаётся как boolean.
 * @param {HTMLFormElement} form Форма внутри контейнера модуля; файловых полей в контракте нет.
 * @param {HTMLElement|null} submitter Нажатая кнопка: её name/value определяет действие участия.
 * @returns {Object} Новый краткоживущий объект запроса; пароль не сохраняется в storage/истории.
 */
export function formValues(form, submitter) {
  const values = Object.create(null);
  for (const field of Array.from(form.elements || [])) {
    if (!field.name || field.disabled || ['submit', 'button', 'reset', 'file'].includes(field.type)) continue;
    if (field.type === 'checkbox') values[field.name] = Boolean(field.checked);
    else if (field.type !== 'radio' || field.checked) values[field.name] = String(field.value ?? '');
  }
  if (submitter?.name && !submitter.disabled) values[submitter.name] = String(submitter.value ?? '');
  if (typeof values.port === 'string' && /^\d+$/.test(values.port)) values.port = Number(values.port);
  return values;
}

/**
 * Выбирает действие кнопки проверки либо обычный action формы, не обращаясь к сети.
 * @param {HTMLFormElement} form Проверенная форма модуля.
 * @param {HTMLElement|null} submitter Кнопка с необязательным formaction.
 * @returns {string} Исходный адрес; допустимость same-origin проверяет navigation.localURL.
 */
export function formTarget(form, submitter) {
  return submitter?.getAttribute?.('formaction') || form.getAttribute('action') || '';
}

/**
 * Временно блокирует submit-кнопки одной формы, сохраняя исходное disabled-состояние.
 * @param {HTMLFormElement} form Форма выполняемого запроса.
 * @returns {()=>void} Восстановление кнопок без изменения значений или жизненного цикла ЛК.
 */
export function lockForm(form) {
  const buttons = Array.from(form.elements || []).filter(field => field.type === 'submit');
  const previous = buttons.map(button => Boolean(button.disabled));
  buttons.forEach(button => { button.disabled = true; });
  return () => buttons.forEach((button, index) => { button.disabled = previous[index]; });
}
