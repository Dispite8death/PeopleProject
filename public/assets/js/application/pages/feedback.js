/**
 * Представление раздела кабинета.
 * @module application/pages/feedback.js
 */

import { applicationState, application } from "../context.js";
import { openModal, esc, date, emptyState } from "../../ui.js";
/**
 * Открывает форму настоящего отзыва без включения секретов в сообщение.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function feedbackForm() {
  openModal(`<h2 id="dialog-title">Оставить отзыв</h2>
<form id="feedback-form">
<div class="form-error" role="alert" tabindex="-1" hidden></div>
<label>Тип сообщения<select name="kind"><option value="review">Отзыв</option><option value="issue">Ошибка</option><option value="suggestion">Предложение</option></select></label>
<label>Раздел<select name="context"><option value="general">Платформа в целом</option><option value="requests">Заявки</option><option value="approvals">Согласования</option><option value="invitations">Приглашения и участие</option><option value="profile">Профиль и уведомления</option><option value="admin">Администрирование</option></select></label>
<label>Оценка удобства<select name="rating"><option value="">Без оценки</option>${[1, 2, 3, 4, 5].map(n => `<option value="${n}">${n} из 5</option>`).join('')}</select></label>
<label>Что получилось и что можно улучшить<textarea name="message" required minlength="10" maxlength="2000" rows="6" placeholder="Какую задачу выполняли? Что произошло? Какого результата ожидали?"></textarea></label>
<p class="field-note">От 10 до 2000 символов. Не указывайте пароли, коды привязки и другие секретные данные. Администратор увидит отзыв вместе с вашим именем.</p>
<div class="form-footer"><button type="button" class="button secondary" data-action="close-modal">Отмена</button><button type="submit" class="button primary">Отправить отзыв</button></div></form>`);
}
/**
 * Показывает последние отзывы, доступные администратору.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function feedbackPage() {
  const contexts = {
    general: 'Платформа',
    requests: 'Заявки',
    approvals: 'Согласования',
    invitations: 'Участие',
    profile: 'Профиль',
    admin: 'Администрирование'
  };
  return `${application.pageHeader('ПОЛЬЗОВАТЕЛЬСКОЕ ТЕСТИРОВАНИЕ', 'Отзывы участников', 'Последние 100 сообщений пользователей. Только фактически отправленные отзывы.', application.button('Обновить', 'feedback-refresh', 'button secondary'))}<section class="panel notification-list">${applicationState.feedbackItems.length ? applicationState.feedbackItems.map(item => `<article>
<div>
<h3>${esc(applicationState.feedbackKinds[item.kind] || item.kind)} · ${esc(item.name)}</h3>
<p class="field-note">${esc(date(item.createdAt, {
    year: 'numeric'
  }))} · ${esc(contexts[item.context] || item.context || 'Без раздела')}${item.rating === null ? '' : ` · ${esc(item.rating)} из 5`}</p>
<p class="preserve-lines">${esc(item.message)}</p></div></article>`).join('') : emptyState('Отзывов пока нет', 'Пользователи могут отправить отзыв в разделе «Как это работает».')}</section>`;
}
/**
 * Загружает отзывы через API и открывает их административный раздел.
 * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
async function loadFeedback() {
  applicationState.feedbackItems = await applicationState.api.getFeedback();
  applicationState.page = 'feedback';
  application.paint();
}
/**
 * Объясняет цепочку заявки, согласования, участия и резерва.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function helpPage() {
  return `${application.pageHeader('О ПЛАТФОРМЕ', 'Дела, которые объединяют', 'От идеи преподавателя — к команде студентов.')}<section class="panel prose help-content">
<ol class="steps"><li><span>01</span>
<div>
<h2>${applicationState.config.portal?.mode === 'sdo' ? 'Преподаватель создаёт заявку в 1С' : 'Преподаватель создаёт заявку'}</h2>
<p>Описывает задачу, время, аудиторию и при необходимости число мест.</p></div></li><li><span>02</span>
<div>
<h2>Представитель разрешает рассылку</h2>
<p>Решает куратор. Только при его отсутствии — староста группы.</p></div></li><li><span>03</span>
<div>
<h2>Студент отвечает самостоятельно</h2>
<p>До начала мероприятия принимает приглашение, встаёт в резерв при заполненном лимите или отменяет своё участие. Запасной участник может выйти из очереди только до начала. После начала запись и отмена участия закрыты; от ещё не принятого приглашения можно отказаться до окончания.</p></div></li><li><span>04</span>
<div>
<h2>Автор видит собранную команду</h2>
<p>Согласования групп и ответы студентов показаны отдельно.</p></div></li></ol>
<div class="notice soft">${applicationState.workspace.schedule?.connected ? 'Свободное время проверяется по опубликованному расписанию с действующим сроком. Неизвестные дни исключаются из подбора.' : 'Для подбора по свободному времени администратор должен опубликовать расписания групп. Отсутствие данных не означает, что у студентов нет пар.'}</div><hr>
<h2>Помогите улучшить платформу</h2>
<p>Расскажите, что удалось сделать, где возникла трудность и что стоит изменить. Отзыв увидит администратор.</p>${applicationState.config.mode === 'demo' ? '<p class="field-note">В демонстрационном режиме отзывы не сохраняются. Откройте серверную версию, чтобы оставить настоящий отзыв.</p><button class="button secondary" disabled>Оставить отзыв</button>' : application.button('Оставить отзыв', 'feedback-open', 'button primary')}</section>`;
}
Object.assign(application, {
  feedbackForm,
  feedbackPage,
  loadFeedback,
  helpPage
});
