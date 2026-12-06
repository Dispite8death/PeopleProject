/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module reports/model.js
 */

export const groupStates = [['pending', 'Ожидают решения'], ['approved', 'Рассылка разрешена'], ['rejected', 'Рассылка отклонена']];
export const studentStates = [['accepted', 'Согласие'], ['reserved', 'В резерве'], ['declined', 'Отказ'], ['pending', 'Ожидают ответа']];
export const requestStates = [['active', 'Действующие'], ['completed', 'Завершённые'], ['cancelled', 'Отменённые']];
/**
 * Выбирает подписи ожидающих ответов с учётом исторического состояния заявки.
 * @param {Array<Array<string>>} states Пары код/подпись для подсчёта и легенды.
 * @param {boolean} active Заявка ещё активна; влияет на подписи ожидающих и исторических ответов.
 * @param {string} label Понятная подпись элемента интерфейса.
 * @returns {Array<Array<string>>} Пары код/подпись с исторической формулировкой ожидания.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const pendingLabels = (states, active, label) => active ? states : states.map(([key, text]) => [key, key === 'pending' ? label : text]);
/**
 * Возвращает подписи решений групп, отделяя незавершённые от исторических.
 * @param {boolean} active Заявка ещё активна; влияет на подписи ожидающих и исторических ответов.
 * @returns {Array<Array<string>>} Пары код/подпись решений группы.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const groupLabels = active => pendingLabels(groupStates, active, 'Без решения');
/**
 * Возвращает подписи ответов студентов, включая отдельный резерв.
 * @param {boolean} active Заявка ещё активна; влияет на подписи ожидающих и исторических ответов.
 * @param {boolean} historicalReserve Показывать сохранённый резерв как историю завершённой заявки.
 * @returns {Array<Array<string>>} Пары код/подпись ответов студента и отдельного резерва.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const studentLabels = (active, historicalReserve = !active) => pendingLabels(studentStates, active, 'Без ответа').map(([key, text]) => [key, historicalReserve && key === 'reserved' ? 'Остались в резерве' : text]);
/**
 * Объясняет, являются ли ожидающие записи текущими либо историческими.
 * @param {boolean} active Заявка ещё активна; влияет на подписи ожидающих и исторических ответов.
 * @returns {string} Примечание об исторических ответах или пустая строка для активной заявки.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const historyNote = active => active ? '' : '<p class="report-note">Заявка закрыта; ответы сохранены для истории.</p>';
/**
 * Переводит роль согласующего в подпись куратора либо старосты.
 * @param {string} role Роль представителя группы: curator либо leader.
 * @returns {string} Подпись роли либо пояснение отсутствия исторических данных.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const roleLabel = role => ({
  curator: 'Куратор',
  leader: 'Староста'
})[role] || 'Роль не зафиксирована';
/**
 * Преобразует счётчик в конечное неотрицательное число без NaN.
 * @param {unknown} value Значение, допустимость которого определяется проверкой функции.
 * @returns {number} Конечное неотрицательное число; при некорректном входе 0.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const number = value => Number.isFinite(Number(value)) ? Math.max(0, Number(value)) : 0;
/**
 * Подсчитывает записи по разрешённым состояниям указанного поля.
 * @param {Object[]} items Элементы текущего списка.
 * @param {string} field Имя свойства записи для подсчёта состояний.
 * @param {Array<Array<string>>} states Пары код/подпись для подсчёта и легенды.
 * @returns {Object} Счётчики по кодам состояний из явно переданного набора.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const countBy = (items, field, states) => Object.fromEntries(states.map(([key]) => [key, items.filter(item => item[field] === key).length]));
/**
 * Форматирует долю в процентах; при нулевом основании возвращает 0.
 * @param {unknown} value Значение, допустимость которого определяется проверкой функции.
 * @param {number} total Общее число записей, относительно которого рассчитывается процент.
 * @returns {string} Русская запись процента с точностью до одного десятичного знака.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const percent = (value, total) => new Intl.NumberFormat('ru-RU', {
  maximumFractionDigits: 1
}).format(total ? number(value) / total * 100 : 0);
/**
 * Находит имя группы в полном отчёте либо каталоге без раскрытия лишних данных.
 * @param {Object} detail Полный серверный отчёт заявки либо карточки профиля.
 * @param {Object[]} groups Каталог доступных учебных групп.
 * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
 * @returns {string} Название группы либо пояснение отсутствия в отчёте и каталоге.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export const groupLabel = (detail, groups, id) => detail.approvals?.find(group => group.groupId === id)?.groupName || groups.find(group => group.id === id)?.name || 'Группа не найдена';
/**
 * Использует полную серверную сводку автора либо вычисляет демонстрационную по доступным заявкам.
 * @param {Object[]} requests Вымышленные заявки демонстрации.
 * @returns {Object} Результат преобразования или представление данных.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function organizerSummary(requests = []) {
  const active = requests.filter(request => request.lifecycle === 'active');
  return {
    active: active.length,
    open: active.filter(request => ['open', 'refill'].includes(request.status)).length,
    awaitingApprovals: active.filter(request => request.status === 'awaiting_approvals').length,
    accepted: active.reduce((total, request) => total + number(request.participantCount), 0),
    reserved: active.reduce((total, request) => total + number(request.reservedCount), 0)
  };
}
/**
 * Использует серверные числа решений и ответов либо демонстрационные полные списки.
 * @param {Object} detail Полный серверный отчёт заявки либо карточки профиля.
 * @returns {Object} Результат преобразования или представление данных.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function reportCounts(detail) {
  const approvals = detail.approvals || [],
    responses = detail.responses || [];
  return {
    groups: detail.summary?.groups || {
      total: approvals.length,
      ...countBy(approvals, 'decision', groupStates)
    },
    students: detail.summary?.students || {
      total: responses.length,
      ...countBy(responses, 'response', studentStates)
    }
  };
}
