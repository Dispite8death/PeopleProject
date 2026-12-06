/**
 * Оркестрация состояния и сценариев приложения.
 * @module application/forms/submit.js
 */
import { isTeacherOnly } from '../policy.js';
import { applicationState as state, application as app } from '../context.js';
import { closeModal, toast } from '../../ui.js';
const formCommands = {
  'feedback-form': submitFeedback,
  'max-link-form': submitMaxLink,
  'request-form': submitRequest,
  'user-form': submitUser,
  'group-form': submitGroup
};
/**
 * Обрабатывает отправку формы своего раздела.
 * @param {Event} event Событие DOM; стандартное действие может быть отменено.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function handleSubmit(event) {
  const managers = [state.scheduleManager, state.emailQueueManager, state.participationProfiles];
  if (managers.some(manager => manager.handleSubmit(event))) return;
  event.preventDefault();
  const form = event.target;
  const submit = form.querySelector('[type="submit"]');
  if (form.id === 'analytics-filter-form') {
    const filters = Object.fromEntries(new FormData(form));
    app.run(() => app.loadAnalytics({
      ...filters,
      page: 1
    }), submit);
    return;
  }
  if (form.id === 'access-form') {
    void app.submitAccess(form);
    return;
  }
  if (form.id === 'login-form') {
    handleLoginForm(form);
    return;
  }
  const command = Object.hasOwn(formCommands, form.id) ? formCommands[form.id] : null;
  if (command) app.run(() => command(form, new FormData(form)), submit);
}
/**
 * Проверяет имя формы и передаёт логин с паролем обработчику входа.
 * @param {HTMLFormElement} form Форма, значения которой читаются через FormData.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
function handleLoginForm(form) {
  if (state.config.mode === 'http') {
    void app.submitLogin(form);
    return;
  }
  form.reset();
  toast('Это макет. Для просмотра кабинетов используйте переключатель демонстрационных пользователей.');
  closeModal();
}
/**
 * Отправляет данные отзывов.
 * @param {HTMLFormElement} form Форма, значения которой читаются через FormData.
 * @param {FormData} values Текущие значения отправленной формы.
 * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
async function submitFeedback(form, values) {
  await state.api.submitFeedback({
    kind: values.get('kind'),
    rating: values.get('rating') === '' ? null : Number(values.get('rating')),
    message: values.get('message'),
    context: values.get('context')
  });
  closeModal();
  toast('Спасибо! Ваш отзыв сохранён и доступен администратору.');
}
/**
 * Отправляет данные MAX.
 * @param {HTMLFormElement} form Форма, значения которой читаются через FormData.
 * @param {FormData} values Текущие значения отправленной формы.
 * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
async function submitMaxLink(form, values) {
  state.maxCode = await state.api.createMaxCode(values.has('consent'));
  closeModal();
  state.page = 'profile';
  app.paint();
}
/**
 * Отправляет данные заявки.
 * @param {HTMLFormElement} form Форма, значения которой читаются через FormData.
 * @param {FormData} values Текущие значения отправленной формы.
 * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
async function submitRequest(form, values) {
  const id = form.dataset.id;
  const changes = {
    title: values.get('title'),
    description: values.get('description'),
    location: values.get('location'),
    limit: values.get('limit') === '' ? null : Number(values.get('limit'))
  };
  const result = id ? await state.api.updateRequest(id, changes) : await state.api.createRequest({
    ...changes,
    type: values.get('type'),
    startsAt: values.get('startsAt') + ':00+11:00',
    endsAt: values.get('endsAt') + ':00+11:00',
    audience: values.get('audience'),
    groupIds: values.getAll('groupIds'),
    demoSchedule: values.has('demoSchedule')
  });
  closeModal();
  state.workspace = await state.api.getWorkspace();
  await app.loadDetail(result.id);
  toast(id ? 'Изменения сохранены' : 'Заявка создана и ожидает согласований');
}
/**
 * Отправляет данные пользователя.
 * @param {HTMLFormElement} form Форма, значения которой читаются через FormData.
 * @param {FormData} values Текущие значения отправленной формы.
 * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
async function submitUser(form, values) {
  const id = form.dataset.id;
  const saved = await state.api.saveUser({
    id: id || undefined,
    name: values.get('name'),
    email: values.get('email'),
    groupId: values.get('groupId') || null,
    roles: values.getAll('roles')
  });
  if (state.config.mode === 'demo') state.actors = await state.api.getDemoActors();
  closeModal();
  await app.reload();
  toast('Пользователь сохранён');
  if (!id && state.config.mode === 'http' && !(state.config.portal?.mode === 'sdo' && isTeacherOnly(saved))) app.issueAccessPrompt(saved);
}
/**
 * Отправляет данные группы.
 * @param {HTMLFormElement} form Форма, значения которой читаются через FormData.
 * @param {FormData} values Текущие значения отправленной формы.
 * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
async function submitGroup(form, values) {
  const id = form.dataset.id;
  await state.api.saveGroup({
    id: id || undefined,
    name: values.get('name'),
    faculty: values.get('faculty'),
    curatorId: values.get('curatorId') || null,
    leaderId: values.get('leaderId') || null
  });
  closeModal();
  await app.reload();
  toast(id ? 'Группа сохранена' : 'Черновик группы создан. Добавьте студентов и назначьте старосту.');
}
