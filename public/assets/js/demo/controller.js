/**
 * Изолированная браузерная демонстрация и тестовые данные.
 * @module demo/controller.js
 */

import { KEY, clone } from "./common.js";
import { makeSeed } from "../seed.js";
import { ApiError, overlap } from "../domain.js";
import { demoParticipationMethods } from "./participation.js";
import { demoRequestsMethods } from "./requests.js";
import { demoAdministrationMethods } from "./administration.js";
export class DemoProvider {
  /**
   * Создаёт экземпляр и сохраняет явно переданные зависимости.
   * @param {Object} options Именованные параметры и зависимости операции.
   * @param {Storage} options.storage Изолированное хранилище демонстрации.
   * @param {number} options.delay Искусственная задержка демонстрации в миллисекундах.
   * @param {function():number} options.now Часы демонстрации; в тестах задаются явно.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  constructor({
    storage = globalThis.localStorage,
    delay = 160,
    now = Date.now
  } = {}) {
    this.storage = storage;
    this.delay = delay;
    this.now = now;
    this.actorId = 't1';
    this.scenario = 'normal';
    const saved = storage?.getItem(KEY);
    try {
      this.state = saved ? JSON.parse(saved) : makeSeed(this.now());
      if (this.state.version !== 1) throw Error();
    } catch {
      this.state = makeSeed(this.now());
    }
    this.normalizeState();
  }
  /**
   * Нормализует данные состояния только в вымышленном браузерном наборе.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  normalizeState() {
    for (const user of this.state.users) user.active ??= true;
    for (const group of this.state.groups) group.status ??= group.leaderId ? 'active' : 'draft';
    for (const invitation of this.state.invitations) invitation.reservedAt ??= null;
    this.state.notifications ??= [];
  }
  /**
   * Имитирует задержку ответа без сетевого запроса.
   * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  async pause() {
    if (this.delay) await new Promise(r => setTimeout(r, this.delay));
  }
  /**
   * Сохраняет только вымышленные данные в изолированное браузерное хранилище.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  save() {
    this.storage?.setItem(KEY, JSON.stringify(this.state));
  }
  /**
   * Возвращает выбранного вымышленного пользователя демонстрации.
   * @returns {Object} Текущий вымышленный профиль.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  actor() {
    return this.state.users.find(u => u.id === this.actorId);
  }
  /**
   * Переключает вымышленный профиль и сохраняет его локально.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  async setActor(id) {
    if (!this.state.users.some(u => u.id === id)) throw new ApiError('NOT_FOUND', 'Пользователь не найден.');
    this.actorId = id;
  }
  /**
   * Получает данные демонстрации только в вымышленном браузерном наборе.
   * @returns {Object[]} Вымышленные профили для переключения демонстрации.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  async getDemoActors() {
    return clone(this.state.users);
  }
  /**
   * Пересоздаёт исходный демонстрационный набор, не меняя серверную БД.
   * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  async reset() {
    this.state = makeSeed(this.now());
    this.normalizeState();
    this.actorId = 't1';
    this.scenario = 'normal';
    this.save();
  }
  /**
   * Выбирает явный сценарий демонстрационной ошибки либо гонки.
   * @param {unknown} value Значение, допустимость которого определяется проверкой функции.
   * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  async setScenario(value) {
    this.scenario = value;
  }
  /**
   * Определяет вымышленного согласующего: куратор, а при его отсутствии староста.
   * @param {Object} group Группа с состоянием и назначенными ответственными.
   * @returns {string|null} Id куратора либо старосты; null при отсутствии назначения.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  responsible(group) {
    return group.curatorId || group.leaderId;
  }
  /**
   * Находит демонстрационную заявку по id либо бросает NOT_FOUND.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @returns {Object} Исходная вымышленная заявка; при отсутствии бросает ApiError.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  request(id) {
    const e = this.state.requests.find(e => e.id === id);
    if (!e) throw new ApiError('NOT_FOUND', 'Заявка не найдена.');
    return e;
  }
  /**
   * Проверяет наступление начала заявки по текущему времени.
   * @param {Object} request Заявка с временем, лимитом и жизненным циклом.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  eventStarted(request) {
    return this.now() >= Date.parse(request.startsAt);
  }
  /**
   * Проверяет наступление окончания заявки по текущему времени.
   * @param {Object} request Заявка с временем, лимитом и жизненным циклом.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  eventEnded(request) {
    return this.now() >= Date.parse(request.endsAt);
  }
  /**
   * Считает только подтверждённые основные места вымышленной заявки.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @returns {number} Число основных подтверждённых участников.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  count(id) {
    return this.state.invitations.filter(i => i.requestId === id && i.response === 'accepted').length;
  }
  /**
   * Возвращает действующий демонстрационный резерв в порядке FIFO.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @returns {Object[]} Действующий вымышленный резерв в порядке FIFO.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  reservationQueue(id) {
    return this.state.invitations.filter(i => i.requestId === id && i.response === 'reserved').sort((a, b) => (a.reservedAt || '').localeCompare(b.reservedAt || '') || a.id.localeCompare(b.id));
  }
  /**
   * Выдаёт возрастающее время очереди для устойчивого порядка резерва.
   * @returns {string} ISO-время, возрастающее относительно последней записи резерва.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  reservationTime() {
    return new Date(Math.max(this.now(), ...this.state.invitations.map(i => Date.parse(i.reservedAt) || 0)) + 1).toISOString();
  }
  /**
   * Проверяет пересечение приглашения с подтверждёнными участиями демонстрационного студента.
   * @param {Object} invitation Личное приглашение и сохранённое состояние ответа.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  hasParticipationConflict(invitation) {
    const request = this.request(invitation.requestId);
    return this.state.invitations.some(other => other.userId === invitation.userId && other.requestId !== request.id && other.response === 'accepted' && this.request(other.requestId).lifecycle === 'active' && overlap(request, this.request(other.requestId)));
  }
}
Object.assign(DemoProvider.prototype, demoParticipationMethods, demoRequestsMethods, demoAdministrationMethods);
