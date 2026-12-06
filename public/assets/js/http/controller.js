/**
 * HTTP-адаптер собственного серверного API.
 * @module http/controller.js
 */

import { ApiError } from "../domain.js";
import { httpAccountMethods } from "./account.js";
import { httpScheduleMethods } from "./schedule.js";
import { httpReportingMethods } from "./reporting.js";
import { httpRequestsMethods } from "./requests.js";
export class HttpProvider {
  /**
   * Создаёт экземпляр и сохраняет явно переданные зависимости.
   * @param {string} base Собственный базовый путь HTTP API.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Запросов не отправляет; создаёт только локальный кэш CSRF и ключей повтора.
   */
  constructor(base) {
    this.base = base.replace(/\/$/, '');
    this.pendingKeys = new Map();
    this.csrfToken = null;
    this.sessionPromise = null;
  }
  /**
   * Получает CSRF одной общей операцией для параллельных изменений.
   * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  async ensureSession() {
    if (this.csrfToken) return;
    // Одновременные изменения используют один запрос сессии.
    if (!this.sessionPromise) {
      this.sessionPromise = this.call('/auth/session').then(session => {
        if (typeof session?.csrfToken !== 'string' || !session.csrfToken) throw new ApiError('INVALID_RESPONSE', 'Сервер не выдал токен защиты формы. Обновите страницу.');
        this.csrfToken = session.csrfToken;
      }).finally(() => {
        this.sessionPromise = null;
      });
    }
    await this.sessionPromise;
  }
  /**
   * Выполняет серверный вход и сохраняет полученный CSRF в памяти.
   * @param {string} email Адрес электронной почты профиля.
   * @param {string} password Введённый пароль без обрезания пробелов.
   * @returns {Promise<Object>} Серверный результат входа; полученный CSRF сохранён в памяти.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  async login(email, password) {
    const result = await this.call('/auth/login', 'POST', {
      email,
      password
    }, {
      idempotent: false
    });
    this.csrfToken = result.csrfToken;
    return result;
  }
  /**
   * Завершает серверную сессию и принимает новый CSRF.
   * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  async logout() {
    const result = await this.call('/auth/logout', 'POST', {}, {
      idempotent: false
    });
    this.csrfToken = result.csrfToken;
  }
  /**
   * Выполняет защищённый HTTP-запрос, сохраняя ключ повтора при неизвестном исходе.
   * @param {string} path Путь маршрута API относительно базового адреса.
   * @param {string} method HTTP-метод операции.
   * @param {Object|undefined} body JSON-тело; отсутствие значения означает чтение без тела.
   * @param {Object} options Именованные параметры и зависимости операции.
   * @param {boolean} options.idempotent Сохранять один ключ повторной команды при неизвестном сетевом исходе.
   * @returns {Promise<*>} Поле data подтверждённого ответа API; отказ или неверный формат бросает ApiError.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  async call(path, method = 'GET', body, {
    idempotent = true
  } = {}) {
    if (body) await this.ensureSession();
    let response;
    const serialized = body ? JSON.stringify(body) : undefined,
      signature = body && idempotent ? `${method} ${path} ${serialized}` : null;
    if (signature && !this.pendingKeys.has(signature)) this.pendingKeys.set(signature, crypto.randomUUID());
    try {
      response = await fetch(this.base + path, {
        method,
        credentials: 'same-origin',
        headers: {
          Accept: 'application/json',
          ...(body ? {
            'Content-Type': 'application/json',
            'X-CSRF-Token': this.csrfToken,
            ...(signature ? {
              'Idempotency-Key': this.pendingKeys.get(signature)
            } : {})
          } : {})
        },
        body: serialized,
        signal: AbortSignal.timeout(15000)
      });
    } catch {
      throw new ApiError('NETWORK_ERROR', 'Сервер недоступен. Изменения не подтверждены. Повторите попытку.');
    }
    let payload;
    try {
      payload = await response.json();
    } catch {
      throw new ApiError('INVALID_RESPONSE', 'Сервер вернул некорректный ответ.');
    }
    if (signature && (response.ok || response.status < 500)) this.pendingKeys.delete(signature);
    if (payload?.error?.code === 'CSRF_FAILED') this.csrfToken = null;
    if (!response.ok) throw new ApiError(payload?.error?.code || 'HTTP_ERROR', payload?.error?.message || 'Не удалось выполнить запрос.', payload?.error?.fields || {});
    if (!payload || typeof payload !== 'object' || !Object.hasOwn(payload, 'data')) throw new ApiError('INVALID_RESPONSE', 'Сервер вернул ответ без данных.');
    return payload.data;
  }
  /**
   * Устанавливает пароль по одноразовой ссылке и принимает новый CSRF.
   * @param {string} token Одноразовый секрет; не записывается в журнал или постоянное хранилище браузера.
   * @param {string} password Введённый пароль без обрезания пробелов.
   * @returns {Promise<Object>} Результат погашения ссылки доступа; CSRF обновлён.
   * @remarks Запрашивает сервер; не принимает решений об авторизации на стороне клиента.
   */
  async completeAccess(token, password) {
    const result = await this.call('/auth/access', 'POST', {
      token,
      password
    }, {
      idempotent: false
    });
    if (typeof result?.csrfToken !== 'string' || !result.csrfToken) throw new ApiError('INVALID_RESPONSE', 'Сохранение пароля не подтверждено. Попробуйте войти с новым паролем.');
    this.csrfToken = result.csrfToken;
    return result;
  }
}
Object.assign(HttpProvider.prototype, httpAccountMethods, httpScheduleMethods, httpReportingMethods, httpRequestsMethods);
