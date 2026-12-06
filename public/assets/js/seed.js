/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module seed.js
 */

import { DEMO_USERS, DEMO_GROUPS } from './demo/seed-people.js';
import { makeDemoRequests } from './demo/seed-requests.js';
import { makeDemoApprovals, makeDemoInvitations } from './demo/seed-responses.js';
/**
 * Создаёт независимый вымышленный набор для локальной демонстрации и тестов.
 * @param {number|string} now Опорное время теста либо ISO-время сервера.
 * @returns {Object} Результат преобразования или представление данных.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function makeSeed(now = Date.now()) {
  const localDay = new Date(now + 11 * 60 * 60 * 1000);
  /**
   * Возвращает ISO-время относительно сегодняшнего полудня для вымышленных событий.
   * @param {number} offset Смещение вымышленной даты в сутках относительно сегодняшнего дня.
   * @returns {string} ISO-время вымышленного события относительно опорного полудня.
   * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
   */
  const dateAt = offset => new Date(Date.UTC(localDay.getUTCFullYear(), localDay.getUTCMonth(), localDay.getUTCDate() + offset)).toISOString().slice(0, 10);
  const users = structuredClone(DEMO_USERS),
    groups = structuredClone(DEMO_GROUPS);
  users.find(user => user.id === 's3').roles.push('leader');
  const requests = makeDemoRequests(dateAt);
  const approvals = makeDemoApprovals(requests, groups);
  const invitations = makeDemoInvitations(approvals, users);
  return {
    version: 1,
    users,
    groups,
    requests,
    approvals,
    invitations
  };
}
