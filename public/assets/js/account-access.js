/**
 * Проверяет одноразовый секрет: ровно 64 строчных hex-символа.
 * @module account-access.js
 */

// Ссылка хранит секрет во фрагменте: он не попадает в HTTP-запрос и Referer.
/**
 * Проверяет одноразовый секрет: ровно 64 строчных hex-символа.
 * @param {string} token Одноразовый секрет; не записывается в журнал или постоянное хранилище браузера.
 * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
const validToken = token => typeof token === 'string' && token.length === 64 && /^[a-f0-9]+$/.test(token);
/**
 * Проверяет фрагмент одноразовой ссылки без чтения query-параметров.
 * @param {string} fragment Фрагмент адреса после символа #.
 * @returns {Object} Результат преобразования или представление данных.
 * @remarks Не отправляет запросов и не изменяет исходный объект без явно описанного результата.
 */
export function readAccessFragment(fragment) {
  const params = new URLSearchParams(String(fragment || '').replace(/^#/, ''));
  if (!params.has('access')) return {
    present: false,
    token: null
  };
  const tokens = params.getAll('access');
  const token = tokens.length === 1 && Array.from(params).length === 1 && validToken(tokens[0]) ? tokens[0] : null;
  return {
    present: true,
    token
  };
}
/**
 * Создаёт адрес с секретом только во фрагменте и удаляет прежние query-данные.
 * @param {string} pageUrl Исходный адрес собственной страницы.
 * @param {string} token Одноразовый секрет; не записывается в журнал или постоянное хранилище браузера.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Не отправляет запросов и не изменяет исходный объект без явно описанного результата.
 */
export function createAccessUrl(pageUrl, token) {
  if (!validToken(token)) throw new Error('Некорректная ссылка доступа.');
  const url = new URL(pageUrl);
  if (!['http:', 'https:'].includes(url.protocol)) throw new Error('Некорректный адрес сайта.');
  url.username = '';
  url.password = '';
  url.search = '';
  url.hash = 'access=' + token;
  return url.href;
}
/**
 * Проверяет длину пароля, байтовый предел и совпадение повторного ввода.
 * @param {string} password Введённый пароль без обрезания пробелов.
 * @param {string} confirmation Повтор пароля для проверки совпадения.
 * @returns {string|null} Результат преобразования или представление данных.
 * @remarks Не отправляет запросов и не изменяет исходный объект без явно описанного результата.
 */
export function passwordError(password, confirmation) {
  if (typeof password !== 'string' || Array.from(password).length < 12) return 'Пароль должен содержать не менее 12 символов.';
  if (new TextEncoder().encode(password).length > 72) return 'Пароль слишком длинный. Используйте более короткую фразу.';
  if (password.includes('\0')) return 'Пароль содержит недопустимый символ.';
  if (password !== confirmation) return 'Пароли не совпадают. Проверьте повторный ввод.';
  return null;
}
