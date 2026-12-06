/**
 * Изолированная браузерная демонстрация и тестовые данные.
 * @module demo/participation.js
 */

import { overlap, ApiError } from "../domain.js";
import { clone } from "./common.js";
export const demoParticipationMethods = {
  /**
   * Добавляет вымышленное уведомление участнику без отправки почты или MAX.
   * @param {Object} invitation Личное приглашение и сохранённое состояние ответа.
   * @param {string} title Заголовок элемента интерфейса.
   * @param {string} text Текст поля либо безопасного уведомления.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  notifyParticipant(invitation, title, text) {
    this.state.notifications.push({
      id: globalThis.crypto.randomUUID(),
      userId: invitation.userId,
      requestId: invitation.requestId,
      title,
      text,
      createdAt: new Date(this.now()).toISOString()
    });
  },
  /**
   * Отклоняет данные приглашения только в вымышленном браузерном наборе.
   * @param {Object} invitation Личное приглашение и сохранённое состояние ответа.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  declineConflictingInvitations(invitation) {
    const request = this.request(invitation.requestId);
    for (const other of this.state.invitations) {
      if (other.userId !== invitation.userId || other.requestId === request.id || !['pending', 'reserved'].includes(other.response) || this.request(other.requestId).lifecycle !== 'active' || !overlap(request, this.request(other.requestId))) continue;
      if (other.response === 'reserved') this.notifyParticipant(other, 'Резерв больше недоступен', this.request(other.requestId).title + ': проверьте свои мероприятия и приглашения.');
      other.response = 'declined';
      other.reservedAt = null;
    }
  },
  /**
   * Заменяет освободившееся место первым допустимым запасным и обновляет демоуведомления.
   * @param {Object} request Заявка с временем, лимитом и жизненным циклом.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  promoteReserved(request) {
    if (request.lifecycle !== 'active' || this.eventStarted(request)) return;
    for (const invitation of this.reservationQueue(request.id)) {
      if (request.limit !== null && this.count(request.id) >= request.limit) break;
      const user = this.state.users.find(item => item.id === invitation.userId);
      const approved = this.state.approvals.some(item => item.requestId === request.id && item.groupId === invitation.groupId && item.decision === 'approved');
      if (!user || user.active === false || !user.roles.includes('student') || !approved || this.hasParticipationConflict(invitation)) {
        invitation.response = 'declined';
        invitation.reservedAt = null;
        this.notifyParticipant(invitation, 'Резерв больше недоступен', request.title + ': проверьте свои мероприятия и приглашения.');
        continue;
      }
      invitation.response = 'accepted';
      invitation.reservedAt = null;
      this.declineConflictingInvitations(invitation);
      this.notifyParticipant(invitation, 'Место освободилось', request.title + ': ваше участие автоматически подтверждено из резерва.');
    }
    if (request.limit === null || this.count(request.id) >= request.limit) request.needsRefill = false;
  },
  /**
   * Формирует безопасное представление демонстрационной заявки для текущего пользователя.
   * @param {Object} e Заявка с временем, набором и разрешёнными действиями.
   * @returns {Object} Результат преобразования или представление данных.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  present(e) {
    const approvals = this.state.approvals.filter(a => a.requestId === e.id);
    const count = this.count(e.id);
    const full = e.limit !== null && count >= e.limit;
    const recruitment = full ? 'full' : e.needsRefill ? 'refill' : approvals.some(a => a.decision === 'approved') ? 'open' : 'awaiting_approvals';
    const own = e.authorId === this.actorId;
    return {
      ...clone(e),
      participantCount: count,
      reservedCount: this.reservationQueue(e.id).length,
      recruitment,
      status: e.lifecycle === 'active' ? recruitment : e.lifecycle,
      approvalsCount: approvals.filter(a => a.decision === 'approved').length,
      groupsCount: approvals.length,
      allowedActions: own && e.lifecycle === 'active' ? ['edit', 'cancel', 'complete'] : []
    };
  },
  /**
   * Формирует личное приглашение с разрешёнными ответами и позицией в резерве.
   * @param {Object} i Личное приглашение и ответ студента.
   * @returns {Object} Результат преобразования или представление данных.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  presentInvite(i) {
    const e = this.present(this.request(i.requestId));
    const approved = this.state.approvals.some(a => a.requestId === e.id && a.groupId === i.groupId && a.decision === 'approved');
    const state = e.lifecycle !== 'active' ? e.lifecycle : i.response === 'pending' && e.recruitment === 'full' ? 'full' : i.response;
    let allowedActions = [];
    if (i.userId === this.actorId && this.actor().active !== false && this.actor().roles.includes('student') && e.lifecycle === 'active' && approved && !this.eventEnded(e)) allowedActions = this.eventStarted(e) ? i.response === 'pending' ? ['decline'] : [] : ['accepted', 'reserved'].includes(i.response) ? ['withdraw'] : i.response === 'pending' ? e.recruitment === 'full' ? ['reserve', 'decline'] : ['accept', 'decline'] : [];
    return {
      ...clone(i),
      state,
      request: e,
      allowedActions,
      reservationPosition: i.response === 'reserved' ? this.reservationQueue(e.id).findIndex(item => item.id === i.id) + 1 : null,
      reservedAt: i.response === 'reserved' ? i.reservedAt : null
    };
  },
  /**
   * Получает данные рабочего пространства только в вымышленном браузерном наборе.
   * @returns {Promise<Object>} Представление результата операции на вымышленных данных; отказ бросает ApiError.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  async getWorkspace() {
    await this.pause();
    if (this.scenario === 'error') {
      this.scenario = 'normal';
      throw new ApiError('NETWORK_ERROR', 'Не удалось загрузить данные. Проверьте соединение и повторите попытку.');
    }
    const s = this.state,
      u = this.actor();
    const approvals = s.approvals.filter(a => this.responsible(s.groups.find(g => g.id === a.groupId)) === u.id).map(a => ({
      ...clone(a),
      request: this.present(this.request(a.requestId)),
      allowedActions: a.decision === 'pending' && this.request(a.requestId).lifecycle === 'active' ? ['approve', 'reject'] : []
    }));
    return {
      viewer: clone(u),
      groups: clone(s.groups),
      users: u.roles.includes('admin') ? clone(s.users) : [],
      requests: this.scenario === 'empty' ? [] : s.requests.filter(e => e.authorId === u.id).map(e => this.present(e)),
      approvals: this.scenario === 'empty' ? [] : approvals,
      invitations: this.scenario === 'empty' ? [] : s.invitations.filter(i => i.userId === u.id).map(i => this.presentInvite(i)),
      schedule: {
        connected: false,
        demoAvailable: true
      },
      notifications: [...s.notifications.filter(item => item.userId === u.id).slice(-50).reverse().map(({
        userId,
        ...item
      }) => clone(item)), {
        title: 'Добро пожаловать в ПОКЕМОН',
        text: 'Здесь преподаватели и студенты собирают команды для университетских дел.'
      }, {
        title: 'Демонстрационное пространство',
        text: 'Все люди и ответы вымышлены. Письма не отправляются.'
      }],
      mode: 'demo'
    };
  },
  /**
   * Получает данные заявки только в вымышленном браузерном наборе.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @returns {Promise<Object>} Представление заявки с решениями групп и допустимыми ответами студентов.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  async getRequest(id) {
    await this.pause();
    const e = this.request(id),
      u = this.actor(),
      s = this.state;
    const representative = s.approvals.some(a => a.requestId === id && this.responsible(s.groups.find(g => g.id === a.groupId)) === u.id);
    const invited = s.invitations.some(i => i.requestId === id && i.userId === u.id);
    if (e.authorId !== u.id && !representative && !invited) throw new ApiError('FORBIDDEN', 'Нет доступа к заявке.');
    const result = {
      request: this.present(e),
      author: s.users.find(u => u.id === e.authorId)?.name,
      approvals: [],
      responses: []
    };
    if (e.authorId === u.id) {
      result.approvals = s.approvals.filter(a => a.requestId === id).map(a => ({
        ...clone(a),
        responsibleName: s.users.find(u => u.id === this.responsible(s.groups.find(g => g.id === a.groupId)))?.name || null
      }));
      result.responses = s.invitations.filter(i => i.requestId === id).map(i => ({
        id: i.id,
        userId: i.userId,
        name: s.users.find(u => u.id === i.userId)?.name,
        groupId: i.groupId,
        response: i.response === 'withdrawn' ? 'declined' : i.response,
        reservationPosition: i.response === 'reserved' ? this.reservationQueue(id).findIndex(item => item.id === i.id) + 1 : null
      }));
    }
    return result;
  }
};
