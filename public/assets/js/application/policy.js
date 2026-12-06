/**
 * Оркестрация состояния и сценариев приложения.
 * @module application/policy.js
 */
/**
 * Определяет профиль преподавателя без роли, допускающей работу в веб-кабинете.
 * @param {Object} user Профиль пользователя: id, имя, email, роли, active и groupId.
 * @returns {boolean} Профиль содержит teacher и не содержит ни одной роли веб-кабинета.
 * @remarks Это подсказка интерфейса; окончательные полномочия проверяет сервер.
 */
export function isTeacherOnly(user) {
  const roles = Array.isArray(user?.roles) ? user.roles : [];
  return roles.includes('teacher') && !roles.some(role => ['admin', 'curator', 'student', 'leader'].includes(role));
}

/**
 * Определяет видимость кабинета организатора в выбранном профиле приложения.
 * @param {Object} config Публичная конфигурация с portal.mode.
 * @param {Object} user Профиль пользователя: id, имя, email, роли, active и groupId.
 * @returns {boolean} Разрешено показывать создание заявок в интерфейсе; сервер всё равно проверяет права.
 * @remarks Функция не предоставляет права на серверные операции.
 */
export function mayCreateRequest(config, user) {
  const roles = Array.isArray(user?.roles) ? user.roles : [];
  return config.portal?.mode === 'sdo' ? roles.includes('admin') : roles.some(role => ['teacher', 'admin'].includes(role));
}
