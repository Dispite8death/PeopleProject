/**
 * Представление раздела кабинета.
 * @module application/pages/admin.js
 */
import { isTeacherOnly } from '../policy.js';
import { applicationState, application } from "../context.js";
import { esc, badge, icon, emptyState, openModal, date } from "../../ui.js";
import { roleNames } from "../../domain.js";
import { createAccessUrl } from "../../account-access.js";
/**
 * Показывает справочник пользователей либо учебных групп.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function adminPage() {
  const users = applicationState.page === 'users';
  const list = (users ? applicationState.workspace.users : applicationState.workspace.groups).filter(x => `${x.name} ${x.email || ''}`.toLowerCase().includes(applicationState.search.toLowerCase()));
  /**
   * Формирует строку профиля с ролями, группой, состоянием каталога и доступом.
   * @param {Object} u Профиль пользователя из рабочего пространства.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
   */
  const userRow = u => `<tr><td><strong>${esc(u.name)}</strong><small>${esc(u.email)}</small></td><td>${u.groupId ? esc(application.nameOfGroup(u.groupId)) : '—'}</td><td>
<div class="role-chips">${u.roles.map(r => `<span class="group-chip">${roleNames[r]}</span>`).join('')}</div></td><td>${badge(u.directoryEnabled === false ? 'rejected' : u.active === false ? 'pending' : 'approved', u.directoryEnabled === false ? 'Отключён вузом' : u.active === false ? 'Ожидает активации' : 'Активна')}</td><td>
<div class="account-actions">${application.button('Изменить', 'edit-user', 'text-button', `data-id="${esc(u.id)}"`)}${renderAccountAccess(u)}</div></td></tr>`;
  /**
   * Формирует строку группы с ответственными, статусом и кнопкой изменения.
   * @param {Object} g Учебная группа из каталога.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
   */
  const groupRow = g => `<tr><td><strong>${esc(g.name)}</strong><small>${esc(g.faculty)}</small></td><td>${badge(g.status === 'draft' ? 'pending' : 'approved', g.status === 'draft' ? 'Черновик' : 'Действующая')}</td><td>${esc(applicationState.workspace.users.find(u => u.id === g.curatorId)?.name || 'Не назначен')}</td><td>${esc(applicationState.workspace.users.find(u => u.id === g.leaderId)?.name || 'Не назначен')}</td><td>${g.status === 'draft' ? 'Сначала назначьте старосту' : badge('approved', g.curatorId ? 'Куратор' : 'Староста')}</td><td>${application.button('Изменить', 'edit-group', 'text-button', `data-id="${esc(g.id)}"`)}</td></tr>`;
  return `${application.pageHeader('АДМИНИСТРИРОВАНИЕ', users ? 'Пользователи' : 'Учебные группы', users ? 'Участники платформы, их роли и связи с группами.' : 'Действующие группы имеют старосту. Новая группа остаётся черновиком до его назначения.', application.button(icon('plus') + (users ? ' Добавить пользователя' : ' Добавить группу'), users ? 'new-user' : 'new-group', 'button primary'))}<section class="panel">
<div class="panel-heading">
<label class="search-field">${icon('search')}<input id="admin-search" placeholder="${users ? 'Имя или email' : 'Название группы'}" value="${esc(applicationState.search)}" aria-label="Поиск"></label></div>
<div class="table-scroll">
<table>
<thead>
<tr>${users ? '<th>Пользователь</th><th>Группа</th><th>Роли</th><th>Учётная запись</th>' : '<th>Группа</th><th>Состояние</th><th>Куратор</th><th>Староста</th><th>Ответственный за приглашения</th>'}<th><span class="sr-only">Действия</span></th></tr></thead>
<tbody>${list.map(users ? userRow : groupRow).join('')}</tbody></table>${!list.length ? emptyState('Ничего не найдено', 'Измените поиск или добавьте запись.') : ''}</div></section>`;
}
/**
 * Объясняет срок и последствия выдачи одноразовой ссылки владельцу учётки.
 * @param {Object} user Профиль пользователя: id, имя, email, роли, active и groupId.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function issueAccessPrompt(user) {
  if (!user) return;
  openModal(`<h2 id="dialog-title">${user.active === false ? 'Выдать доступ' : 'Восстановить доступ'}</h2>
<div class="form-error" role="alert" tabindex="-1" hidden></div>
<p class="modal-intro"><strong>${esc(user.name)}</strong><br>${esc(user.email)}</p>
<p>Создайте одноразовую ссылку и лично передайте её владельцу учётной записи. По ней пользователь сам установит пароль.</p>
<p class="field-note">Ссылка действует ${user.active === false ? '24 часа' : 'один час'}. Новый выпуск отменит предыдущую ссылку.${user.active === false ? ' Учётная запись активируется после установки пароля.' : ' Текущий пароль продолжит работать до установки нового; после этого прежние сеансы завершатся.'}</p>
<div class="form-footer">${application.button('Отмена', 'close-modal', 'button secondary')}${application.button('Создать ссылку', 'confirm-issue-access', 'button primary', `data-id="${esc(user.id)}"`)}</div>`);
}
/**
 * Показывает выданную ссылку один раз, не сохраняя её в постоянное хранилище.
 * @param {Object} user Профиль пользователя: id, имя, email, роли, active и groupId.
 * @param {Object} result Ответ операции API с текущими данными.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function showAccessLink(user, result) {
  applicationState.issuedAccess = createAccessUrl(location.href, result.token);
  openModal(`<h2 id="dialog-title">Ссылка для ${result.purpose === 'activation' ? 'первого входа' : 'восстановления доступа'}</h2>
<p class="modal-intro">${esc(user.name)}<br>${esc(user.email)}</p>
<label>Одноразовая ссылка<textarea class="access-link" readonly rows="4" spellcheck="false" autocomplete="off">${esc(applicationState.issuedAccess)}</textarea></label>
<p class="field-note">Действует до ${esc(date(result.expiresAt, {
    hour: '2-digit',
    minute: '2-digit'
  }))}. Скопируйте и передайте лично владельцу. Не публикуйте ссылку в общих чатах.</p>
<p class="field-note">После закрытия этого окна ссылка больше не показывается. Если потеряете её, создайте новую.</p>
<div class="form-footer">${application.button('Готово', 'close-modal', 'button secondary')}${application.button('Скопировать ссылку', 'copy-access-link', 'button primary')}</div>`);
}
/**
 * Открывает создание или изменение пользователя с явными ролями и группой.
 * @param {Object} u Профиль пользователя из рабочего пространства.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function userForm(u) {
  const accountNote = applicationState.config.portal?.mode === 'sdo' && isTeacherOnly(u) ? 'Этот преподаватель подаёт заявки через 1С. Для профиля внешнего автора локальный пароль не требуется.' : applicationState.config.mode === 'demo' ? 'Демо: пользователи доступны сразу, вход и пароли не создаются.' : u?.active === false ? 'Учётная запись ожидает активации. В списке пользователей нажмите «Выдать доступ» и передайте владельцу одноразовую ссылку.' : 'После создания пользователя вы сможете выдать ссылку для установки пароля и первого входа.';
  openModal(`<h2 id="dialog-title">${u ? 'Изменить пользователя' : 'Новый пользователь'}</h2>
<form id="user-form" data-id="${esc(u?.id || '')}">
<div class="form-error" role="alert" tabindex="-1" hidden></div>
<label>Имя<input name="name" required maxlength="120" value="${esc(u?.name || '')}"></label>
<label>Email<input name="email" type="email" required maxlength="254" value="${esc(u?.email || '')}" placeholder="name@example.test"></label>
<label>Учебная группа<select name="groupId"><option value="">Без группы</option>${applicationState.workspace.groups.map(g => `<option value="${esc(g.id)}" ${u?.groupId === g.id ? 'selected' : ''}>${esc(g.name)}${g.status === 'draft' ? ' · черновик' : ''}</option>`).join('')}</select></label>
<fieldset><legend>Роли пользователя</legend>
<div class="group-options">${Object.entries(roleNames).map(([id, label]) => `<label class="check-option"><input type="checkbox" name="roles" value="${id}" ${u?.roles.includes(id) ? 'checked' : ''}>${label}</label>`).join('')}</div></fieldset>
<p class="field-note">Студенту нужна группа. Староста также имеет роль студента; студент не совмещает роли преподавателя и куратора. Перед снятием роли назначенного ответственного измените назначение в группе.</p>${applicationState.config.portal?.mode === 'sdo' ? '<p class="field-note">Профиль только с ролью «Преподаватель» используется как автор заявок из 1С; локальный вход и пароль ему не нужны. Отметка «Отключён вузом» поступает из синхронизации каталога и вручную здесь не переключается.</p>' : ''}${!u || u.active === false ? `<p class="field-note">${accountNote}</p>` : ''}<div class="form-footer"><button type="button" class="button secondary" data-action="close-modal">Отмена</button><button type="submit" class="button primary">Сохранить</button></div></form>`);
}
/**
 * Открывает изменение группы с обязательным назначением старосты для активации.
 * @param {Object} g Учебная группа из каталога.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function groupForm(g) {
  const active = g?.status === 'active';
  const curators = applicationState.workspace.users.filter(u => u.active !== false && u.roles.includes('curator'));
  const leaders = applicationState.workspace.users.filter(u => u.active !== false && u.roles.includes('leader') && u.roles.includes('student') && u.groupId === g?.id);
  openModal(`<h2 id="dialog-title">${g ? 'Изменить группу' : 'Новая группа'}</h2>
<form id="group-form" data-id="${esc(g?.id || '')}">
<div class="form-error" role="alert" tabindex="-1" hidden></div>
<label>Название группы<input name="name" required maxlength="60" value="${esc(g?.name || '')}"></label>
<label>Направление / факультет<input name="faculty" maxlength="160" value="${esc(g?.faculty || '')}"></label>
<label>Куратор<select name="curatorId"><option value="">Без куратора</option>${curators.map(u => `<option value="${esc(u.id)}" ${g?.curatorId === u.id ? 'selected' : ''}>${esc(u.name)}</option>`).join('')}</select></label>
<label>Староста<select name="leaderId" ${active ? 'required' : ''} ${!g ? 'disabled' : ''}><option value="">${active ? 'Выберите замену' : 'Не назначен'}</option>${leaders.map(u => `<option value="${esc(u.id)}" ${g?.leaderId === u.id ? 'selected' : ''}>${esc(u.name)}</option>`).join('')}</select></label>
<p class="field-note">${!g ? 'Сначала создайте черновик группы. Затем добавьте в неё студента с ролью старосты, активируйте его учётку и назначьте здесь.' : active ? 'У действующей группы староста обязателен: назначение можно только заменить.' : 'Группа станет действующей после назначения активного студента этой группы с ролями «Студент» и «Староста».'} Куратор необязателен. При наличии куратора согласует он, иначе староста.</p>
<div class="form-footer"><button type="button" class="button secondary" data-action="close-modal">Отмена</button><button type="submit" class="button primary">${!g ? 'Создать черновик' : 'Сохранить'}</button></div></form>`);
}
Object.assign(application, {
  adminPage,
  issueAccessPrompt,
  showAccessLink,
  userForm,
  groupForm
});

/**
 * Показывает выдачу ссылки только профилям с веб-кабинетом.
 * @param {Object} user Профиль пользователя: id, имя, email, роли, active и groupId.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Пароль и ссылку функция не создаёт; запрос выполняется после подтверждения.
 */
function renderAccountAccess(user) {
  if (applicationState.config.mode !== 'http') return '';
  if (applicationState.config.portal?.mode === 'sdo' && isTeacherOnly(user)) {
    return '<span class="field-note">Заявки через 1С</span>';
  }
  return application.button(user.active === false ? 'Выдать доступ' : 'Восстановить доступ', 'issue-access', 'text-button', `data-id="${esc(user.id)}"`);
}
