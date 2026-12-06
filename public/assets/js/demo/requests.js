/**
 * Изолированная браузерная демонстрация и тестовые данные.
 * @module demo/requests.js
 */

import { ApiError, validateRequest } from "../domain.js";
import { clone } from "./common.js";
export const demoRequestsMethods = {
  /**
   * Создаёт данные заявки только в вымышленном браузерном наборе.
   * @param {Object} data Разрешённые поля операции; окончательная проверка выполняется сервером.
   * @returns {Promise<Object>} Представление результата операции на вымышленных данных; отказ бросает ApiError.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  async createRequest(data) {
    await this.pause();
    if (!this.actor().roles.some(r => ['teacher', 'admin'].includes(r))) throw new ApiError('FORBIDDEN', 'Раздел доступен преподавателю.');
    const valid = validateRequest(data);
    if (valid.audience === 'free' && !valid.demoSchedule) throw new ApiError('SCHEDULE_UNAVAILABLE', 'Расписание не подключено. Включите демонстрационный пример или выберите другой режим.');
    const id = globalThis.crypto.randomUUID();
    const available = this.state.groups.filter(g => g.status === 'active');
    const groupIds = valid.audience === 'all' ? available.map(g => g.id) : valid.audience === 'free' ? ['g1', 'g3'] : valid.groupIds;
    if (groupIds.some(id => !available.some(g => g.id === id))) throw new ApiError('VALIDATION_ERROR', 'Группа не найдена.');
    const e = {
      ...valid,
      id,
      groupIds,
      authorId: this.actorId,
      lifecycle: 'active',
      needsRefill: false
    };
    this.state.requests.unshift(e);
    for (const groupId of groupIds) this.state.approvals.push({
      id: `${id}-${groupId}`,
      requestId: id,
      groupId,
      decision: 'pending',
      decidedBy: null
    });
    this.save();
    return this.present(e);
  },
  /**
   * Обновляет данные заявки только в вымышленном браузерном наборе.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @param {Object} data Разрешённые поля операции; окончательная проверка выполняется сервером.
   * @returns {Promise<Object>} Представление результата операции на вымышленных данных; отказ бросает ApiError.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  async updateRequest(id, data) {
    await this.pause();
    const e = this.request(id);
    if (!this.present(e).allowedActions.includes('edit')) throw new ApiError('FORBIDDEN', 'Редактирование недоступно.');
    // Changing schedule/audience after publication is intentionally unresolved.
    const valid = validateRequest({
      ...e,
      ...data
    });
    if (valid.limit !== null && valid.limit < this.count(id)) throw new ApiError('VALIDATION_ERROR', 'Лимит меньше числа подтверждённых участников.', {
      limit: 'Увеличьте лимит.'
    });
    Object.assign(e, {
      title: valid.title,
      description: valid.description,
      location: valid.location,
      limit: valid.limit
    });
    if (Object.prototype.hasOwnProperty.call(data, 'limit')) this.promoteReserved(e);
    this.save();
    return this.present(e);
  },
  /**
   * Отменяет либо завершает вымышленную заявку после проверки автора и активного состояния.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @param {string} action Допустимое доменное действие либо команда интерфейса.
   * @returns {Promise<Object>} Представление результата операции на вымышленных данных; отказ бросает ApiError.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  async changeLifecycle(id, action) {
    await this.pause();
    const e = this.request(id);
    if (!this.present(e).allowedActions.includes(action)) throw new ApiError('FORBIDDEN', 'Действие недоступно.');
    e.lifecycle = action === 'cancel' ? 'cancelled' : 'completed';
    this.save();
    return this.present(e);
  },
  /**
   * Сохраняет решение данные группы только в вымышленном браузерном наборе.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @param {string} decision Решение согласующего: approved либо rejected.
   * @returns {Promise<Object>} Представление результата операции на вымышленных данных; отказ бросает ApiError.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  async decideGroup(id, decision) {
    await this.pause();
    const a = this.state.approvals.find(a => a.id === id);
    if (!a || this.responsible(this.state.groups.find(g => g.id === a.groupId)) !== this.actorId) throw new ApiError('FORBIDDEN', 'Решение принимает ответственный группы.');
    if (!['approved', 'rejected'].includes(decision) || a.decision !== 'pending' || this.request(a.requestId).lifecycle !== 'active') throw new ApiError('STATE_CHANGED', 'Решение уже принято или заявка закрыта.');
    a.decision = decision;
    a.decidedBy = this.actorId;
    if (decision === 'approved') for (const u of this.state.users.filter(u => u.groupId === a.groupId && u.active !== false && u.roles.includes('student'))) this.state.invitations.push({
      id: `${a.requestId}-${u.id}`,
      requestId: a.requestId,
      userId: u.id,
      groupId: a.groupId,
      response: 'pending'
    });
    this.save();
    return clone(a);
  },
  /**
   * Сохраняет ответ данные приглашения только в вымышленном браузерном наборе.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @param {string} action Допустимое доменное действие либо команда интерфейса.
   * @returns {Promise<Object>} Представление результата операции на вымышленных данных; отказ бросает ApiError.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  async respondInvitation(id, action) {
    await this.pause();
    const {
      i,
      e,
      pendingAccept
    } = this.responseContext(id, action);
    if (action === 'accept' && i.response === 'accepted') return this.presentInvite(i);
    if (action === 'reserve' && i.response === 'reserved') return this.presentInvite(i);
    if (pendingAccept && e.limit !== null && this.count(e.id) >= e.limit) throw new ApiError('CAPACITY_FULL', 'Свободных мест больше нет.');
    const view = this.presentInvite(i);
    const explicitReserve = action === 'reserve' && i.response === 'pending' && e.lifecycle === 'active' && this.actor().active !== false && this.actor().roles.includes('student') && this.state.approvals.some(a => a.requestId === e.id && a.groupId === i.groupId && a.decision === 'approved');
    if (!explicitReserve && !view.allowedActions.includes(action)) throw new ApiError('STATE_CHANGED', 'Состояние приглашения изменилось. Обновите список.');
    if (['accept', 'reserve'].includes(action) && this.hasParticipationConflict(i)) throw new ApiError('TIME_CONFLICT', 'У вас уже есть участие в это время.');
    if (action === 'reserve') {
      i.response = 'reserved';
      i.reservedAt = this.reservationTime();
      this.promoteReserved(e);
      if (i.response === 'reserved') this.notifyParticipant(i, 'Вы в резерве', e.title + ': место будет подтверждено автоматически, когда освободится.');
    } else if (action === 'accept') {
      i.response = 'accepted';
      i.reservedAt = null;
      this.declineConflictingInvitations(i);
      if (e.limit !== null && this.count(e.id) >= e.limit) e.needsRefill = false;
    } else if (action === 'withdraw') {
      const wasAccepted = i.response === 'accepted';
      i.response = 'withdrawn';
      i.reservedAt = null;
      if (wasAccepted) {
        e.needsRefill = e.limit !== null;
        this.promoteReserved(e);
      }
    } else {
      i.response = 'declined';
      i.reservedAt = null;
    }
    this.save();
    return this.presentInvite(i);
  },
  /**
   * Проверяет доступ к вымышленному приглашению и имитирует выбранную гонку данных.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @param {string} action Допустимое доменное действие либо команда интерфейса.
   * @returns {Object} Результат преобразования или представление данных.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  responseContext(id, action) {
    const i = this.state.invitations.find(i => i.id === id);
    if (!i || i.userId !== this.actorId) throw new ApiError('FORBIDDEN', 'Приглашение недоступно.');
    const e = this.request(i.requestId);
    if (!['accept', 'reserve', 'decline', 'withdraw'].includes(action)) throw new ApiError('VALIDATION_ERROR', 'Неизвестное действие.');
    if (e.lifecycle !== 'active' || !this.state.approvals.some(a => a.requestId === e.id && a.groupId === i.groupId && a.decision === 'approved')) throw new ApiError('STATE_CHANGED', 'Приглашение больше недоступно.');
    if (this.eventEnded(e)) throw new ApiError('EVENT_ENDED', 'Время мероприятия уже закончилось.');
    if (action !== 'decline' && this.eventStarted(e)) throw new ApiError('EVENT_STARTED', 'Мероприятие уже началось. Запись и отмена участия недоступны.');
    const pendingAccept = action === 'accept' && i.response === 'pending';
    if (pendingAccept && this.scenario === 'last_place') {
      this.scenario = 'normal';
      throw new ApiError('CAPACITY_FULL', 'Последнее место уже заняли. Обновите приглашения.');
    }
    if (pendingAccept && this.scenario === 'conflict') {
      this.scenario = 'normal';
      throw new ApiError('TIME_CONFLICT', 'В это время у вас уже подтверждено участие в другом мероприятии.');
    }
    return {
      i,
      e,
      pendingAccept
    };
  }
};
