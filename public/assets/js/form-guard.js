/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module form-guard.js
 */

// Отслеживаются только обычные формы. Пароли и одноразовые коды не читаются.
// Снимок остаётся в памяти вкладки; порядок полей не считается изменением.
const guardedForms = new Set(['request-form', 'user-form', 'group-form', 'feedback-form']);

/**
 * Создаёт устойчивый снимок полей формы для сравнения изменений.
 * @param {Iterable} entries Значения полей формы для сравнения снимков.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Не отправляет запросов и не изменяет исходный объект без явно описанного результата.
 */
export function formSnapshot(entries) {
  const fields = new Map();
  for (const [name, value] of entries) {
    const values = fields.get(name) || [];
    values.push(value);
    fields.set(name, values);
  }
  return JSON.stringify([...fields].sort(([a], [b]) => a < b ? -1 : a > b ? 1 : 0).map(([name, values]) => [name, values.map(value => JSON.stringify(value)).sort()]));
}
export class FormGuard {
  #read = null;
  #baseline = '';
  /**
   * Сохраняет чтение формы и исходный снимок для проверки несохранённых изменений.
   * @param {string} formId Имя отслеживаемой формы, исключающее смешение разных черновиков.
   * @param {function():Iterable} readEntries Функция чтения актуальных пар имя/значение формы.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
   */
  track(formId, readEntries) {
    this.clear();
    if (!guardedForms.has(formId)) return;
    this.#baseline = formSnapshot(readEntries());
    this.#read = readEntries;
  }
  /**
   * Проверяет наличие значимых несохранённых изменений.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
   */
  get dirty() {
    return this.#read !== null && formSnapshot(this.#read()) !== this.#baseline;
  }
  /**
   * Удаляет исходный снимок и ссылку на функцию чтения формы.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
   */
  clear() {
    this.#read = null;
    this.#baseline = '';
  }
}
