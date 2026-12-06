/**
 * Изолированная браузерная демонстрация и тестовые данные.
 * @module demo/seed-people.js
 */

export const DEMO_USERS = [{
  id: 't1',
  name: 'Анна Миронова',
  email: 'mironova@example.test',
  roles: ['teacher', 'curator'],
  groupId: null
}, {
  id: 't2',
  name: 'Денис Орлов',
  email: 'orlov@example.test',
  roles: ['curator'],
  groupId: null
}, {
  id: 's1',
  name: 'Марк Соколов',
  email: 'sokolov@example.test',
  roles: ['student', 'leader'],
  groupId: 'g3'
}, {
  id: 's2',
  name: 'Алиса Белова',
  email: 'belova@example.test',
  roles: ['student'],
  groupId: 'g1'
}, {
  id: 's3',
  name: 'Илья Волков',
  email: 'volkov@example.test',
  roles: ['student'],
  groupId: 'g1'
}, {
  id: 's4',
  name: 'Софья Лебедева',
  email: 'lebedeva@example.test',
  roles: ['student'],
  groupId: 'g2'
}, {
  id: 's5',
  name: 'Егор Ким',
  email: 'kim@example.test',
  roles: ['student'],
  groupId: 'g3'
}, {
  id: 'a1',
  name: 'Алексей Морозов',
  email: 'admin@example.test',
  roles: ['admin'],
  groupId: null
}];
export const DEMO_GROUPS = [{
  id: 'g1',
  name: 'ИВТ-24-1',
  faculty: 'Информационные технологии',
  curatorId: 't1',
  leaderId: 's3'
}, {
  id: 'g2',
  name: 'ПИ-23-1',
  faculty: 'Прикладная информатика',
  curatorId: 't2',
  leaderId: null
}, {
  id: 'g3',
  name: 'ЭК-24-1',
  faculty: 'Экономика и управление',
  curatorId: null,
  leaderId: 's1'
}, {
  id: 'g4',
  name: 'ЮР-25-1',
  faculty: 'Юриспруденция',
  curatorId: null,
  leaderId: null
}];
