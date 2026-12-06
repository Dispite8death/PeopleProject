/**
 * Оркестрация состояния и сценариев приложения.
 * @module application/forms/request.js
 */

import { applicationState, application } from "../context.js";
import { openModal, esc, localDateTime, icon } from "../../ui.js";
import { renderRequestGroupPicker } from "../../request-groups-ui.js";
import { roleNames } from "../../domain.js";
import { renderAvailability } from "../../schedule-ui.js";
/**
 * Открывает создание заявки либо изменение её разрешённых полей.
 * @param {Object} e Заявка с временем, набором и разрешёнными действиями.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function requestForm(e) {
  const editing = !!e;
  const start = new Date();
  start.setMinutes(0, 0, 0);
  start.setHours(start.getHours() + 1);
  const end = new Date(start.getTime() + 2 * 60 * 60 * 1000);
  openModal(`<div class="eyebrow">${editing ? 'РЕДАКТИРОВАНИЕ' : 'НОВАЯ ИНИЦИАТИВА'}</div>
<h2 id="dialog-title">${editing ? 'Изменить заявку' : 'Соберём команду'}</h2>
<p class="modal-intro">Расскажите, что планируете и кто может помочь.</p>
<form id="request-form" data-id="${esc(e?.id || '')}">
<div class="form-error" role="alert" tabindex="-1" hidden></div>
<label>Название заявки <span>*</span><input name="title" required maxlength="160" placeholder="Например, день открытых дверей" value="${esc(e?.title || '')}"></label>
<div class="form-columns">
<label>Тип заявки<select name="type" ${editing ? 'disabled' : ''}><option value="event">Мероприятие</option><option value="help" ${e?.type === 'help' ? 'selected' : ''}>Помощь</option></select></label>
<label>Место проведения<input name="location" maxlength="255" placeholder="Корпус, аудитория или адрес" value="${esc(e?.location || '')}"></label></div>
<label>Описание <span>*</span><textarea name="description" rows="4" required maxlength="5000" placeholder="Что предстоит делать? Нужен ли опыт?">${esc(e?.description || '')}</textarea></label>
<div class="form-columns">
<label>Начало · Магадан <span>*</span><input name="startsAt" type="datetime-local" required value="${e ? localDateTime(e.startsAt) : localDateTime(start)}" ${editing ? 'disabled' : ''}></label>
<label>Окончание · Магадан <span>*</span><input name="endsAt" type="datetime-local" required value="${e ? localDateTime(e.endsAt) : localDateTime(end)}" ${editing ? 'disabled' : ''}></label></div>${editing ? '<p class="field-note">После создания время и состав приглашённых групп не меняются.</p>' : ''}<fieldset ${editing ? 'disabled' : ''}><legend>Кого приглашаем</legend>
<div class="audience-options">${[['selected', 'Выбранные группы', 'Выберите группы вручную'], ['all', 'Все группы', 'Только действующие группы · расписание не учитывается'], ['free', 'Свободные по расписанию', applicationState.config.mode === 'demo' ? 'Учебный пример выборки' : 'Только подтверждённое свободное время']].map(([id, title, note]) => `<label class="radio-option"><input type="radio" name="audience" value="${id}" ${(e?.audience || 'selected') === id ? 'checked' : ''}><span><strong>${title}</strong><small>${note}</small></span></label>`).join('')}</div>${renderRequestGroupPicker(applicationState.workspace.groups, e?.groupIds || [])}<div id="schedule-warning" class="notice compact" hidden>${applicationState.config.mode === 'demo' ? '<strong>Демонстрационная выборка</strong><p>Отсутствие данных не означает отсутствие пар.</p><label class="check-option"><input type="checkbox" name="demoSchedule"><span>Показать демонстрационную выборку групп</span></label>' : '<strong>Подбор по расписанию</strong><p>Проверяются обе недели, занятия по датам и срок действия. Неизвестное время не считается свободным.</p><button type="button" class="button secondary" data-action="schedule-availability">Проверить доступность групп</button><div id="schedule-availability-result" aria-live="polite"><p class="field-note">Укажите время и нажмите кнопку проверки.</p></div>'}</div></fieldset>
<label>Лимит участников<input name="limit" type="number" min="1" step="1" placeholder="Без ограничения" value="${e?.limit ?? ''}"><small>Оставьте пустым, если готовы принять всех желающих. Ноль не означает отсутствие лимита.</small></label>
<div class="form-footer"><button class="button secondary" type="button" data-action="close-modal">Отмена</button><button type="submit" class="button primary">${editing ? 'Сохранить изменения' : 'Создать заявку'} ${icon('arrow')}</button></div></form>`);
  updateAudience();
}
/**
 * Переключает ручной выбор групп и предварительный подбор по расписанию.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function updateAudience() {
  const value = document.querySelector('input[name="audience"]:checked')?.value;
  const groups = document.querySelector('#group-picker'),
    warning = document.querySelector('#schedule-warning');
  if (groups) groups.hidden = value !== 'selected';
  if (warning) warning.hidden = value !== 'free';
  if (value === 'free' && applicationState.config.mode === 'http' && !document.querySelector('#request-form')?.dataset.id) void checkRequestAvailability();
}
/**
 * Открывает изолированные настройки демонстрационного браузерного набора.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function demoSettings() {
  openModal(`<div class="eyebrow">ТОЛЬКО ДЛЯ ДЕМОНСТРАЦИИ</div>
<h2 id="dialog-title">Посмотреть с другой стороны</h2>
<p class="modal-intro">Переключатель не является авторизацией. Все данные вымышлены.</p>
<div class="form-error" role="alert" tabindex="-1" hidden></div>
<label>Демонстрационный пользователь<select id="demo-actor">${applicationState.actors.map(u => `<option value="${esc(u.id)}" ${u.id === applicationState.workspace.viewer.id ? 'selected' : ''}>${esc(u.name)} · ${u.roles.map(r => roleNames[r]).join(', ')}</option>`).join('')}</select></label>
<label>Сценарий проверки<select id="demo-scenario"><option value="normal">Обычные данные</option><option value="empty">Пустые списки</option><option value="error">Ошибка загрузки (один раз)</option><option value="last_place">Последнее место заняли (при принятии)</option><option value="conflict">Пересечение по времени (при принятии)</option></select></label>
<div class="form-footer">${application.button('Макет входа', 'login', 'button secondary')}${application.button('Применить', 'apply-demo', 'button primary')}</div><hr>
<p class="field-note">Сброс удаляет только изменения демонстрации в этом браузере.</p>${application.button('Сбросить демонстрационные данные', 'reset-demo', 'text-button danger-quiet')}`);
}
/**
 * Проверяет свободные группы для введённого времени без создания заявки.
 * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
async function checkRequestAvailability() {
  const form = document.querySelector('#request-form'),
    target = form?.querySelector('#schedule-availability-result'),
    control = form?.querySelector('[data-action="schedule-availability"]');
  if (!form || !target || applicationState.config.mode !== 'http' || form.dataset.id) return;
  const start = form.elements.startsAt.value,
    end = form.elements.endsAt.value,
    sequence = ++applicationState.availabilitySequence;
  if (!start || !end || end <= start) {
    target.innerHTML = '<p class="field-note">Укажите начало и окончание; окончание должно быть позже начала.</p>';
    return;
  }
  target.innerHTML = '<p class="field-note" role="status">Проверяем расписание групп…</p>';
  if (control) control.disabled = true;
  try {
    const result = await applicationState.api.getRequestAvailability({
      startsAt: start + ':00+11:00',
      endsAt: end + ':00+11:00'
    });
    if (sequence === applicationState.availabilitySequence && target.isConnected) target.innerHTML = renderAvailability(result);
  } catch (error) {
    if (sequence === applicationState.availabilitySequence && target.isConnected) target.innerHTML = `<p class="schedule-availability-error" role="alert">${esc(error.message || 'Не удалось проверить расписание. Повторите попытку.')}</p>`;
  } finally {
    if (control?.isConnected) control.disabled = false;
  }
}
/**
 * Запрашивает явное подтверждение доменного действия.
 * @param {string} title Заголовок элемента интерфейса.
 * @param {string} text Текст поля либо безопасного уведомления.
 * @param {string} action Допустимое доменное действие либо команда интерфейса.
 * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
 * @param {string} label Понятная подпись элемента интерфейса.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function confirmDialog(title, text, action, id, label = 'Подтвердить') {
  openModal(`<h2 id="dialog-title">${esc(title)}</h2>
<p class="modal-intro">${esc(text)}</p>
<div class="form-error" role="alert" tabindex="-1" hidden></div>
<div class="form-footer">${application.button('Назад', 'close-modal', 'button secondary')}${application.button(label, action, 'button primary', `data-id="${esc(id || '')}"`)}</div>`);
}
Object.assign(application, {
  requestForm,
  updateAudience,
  demoSettings,
  checkRequestAvailability,
  confirmDialog
});
