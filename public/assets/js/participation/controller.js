/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module participation/controller.js
 */

import { kinds, count, errors } from "./common.js";
import { participationRenderingMethods } from "./rendering.js";
import { participationEventsMethods } from "./events.js";
export class ParticipationProfilesManager {
  /**
   * Создаёт экземпляр и сохраняет явно переданные зависимости.
   * @param {Object} options Именованные параметры и зависимости операции.
   * @param {function():Object} options.getApi Возвращает текущий HTTP-адаптер без копирования credentials.
   * @param {function():void} options.paint Перерисовывает активный раздел.
   * @param {function():boolean} options.isActive Проверяет, открыт ли управляемый раздел.
   * @param {function(Error):void} options.onUnauthorized Переводит ко входу при потере авторизации.
   * @param {function(string):Promise<void>} options.onOpenRequest Открывает полный отчёт по id заявки.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  constructor({
    getApi,
    paint,
    isActive,
    onUnauthorized,
    onOpenRequest
  }) {
    Object.assign(this, {
      getApi,
      paint,
      isActive,
      onUnauthorized,
      onOpenRequest
    });
    this.filters = {
      kind: 'students',
      search: '',
      page: 1,
      perPage: 20
    };
    this.data = null;
    this.detail = null;
    this.detailId = null;
    this.detailKind = null;
    this.detailPage = 1;
    this.loading = false;
    this.errors = [];
    this.sequence = 0;
  }
  /**
   * Перерисовывает профили только пока их раздел открыт.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  repaint() {
    if (this.isActive()) this.paint();
  }
  /**
   * Загружает страницу студентов либо групп с защитой от устаревшего ответа.
   * @param {Object} filters Фильтры списка и параметры серверной пагинации.
   * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  async load(filters = this.filters) {
    const next = {
      ...this.filters,
      ...filters,
      perPage: 20
    };
    if (!kinds.has(next.kind)) return;
    const sequence = ++this.sequence;
    this.filters = next;
    this.detailId = null;
    this.detailKind = null;
    this.detail = null;
    this.loading = true;
    this.errors = [];
    this.repaint();
    try {
      const data = await this.getApi().getParticipationProfiles(next);
      if (sequence !== this.sequence) return;
      this.data = data;
      const lastPage = Math.max(1, count(data.pagination?.pages));
      if (count(data.pagination?.page) > lastPage) {
        this.loading = false;
        await this.load({
          ...next,
          page: lastPage
        });
        return;
      }
    } catch (error) {
      if (sequence !== this.sequence) return;
      if (error.code === 'UNAUTHORIZED') this.onUnauthorized?.(error);else this.errors = errors(error);
    } finally {
      if (sequence === this.sequence) {
        this.loading = false;
        this.repaint();
      }
    }
  }
  /**
   * Загружает историю выбранного профиля по завершённым неотменённым мероприятиям.
   * @param {string} kind Тип профиля или сообщения из разрешённого набора.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @param {number} page Номер серверной страницы, начиная с 1.
   * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  async open(kind, id, page = 1) {
    if (!kinds.has(kind) || !id) return;
    const sequence = ++this.sequence;
    this.detailKind = kind;
    this.detailId = id;
    this.detailPage = page;
    this.detail = null;
    this.loading = true;
    this.errors = [];
    this.repaint();
    try {
      const detail = await this.getApi().getParticipationProfile(kind, id, {
        page,
        perPage: 20
      });
      if (sequence !== this.sequence) return;
      this.detail = detail;
      const lastPage = Math.max(1, count(detail.pagination?.pages));
      if (count(detail.pagination?.page) > lastPage) {
        this.loading = false;
        await this.open(kind, id, lastPage);
        return;
      }
    } catch (error) {
      if (sequence !== this.sequence) return;
      if (error.code === 'UNAUTHORIZED') this.onUnauthorized?.(error);else this.errors = errors(error);
    } finally {
      if (sequence === this.sequence) {
        this.loading = false;
        this.repaint();
      }
    }
  }
  /**
   * Обновляет текущую карточку профиля либо открытый список.
   * @returns {Promise<void>} Завершение загрузки текущей карточки либо списка профилей.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  async refresh() {
    return this.detailId ? this.open(this.detailKind, this.detailId, this.detailPage) : this.load();
  }
  /**
   * Возвращает к списку и делает незавершённые ответы карточки устаревшими.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  back() {
    this.sequence++;
    this.detail = null;
    this.detailId = null;
    this.detailKind = null;
    this.loading = false;
    this.errors = [];
    this.repaint();
    if (!this.data) void this.load();
  }
}
Object.assign(ParticipationProfilesManager.prototype, participationRenderingMethods, participationEventsMethods);
