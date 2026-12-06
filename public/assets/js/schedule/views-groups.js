/**
 * Редактор учебного расписания: отдельная механика.
 * @module schedule/views-groups.js
 */

import { action, messageList, selected, field, WEEKDAYS, checked, labelType } from "./common.js";
import { icon, esc, openModal } from "../ui.js";
import { validateCalendar } from "./validation.js";
import { importCanApply } from "./model.js";
export const scheduleGroupsViews = {
  /**
   * Отрисовывает данные группы.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
   */
  renderGroups() {
    const counts = this.overview.counts || {};
    return `<div class="schedule-summary" aria-label="Состояние расписаний">${[['published', 'Опубликовано'], ['draft', 'Черновиков'], ['missing', 'Без расписания']].map(([key, text]) => `<div><strong>${esc(counts[key] ?? 0)}</strong><span>${text}</span></div>`).join('')}</div>
<section class="panel schedule-selector">
<label>Учебная группа<select data-schedule-field="group" ${this.saving ? 'disabled' : ''}><option value="">Выберите группу</option>${this.groups.map(group => `<option value="${esc(group.id)}"${selected(group.id === this.groupId)}>${esc(group.name)}${group.scheduleStatus === 'published' ? ' · опубликовано' : group.hasSchedule ? ' · черновик' : ' · нет расписания'}${group.status === 'draft' ? ' · группа-черновик' : ''}</option>`).join('')}</select></label>
<div>
<p>Группы создаются отдельно: сначала черновик, затем студенты и староста.</p><button type="button" class="text-button" data-page="groups">Открыть группы ${icon('arrow')}</button></div></section>
   ${this.schedule ? this.renderSchedule() : `<section class="panel schedule-loading">
<h2>${this.groups.length ? 'Выберите группу' : 'Сначала создайте группу'}</h2>
<p>Расписание привязывается к существующей учебной группе.</p><button type="button" class="button secondary" data-page="groups">Перейти к группам</button></section>`}${this.renderImport()}`;
  },
  /**
   * Отрисовывает данные расписания.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
   */
  renderSchedule() {
    const s = this.schedule,
      settings = this.settings,
      alternating = settings.weekMode === 'alternating';
    const periods = [...new Set([...settings.bells.map(row => Number(row.period)), ...s.days.flatMap(day => day.lessons.map(row => Number(row.period)))])].sort((a, b) => a - b);
    return `<form class="panel schedule-editor" data-schedule-form="group" novalidate>
<div class="schedule-section-heading">
<div>
<h2>${esc(s.groupName || this.groups.find(group => group.id === this.groupId)?.name || 'Расписание группы')}</h2>
<p>Версия ${esc(s.revision)} · ${s.exists === false ? 'расписание ещё не сохранено' : s.status === 'published' ? 'опубликовано' : 'черновик'}</p></div>${this.scheduleDirty() ? '<span class="schedule-unsaved" role="status">Есть несохранённые изменения</span>' : ''}</div>

<div class="schedule-fields">
<label>Действует с${field('validFrom', s.validFrom, 'type="date" required')}</label>
<label>Действует по, включительно${field('validTo', s.validTo, 'type="date" required')}</label>
<label>Состояние<select data-schedule-field="status"><option value="draft"${selected(s.status === 'draft')}>Черновик — не участвует в подборе</option><option value="published"${selected(s.status === 'published')}>Опубликовано — для активной группы</option></select></label></div>
   ${this.groups.find(group => group.id === this.groupId)?.status === 'draft' ? '<p class="notice compact">Группа пока черновая. Подбор по этому расписанию начнётся после добавления студентов, назначения старосты и активации группы.</p>' : ''}

<label>Источник расписания${field('source', s.source || '', 'maxlength="500" placeholder="Например: PDF кафедры, страница и дата обновления"')}</label>

<div class="schedule-legend"><span><i class="schedule-legend-known"></i>Известный день: пустая ячейка означает отсутствие пары</span><span><i class="schedule-legend-unknown"></i>Неизвестный день: свободность не подтверждена</span></div>
   ${alternating ? '<p class="field-note">Над пунктиром — числитель, под пунктиром — знаменатель. Пустая половина в известный день означает отсутствие пары этой недели.</p>' : '<p class="field-note">Включён режим без чередования недель. Общая ячейка действует каждую неделю.</p>'}

<p class="schedule-scroll-hint">Таблица прокручивается вбок. Укажите, какие дни действительно проверены.</p>

<div class="schedule-grid-scroll" tabindex="0" role="region" aria-label="Недельное расписание, прокрутка по горизонтали">
<table class="schedule-grid">
<thead>
<tr><th scope="col">Пара</th>${s.days.map(day => `<th scope="col" class="${day.known ? '' : 'schedule-unknown'}"><strong>${WEEKDAYS[day.weekday - 1]}</strong>
<label class="schedule-check"><input type="checkbox" data-schedule-day="${day.weekday}" data-day-field="known"${checked(day.known)}>День известен</label><span class="schedule-day-status">${day.known ? 'Пусто = нет занятия' : 'Нет надёжных данных'}</span>${day.known ? `<div class="schedule-dayoff">${(alternating ? ['numerator', 'denominator'] : ['both']).map(type => `<label class="schedule-check"><input type="checkbox" data-schedule-day="${day.weekday}" data-day-field="off-${type}"${checked(type === 'both' ? day.dayOff.numerator && day.dayOff.denominator : day.dayOff[type])}>${type === 'both' ? 'Выходной' : `Выходной: ${labelType(type).toLowerCase()}`}</label>`).join('')}</div>` : ''}</th>`).join('')}</tr></thead>
<tbody>${periods.map(period => {
      const bell = settings.bells.find(row => Number(row.period) === period);
      return `<tr><th scope="row"><strong>${period}</strong><small>${bell ? `${esc(bell.start)}<br>${esc(bell.end)}` : 'Нет звонка'}</small></th>${s.days.map(day => this.renderCell(day, period, alternating)).join('')}</tr>`;
    }).join('')}</tbody></table></div>

<section class="schedule-dated">
<div class="schedule-section-heading">
<div>
<h3>Занятия и аттестации по датам</h3>
<p>Дополняют недельное расписание и тоже занимают время группы.</p></div>${action('dated-add', icon('plus') + ' Добавить')}</div>${s.datedLessons.length ? s.datedLessons.map((row, index) => this.renderDated(row, index)).join('') : '<p class="field-note">Дополнительных занятий по датам нет.</p>'}</section>

<section class="schedule-review">
<h3>Ручная проверка</h3>
<label>Замечания, по одному на строку<textarea data-schedule-field="reviewNotes" rows="3" placeholder="Неоднозначности источника или что ещё нужно проверить">${esc(s.reviewNotes.join('\n'))}</textarea></label>
<label class="schedule-check"><input type="checkbox" data-schedule-field="reviewConfirmed"${checked(s.reviewConfirmed)}>Сверено с источником: названия группы, дни, обе недели и срок действия проверены</label>
<p class="field-note">При наличии замечаний публикация требует подтверждения. Любое изменение содержимого снимает это подтверждение.</p></section>

<div class="schedule-savebar">
<p>Черновик сохраняет работу, но не подтверждает свободное время студентов.</p>
<div>${action('group-reset', 'Отменить правки', !this.scheduleDirty() ? 'disabled' : '')}<button type="submit" class="button primary" ${this.saving ? 'disabled' : ''}>${this.saving ? 'Сохраняем…' : 'Сохранить расписание'}</button></div></div></form>`;
  },
  /**
   * Отрисовывает данные ячейки расписания.
   * @param {Object} day День расписания с известностью и половинами недели.
   * @param {number|string} period Номер учебной пары.
   * @param {boolean} alternating Включено ли чередование числителя и знаменателя.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
   */
  renderCell(day, period, alternating) {
    const cell = day.lessons.find(row => Number(row.period) === period) || {
      period,
      split: false,
      subject: ''
    };
    const attrs = `data-weekday="${day.weekday}" data-period="${period}"`;
    return `<td class="${day.known ? '' : 'schedule-unknown'}">
<div class="schedule-cell"><span class="schedule-cell-context">${WEEKDAYS[day.weekday - 1]}, пара ${period}</span>${cell.split ? `<div class="schedule-halves">${['numerator', 'denominator'].map(type => `<label><span>${labelType(type)}</span><textarea data-schedule-cell="${type}" ${attrs} rows="3" maxlength="500" ${!day.known ? 'disabled' : ''} aria-label="${WEEKDAYS[day.weekday - 1]}, пара ${period}, ${labelType(type).toLowerCase()}" placeholder="Нет пары">${esc(cell[type])}</textarea></label>`).join('')}</div>` : `<label class="schedule-common"><span class="sr-only">${WEEKDAYS[day.weekday - 1]}, пара ${period}</span><textarea data-schedule-cell="subject" ${attrs} rows="4" maxlength="500" ${!day.known ? 'disabled' : ''} placeholder="${day.known ? 'Нет пары' : 'День не проверен'}">${esc(cell.subject)}</textarea></label>`}<button type="button" class="schedule-split-button" data-schedule-action="cell-split" ${attrs} ${!day.known || !alternating && !cell.split ? 'disabled' : ''}>${cell.split ? 'Объединить ячейку' : 'Разделить: числ. / знам.'}</button></div></td>`;
  },
  /**
   * Формирует строку отдельного занятия по дате с выбором пары или интервала.
   * @param {Object} row Текущая запись отчёта либо занятие по конкретной дате.
   * @param {number} index Индекс строки в текущем массиве, начиная с нуля.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
   */
  renderDated(row, index) {
    const periodMode = row.period !== undefined && row.period !== null && row.period !== '';
    /**
     * Формирует поле даты, предмета либо времени строки занятия с экранированием.
     * @param {string} key Имя разрешённого свойства состояния.
     * @param {unknown} value Значение, допустимость которого определяется проверкой функции.
     * @param {string} type Вид заявки либо документа из разрешённого набора.
     * @param {string} extra Дополнительные атрибуты собственного шаблона; не принимать сырой пользовательский HTML.
     * @returns {string} Готовая строка либо разметка собственного шаблона.
     * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
     */
    const input = (key, value, type = 'text', extra = '') => `<input data-schedule-dated="${index}" data-dated-field="${key}" value="${esc(value)}" type="${type}" ${extra}>`;
    return `<div class="schedule-dated-row">
<label>Дата${input('date', row.date, 'date')}</label>
<label>Время<select data-schedule-dated="${index}" data-dated-field="mode"><option value="period"${selected(periodMode)}>По номеру пары</option><option value="time"${selected(!periodMode)}>Своё время</option></select></label>${periodMode ? `<label>Пара<select data-schedule-dated="${index}" data-dated-field="period"><option value="">Выберите пару</option>${this.settings.bells.map(bell => `<option value="${bell.period}"${selected(Number(row.period) === Number(bell.period))}>${bell.period} · ${esc(bell.start)}–${esc(bell.end)}</option>`).join('')}</select></label>` : `<label>Начало${input('startTime', row.startTime, 'time')}</label>
<label>Окончание${input('endTime', row.endTime, 'time')}</label>`}<label class="schedule-dated-subject">Предмет / аттестация${input('subject', row.subject, 'text', 'maxlength="500"')}</label>${action('dated-remove', 'Удалить', `data-index="${index}" aria-label="Удалить занятие по дате ${index + 1}"`)}</div>`;
  },
  /**
   * Предлагает явно выбрать сохраняемый текст при разных половинах пары.
   * @param {Object} cell Ячейка пары: period и subject либо split с numerator/denominator.
   * @param {number|string} weekday Номер дня недели от 1 до 7.
   * @param {number|string} period Номер учебной пары.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
   */
  mergePrompt(cell, weekday, period) {
    const attr = `data-weekday="${weekday}" data-period="${period}"`;
    openModal(`<h2 id="dialog-title">Как объединить половины?</h2>
<p>${WEEKDAYS[Number(weekday) - 1]}, пара ${esc(period)}. Половины отличаются: выберите, какое содержимое действует каждую неделю. Скрытого удаления данных не будет.</p>
<div class="schedule-merge-options">${['numerator', 'denominator'].map(type => `<div><strong>${labelType(type)}</strong>
<p>${esc(cell[type] || 'Нет пары')}</p>${action('merge-cell', `Оставить ${labelType(type).toLowerCase()}`, `${attr} data-choice="${type}"`)}</div>`).join('')}</div>
<label>Или введите общий текст<textarea id="schedule-common-text" rows="3" maxlength="500"></textarea></label>
<div class="form-footer">${action('stay', 'Отмена')}${action('merge-cell', 'Использовать общий текст', `${attr} data-choice="common"`, true)}</div>`);
  }
};
