/**
 * Изолированная браузерная демонстрация и тестовые данные.
 * @module demo/seed-responses.js
 */

/**
 * Создаёт вымышленные решения групп для демонстрационных заявок.
 * @param {Object[]} requests Вымышленные заявки демонстрации.
 * @param {Object[]} groups Каталог доступных учебных групп.
 * @returns {Object[]} Вымышленные решения представителей групп.
 * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
 */
export function makeDemoApprovals(requests, groups) {
  const approvals = [];
  for (const e of requests) for (const groupId of e.groupIds) {
    const decision = e.id === 'e3' ? 'pending' : e.id === 'e1' && groupId === 'g2' ? 'pending' : e.id === 'e1' && groupId === 'g3' ? 'rejected' : 'approved';
    approvals.push({
      id: `${e.id}-${groupId}`,
      requestId: e.id,
      groupId,
      decision,
      decidedBy: decision === 'pending' ? null : groups.find(g => g.id === groupId).curatorId || groups.find(g => g.id === groupId).leaderId
    });
  }
  return approvals;
}
/**
 * Создаёт личные демонстрационные приглашения согласованных групп.
 * @param {Object[]} approvals Вымышленные согласования групп.
 * @param {Object[]} users Профили вымышленных пользователей.
 * @returns {Object[]} Вымышленные личные приглашения.
 * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
 */
export function makeDemoInvitations(approvals, users) {
  const invitations = [];
  for (const a of approvals.filter(a => a.decision === 'approved')) for (const u of users.filter(u => u.groupId === a.groupId)) {
    const response = a.requestId === 'e2' || a.requestId === 'e6' || a.requestId === 'e1' && u.id === 's3' || a.requestId === 'e4' && u.id === 's1' ? 'accepted' : 'pending';
    invitations.push({
      id: `${a.requestId}-${u.id}`,
      requestId: a.requestId,
      userId: u.id,
      groupId: a.groupId,
      response
    });
  }
  return invitations;
}
