/**
 * Изолированная браузерная демонстрация и тестовые данные.
 * @module demo/administration.js
 */

import { ApiError } from "../domain.js";
import { clone } from "./common.js";
export const demoAdministrationMethods = {
  /**
   * Отклоняет административную демонстрационную команду для пользователя без роли admin.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  requireAdmin() {
    if (!this.actor().roles.includes('admin')) throw new ApiError('FORBIDDEN', 'Требуются права администратора.');
  },
  /**
   * Сохраняет данные пользователя только в вымышленном браузерном наборе.
   * @param {Object} data Разрешённые поля операции; окончательная проверка выполняется сервером.
   * @returns {Promise<Object>} Представление результата операции на вымышленных данных; отказ бросает ApiError.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  async saveUser(data) {
    await this.pause();
    this.requireAdmin();
    const existing = data.id ? this.state.users.find(u => u.id === data.id) : null;
    if (data.id && !existing) throw new ApiError('NOT_FOUND', 'Пользователь не найден.');
    const value = {
      ...existing,
      ...data
    };
    if (typeof value.name !== 'string' || !value.name.trim() || value.name.trim().length > 120 || typeof value.email !== 'string' || value.email.length > 254 || !/^\S+@\S+\.\S+$/.test(value.email) || !Array.isArray(value.roles) || !value.roles.length) throw new ApiError('VALIDATION_ERROR', 'Укажите имя, корректный email и хотя бы одну роль.');
    if (value.roles.some(r => !['teacher', 'curator', 'leader', 'student', 'admin'].includes(r)) || new Set(value.roles).size !== value.roles.length) throw new ApiError('VALIDATION_ERROR', 'Выберите неповторяющиеся роли из списка.');
    if (value.roles.includes('leader') && !value.roles.includes('student')) throw new ApiError('VALIDATION_ERROR', 'Староста должен оставаться студентом.');
    if (value.roles.includes('student') && (value.roles.includes('teacher') || value.roles.includes('curator'))) throw new ApiError('VALIDATION_ERROR', 'Студент не совмещает роли преподавателя и куратора.');
    if (value.roles.includes('student') && !value.groupId) throw new ApiError('VALIDATION_ERROR', 'Студенту нужна учебная группа.');
    if (value.groupId && !this.state.groups.some(g => g.id === value.groupId)) throw new ApiError('VALIDATION_ERROR', 'Группа не найдена.');
    const email = value.email.trim().toLowerCase();
    if (this.state.users.some(u => u.id !== data.id && u.email.toLowerCase() === email)) throw new ApiError('VALIDATION_ERROR', 'Этот email уже используется.');
    if (existing && this.state.groups.some(g => g.curatorId === existing.id && !value.roles.includes('curator') || g.leaderId === existing.id && (!value.roles.includes('leader') || !value.roles.includes('student') || value.groupId !== g.id))) throw new ApiError('VALIDATION_ERROR', 'Сначала измените назначение ответственного в группе.');
    if (existing && !value.roles.includes('student') && this.state.invitations.some(i => i.userId === existing.id && ['accepted', 'reserved'].includes(i.response) && this.request(i.requestId).lifecycle === 'active')) throw new ApiError('VALIDATION_ERROR', 'Сначала отмените подтверждённое участие или выйдите из резерва активной заявки.');
    const user = {
      id: existing?.id || globalThis.crypto.randomUUID(),
      name: value.name.trim(),
      email,
      roles: [...value.roles],
      groupId: value.groupId ?? null,
      active: existing?.active ?? true
    };
    if (existing) Object.assign(existing, user);else this.state.users.push(user);
    this.save();
    return clone(user);
  },
  /**
   * Сохраняет данные группы только в вымышленном браузерном наборе.
   * @param {Object} data Разрешённые поля операции; окончательная проверка выполняется сервером.
   * @returns {Promise<Object>} Представление результата операции на вымышленных данных; отказ бросает ApiError.
   * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
   */
  async saveGroup(data) {
    await this.pause();
    this.requireAdmin();
    const existing = data.id ? this.state.groups.find(g => g.id === data.id) : null;
    if (data.id && !existing) throw new ApiError('NOT_FOUND', 'Группа не найдена.');
    const input = {
      ...existing,
      ...data
    };
    if (typeof input.name !== 'string' || !input.name.trim() || input.name.trim().length > 60) throw new ApiError('VALIDATION_ERROR', 'Введите название группы до 60 символов.');
    if (typeof (input.faculty ?? '') !== 'string' || (input.faculty ?? '').length > 160) throw new ApiError('VALIDATION_ERROR', 'Направление должно содержать до 160 символов.');
    if (this.state.groups.some(g => g.id !== data.id && g.name.toLowerCase() === input.name.trim().toLowerCase())) throw new ApiError('VALIDATION_ERROR', 'Группа с таким названием уже есть.');
    if (input.curatorId && !this.state.users.some(u => u.id === input.curatorId && u.active !== false && u.roles.includes('curator'))) throw new ApiError('VALIDATION_ERROR', 'Выберите активного пользователя с ролью куратора.');
    if (existing?.status === 'active' && !input.leaderId) throw new ApiError('VALIDATION_ERROR', 'У действующей группы должен быть староста. Назначьте замену.');
    if (input.leaderId && (!existing || !this.state.users.some(u => u.id === input.leaderId && u.active !== false && u.roles.includes('leader') && u.roles.includes('student') && u.groupId === existing.id))) throw new ApiError('VALIDATION_ERROR', 'Староста должен быть активным студентом этой группы с ролью старосты.');
    const value = {
      id: existing?.id || globalThis.crypto.randomUUID(),
      name: input.name.trim(),
      faculty: (input.faculty ?? '').trim(),
      curatorId: input.curatorId ?? null,
      leaderId: input.leaderId ?? null,
      status: input.leaderId ? 'active' : 'draft'
    };
    if (existing) Object.assign(existing, value);else this.state.groups.push(value);
    this.save();
    return clone(value);
  }
};
