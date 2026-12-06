/**
 * Изолированная браузерная демонстрация и тестовые данные.
 * @module demo/seed-requests.js
 */

/**
 * Создаёт фабрику вымышленных мероприятий относительно текущего дня.
 * @param {function(number):string} dateAt Возвращает ISO-дату относительно опорного дня.
 * @returns {Function} Результат преобразования или представление данных.
 * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
 */
export function demoEventFactory(dateAt) {
  return (id, title, type, day, start, end, limit, extra = {}) => ({
    id,
    title,
    type,
    description: 'Приглашаем студентов присоединиться к университетской команде. Познакомимся с задачами, распределим роли и подготовимся вместе. Опыт не требуется — всему научим на месте.',
    location: 'Главный корпус · аудитория 204',
    startsAt: `${dateAt(Number(day))}T${start}:00+11:00`,
    endsAt: `${dateAt(Number(day))}T${end}:00+11:00`,
    limit,
    authorId: 't1',
    lifecycle: 'active',
    audience: 'selected',
    groupIds: ['g1', 'g2', 'g3'],
    needsRefill: false,
    ...extra
  });
}
/**
 * Создаёт вымышленные заявки с разными состояниями для демонстрации.
 * @param {function(number):string} dateAt Возвращает ISO-дату относительно опорного дня.
 * @returns {Array<unknown>} Результат преобразования или представление данных.
 * @remarks Работает только с изолированными вымышленными данными, не обращается к рабочей БД.
 */
export function makeDemoRequests(dateAt) {
  const event = demoEventFactory(dateAt);
  return [event('e1', 'День открытых дверей', 'event', '05', '10:00', '14:00', 12, {
    description: 'Поможем будущим студентам познакомиться с университетом. Встречаем гостей, проводим экскурсии по корпусу и рассказываем о студенческой жизни.',
    location: 'Главный корпус · холл первого этажа'
  }), event('e2', 'Подготовка лаборатории к практикуму', 'help', '07', '14:00', '16:00', 2, {
    groupIds: ['g1'],
    location: 'Корпус Б · лаборатория 312'
  }), event('e3', 'Научный квиз «За пределами учебника»', 'event', '12', '17:00', '19:00', null), event('e4', 'Оцифровка университетского архива', 'help', '09', '12:00', '15:00', 4, {
    needsRefill: true,
    groupIds: ['g1', 'g3'],
    location: 'Научная библиотека'
  }), event('e5', 'Встреча студенческого клуба', 'event', '14', '16:00', '18:00', null, {
    lifecycle: 'cancelled',
    groupIds: ['g1']
  }), event('e6', 'Команда осеннего форума', 'event', '01', '10:00', '13:00', 10, {
    lifecycle: 'completed',
    startsAt: `${dateAt(-16)}T10:00:00+11:00`,
    endsAt: `${dateAt(-16)}T13:00:00+11:00`,
    groupIds: ['g1']
  })];
}
