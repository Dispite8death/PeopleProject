/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module participation/rendering.js
 */

import { action, plural, count } from "./common.js";
import { icon, esc, initials } from "../ui.js";
import { renderParticipationCard, renderParticipationCounts, renderParticipationDecisions, renderParticipationEvent } from "./views.js";
export const participationRenderingMethods = {
  /**
   * Выбирает состояние загрузки, ошибки, списка либо карточки профиля.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
   */
  render() {
    const inDetail = Boolean(this.detailId),
      kind = inDetail ? this.detailKind : this.filters.kind;
    const heading = `<div class="page-heading">
<div>
<div class="eyebrow">ОТЧЁТЫ ОБ УЧАСТИИ</div>
<h1>Профили студентов и групп</h1>
<p>История решений по завершённым мероприятиям. Действующие и отменённые заявки не участвуют в расчёте.</p></div>
<div class="heading-actions">${action('refresh', 'Обновить', this.loading ? 'disabled' : '')}</div></div>`;
    const scope = `<div class="participation-scope">${icon('info')}<p><strong>Только статус «Завершено».</strong> Согласие означает подтверждение участия, а не подтверждённое посещение. Отказы могут включать автоматические из-за пересечения мероприятий. Резерв и отсутствие ответа показаны отдельно.</p></div>`;
    const tabs = `<div class="tabs participation-tabs" role="group" aria-label="Тип профилей">${[['students', 'Студенты'], ['groups', 'Группы']].map(([id, label]) => `<button type="button" data-participation-action="kind" data-kind="${id}" class="${kind === id ? 'selected' : ''}" aria-pressed="${kind === id}">${label}</button>`).join('')}</div>`;
    const error = this.errors.length ? `<section class="participation-error" role="alert">
<h2>Не удалось загрузить отчёт</h2>
<ul>${this.errors.map(message => `<li>${esc(message)}</li>`).join('')}</ul>${action('refresh', 'Повторить загрузку')}</section>` : '';
    const loader = this.loading ? '<div class="participation-loading" role="status" aria-live="polite">Загружаем историю завершённых мероприятий…</div>' : '';
    return `<div class="participation-profiles" aria-busy="${this.loading}">${heading}${scope}${tabs}${inDetail ? action('back', '← К списку ' + plural(this.filters.kind)) : this.renderFilters()}${error}${loader}${!this.loading && !this.errors.length ? inDetail ? this.renderDetail() : this.renderList() : ''}</div>`;
  },
  /**
   * Формирует поиск по студентам либо группам и кнопки смены списка.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
   */
  renderFilters() {
    return `<form class="panel participation-filters" data-participation-form="search">
<label>Найти ${plural(this.filters.kind)}<input type="search" name="search" maxlength="200" value="${esc(this.filters.search)}" placeholder="${this.filters.kind === 'students' ? 'Имя студента или текущая группа' : 'Название группы или институт'}"></label><button type="submit" class="button primary" ${this.loading ? 'disabled' : ''}>Найти</button>${action('reset', 'Сбросить', this.loading ? 'disabled' : '')}</form>`;
  },
  /**
   * Формирует карточки профилей и серверную пагинацию без пересчёта полных сводок.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
   */
  renderList() {
    if (!this.data) return '';
    const pagination = this.data.pagination || {},
      items = this.data.items || [];
    return `<section aria-label="Профили ${plural(this.filters.kind)}">
<div class="participation-section-heading">
<h2>${this.filters.kind === 'students' ? 'Студенты' : 'Учебные группы'}</h2><span>Найдено: <strong>${count(pagination.total)}</strong></span></div>
<div class="participation-profile-grid">${items.map(item => renderParticipationCard(item, this.filters.kind)).join('')}</div>${!items.length ? '<div class="participation-empty"><h3>Профилей по этому поиску нет</h3><p>Измените запрос или сбросьте поиск. У существующего профиля история может быть пока пустой.</p></div>' : ''}${this.pagination(pagination, false)}</section>`;
  },
  /**
   * Формирует профиль с ответами, отдельными решениями группы и историей мероприятий.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
   */
  renderDetail() {
    const data = this.detail;
    if (!data) return '';
    const group = this.detailKind === 'groups',
      subject = group ? data.group : data.student,
      summary = data.summary || {},
      events = data.events || [],
      pagination = data.pagination || {};
    if (!subject) return '<p class="participation-empty">Профиль не найден.</p>';
    const metadata = group ? `${esc(subject.faculty || 'Учебная группа')}${subject.status === 'draft' ? ' · группа-черновик' : ''}` : `${subject.currentGroup?.id ? `Текущая группа: <button type="button" class="text-button" data-participation-action="open" data-kind="groups" data-id="${esc(subject.currentGroup.id)}">${esc(subject.currentGroup.name)}</button>` : 'Текущая группа не указана'}${subject.active === false ? ' · учётная запись выключена' : ''}`;
    return `<section class="panel participation-profile-heading"><span class="participation-avatar large" aria-hidden="true">${group ? icon('book') : esc(initials(String(subject.name || 'Без имени')))}</span>
<div>
<h2>${esc(subject.name || 'Без имени')}</h2>
<p>${metadata}</p>
<p class="field-note">${group ? 'История относится к группе, указанной в приглашении, и сохраняется после перевода студента.' : 'Перевод в другую группу и изменение роли не удаляют прошлые ответы.'}</p></div></section>${group ? `<section class="participation-detail-summary">
<h2>Ответы студентов группы</h2>${renderParticipationCounts(summary.students)}<p class="field-note">Один студент может учитываться в нескольких завершённых мероприятиях.</p></section>
<section class="participation-detail-summary">
<h2>Решения куратора или старосты</h2>${renderParticipationDecisions(summary.decisions)}<p class="field-note">Это разрешения на рассылку, а не согласия студентов участвовать.</p></section>` : `<section class="participation-detail-summary">
<h2>Ответы на приглашения</h2>${renderParticipationCounts(summary)}</section>`}<section class="participation-event-section">
<div class="participation-section-heading">
<h2>Завершённые мероприятия</h2><span>В истории: <strong>${count(pagination.total)}</strong></span></div>
<div class="participation-events">${events.map(event => renderParticipationEvent(event, this.detailKind)).join('')}</div>${!events.length ? '<div class="participation-empty"><h3>Завершённых мероприятий пока нет</h3><p>Счётчики появятся после завершения заявки, по которой есть приглашение или согласование. Отменённые мероприятия сюда не попадут.</p></div>' : ''}${this.pagination(pagination, true)}</section>`;
  },
  /**
   * Формирует переходы страниц списка либо истории текущего профиля.
   * @param {Object} pagination Серверные page, pages, total и perPage для построения переходов.
   * @param {Object} detail Полный серверный отчёт заявки либо карточки профиля.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
   */
  pagination(pagination, detail) {
    const page = Math.max(1, count(pagination.page)),
      pages = Math.max(1, count(pagination.pages));
    return `<nav class="participation-pagination" aria-label="Страницы ${detail ? 'истории' : 'профилей'}">${action(detail ? 'detail-page' : 'page', '← Назад', `data-page-number="${page - 1}" ${page <= 1 ? 'disabled' : ''}`)}<span>Страница ${page} из ${pages}</span>${action(detail ? 'detail-page' : 'page', 'Далее →', `data-page-number="${page + 1}" ${page >= pages ? 'disabled' : ''}`)}</nav>`;
  }
};
