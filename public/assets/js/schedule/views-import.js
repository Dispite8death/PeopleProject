/**
 * Редактор учебного расписания: отдельная механика.
 * @module schedule/views-import.js
 */

import { action, messageList, selected, field, WEEKDAYS, checked, labelType } from "./common.js";
import { icon, esc, openModal } from "../ui.js";
import { validateCalendar } from "./validation.js";
import { importCanApply } from "./model.js";
export const scheduleImportViews = {
  /**
   * Формирует загрузку JSON, сроки, правила отсутствующих групп и применение проверенного плана.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
   */
  renderImport() {
    const state = this.importState,
      preview = state.preview;
    return `<section class="panel schedule-import"><details ${state.text || preview ? 'open' : ''}><summary>Импорт расписаний из JSON</summary>
<p>Можно загрузить согласованный формат экспорта или исходные JSON расписаний СВГУ. Сначала проверьте план импорта; сохранение выполняется отдельной кнопкой.</p>
<label>Файл JSON<input type="file" data-schedule-import-file accept=".json,application/json" ${this.saving ? 'disabled' : ''}></label>
<label>Или содержимое JSON<textarea data-schedule-import="text" rows="5" spellcheck="false" placeholder='{"schemaVersion":1,…}'>${esc(state.text)}</textarea></label>${state.filename ? `<p class="field-note">Файл: ${esc(state.filename)}</p>` : ''}<div class="schedule-fields">
<label>Действует с${field('import-validFrom', state.validFrom, 'type="date"')}</label>
<label>Действует по, включительно${field('import-validTo', state.validTo, 'type="date"')}</label>
<label>Если группа не найдена<select data-schedule-import="missingGroups"><option value="error"${selected(state.missingGroups === 'error')}>Остановить импорт и показать ошибки</option><option value="skip"${selected(state.missingGroups === 'skip')}>Пропустить отсутствующие группы</option><option value="createDrafts"${selected(state.missingGroups === 'createDrafts')}>Создать группы-черновики</option></select></label></div>
<label class="schedule-check"><input type="checkbox" data-schedule-import="replaceExisting"${checked(state.replaceExisting)}>Разрешить замену уже сохранённых расписаний</label>
<label class="schedule-check"><input type="checkbox" data-schedule-import="importSettings"${checked(state.importSettings)}>Применить также звонки и календарь недель из файла экспорта</label>
<p class="field-note">Обычно глобальные настройки сохраняются. Включайте их импорт только для согласованного файла экспорта. Группы-черновики не активируются автоматически: позднее добавьте студентов и старосту. Подозрительные названия сопоставьте с группами явно.</p>
<div class="schedule-import-actions">${action('import-preview', 'Проверить импорт', !state.text.trim() || this.saving ? 'disabled' : '', true)}${action('import-clear', 'Очистить')}</div>${preview ? this.renderPreview(preview) : ''}</details></section>`;
  },
  /**
   * Показывает план импорта, сопоставления групп и изменения без автоматического применения.
   * @param {Object} preview Серверный план импорта с ошибками, изменениями и сопоставлениями.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
   */
  renderPreview(preview) {
    const labels = {
      total: 'Всего',
      matched: 'Сопоставлено',
      missing: 'Нет группы',
      createDrafts: 'Новых черновиков',
      replace: 'Замен',
      skip: 'Пропущено',
      reviewRequired: 'Нужна проверка'
    };
    const actions = {
      createDraft: 'Группа-черновик',
      create: 'Новое расписание',
      replace: 'Замена',
      skip: 'Пропуск',
      blocked: 'Требует исправления'
    };
    return `<div class="schedule-preview">
<h3>План импорта</h3>${this.importState.fingerprint === null ? '<p class="schedule-stale" role="status">Параметры изменены. Проверьте план заново перед применением.</p>' : ''}<div class="schedule-preview-counts">${Object.entries(labels).map(([key, label]) => `<span>${label}: <strong>${esc(preview.summary?.[key] ?? 0)}</strong></span>`).join('')}</div>${this.renderIssues(preview.issues || [])}<div class="schedule-import-items">${(preview.items || []).map((item, index) => `<article>
<div>
<h4>${esc(item.sourceName)}</h4>
<p>${esc(actions[item.action] || item.action)}${item.requiresReview ? ' · только после ручной проверки' : ''}</p></div>
<label>Соответствие группе<select data-schedule-mapping="${index}"><option value="">По исходному названию</option>${this.groups.map(group => `<option value="${esc(group.id)}"${selected((this.importState.mappings[item.sourceName] || item.groupId) === group.id)}>${esc(group.name)}</option>`).join('')}</select></label>${this.renderIssues(item.issues || [])}</article>`).join('')}</div>
<p class="field-note">После изменения сопоставлений нажмите «Проверить импорт» заново. Публикация с непроверенными данными запрещена.</p>${action('import-apply', this.saving ? 'Применяем…' : 'Применить этот план', !importCanApply(preview, this.importFingerprint(), this.importState.fingerprint) || this.saving ? 'disabled' : '', true)}</div>`;
  },
  /**
   * Выводит ошибки и предупреждения предварительной проверки импорта.
   * @param {Object[]} issues Ошибки или предупреждения с безопасными текстовыми пояснениями.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
   */
  renderIssues(issues) {
    return issues.length ? `<ul class="schedule-issues">${issues.map(issue => `<li class="${issue.severity === 'error' ? 'error' : 'warning'}"><strong>${issue.severity === 'error' ? 'Ошибка' : 'Проверить'}${issue.group ? ` · ${esc(issue.group)}` : ''}:</strong> ${esc(issue.message)}${issue.path ? ` <small>(${esc(issue.path)})</small>` : ''}</li>`).join('')}</ul>` : '';
  }
};
