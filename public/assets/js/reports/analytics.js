/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module reports/analytics.js
 */

import { esc, icon, date, time, emptyState } from "../ui.js";
import { number, requestStates, groupLabels, studentLabels } from "./model.js";
import { summaryPanel } from "./overview.js";
/**
 * Отрисовывает одну заявку, набор, резерв и переход к ответам.
 * @param {Object} item Запись списка в формате соответствующего API.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function requestCard(item) {
  const request = item.request,
    counts = item.summary || {},
    groups = counts.groups || {},
    students = counts.students || {},
    active = request.lifecycle === 'active';
  const lifecycle = {
    active: 'Действующая',
    completed: 'Завершена',
    cancelled: 'Отменена'
  }[request.lifecycle] || request.lifecycle;
  return `<article class="report-request-card">
<div class="report-card-heading"><span class="report-type">${request.type === 'help' ? 'Помощь' : 'Мероприятие'}</span><span class="report-state ${esc(request.lifecycle)}">${esc(lifecycle)}</span></div>
<h3><button type="button" data-action="analytics-detail" data-id="${esc(request.id)}">${esc(request.title)}</button></h3>
<p class="report-request-author">${icon('users')} ${esc(typeof item.author === 'string' ? item.author : item.author?.name || 'Имя не указано')}</p>
<p class="report-request-period">${icon('calendar')} ${date(request.startsAt, {
    year: 'numeric'
  })}, ${time(request.startsAt)} — ${date(request.endsAt)}, ${time(request.endsAt)}</p>
<div class="report-request-breakdown">
<div><span>Согласования групп</span><strong>${number(groups.approved)} из ${number(groups.total)} разрешены</strong><small>${active ? 'Ожидают' : 'Без решения'}: ${number(groups.pending)} · Отклонены: ${number(groups.rejected)}</small></div>
<div><span>Ответы на приглашения</span><strong>Согласились: ${number(students.accepted)}${request.limit === null ? '' : ` из ${request.limit}`}</strong><small>${active ? 'Ожидают' : 'Без ответа'}: ${number(students.pending)} · Отказы: ${number(students.declined)} · В резерве: ${number(students.reserved)}</small></div></div><button type="button" class="text-button report-open" data-action="analytics-detail" data-id="${esc(request.id)}">Открыть подробный отчёт ${icon('arrow')}</button></article>`;
}
/**
 * Формирует кликабельные подборки успешных мероприятий и заявок, требующих внимания.
 * @param {Object} insights Серверные подборки успешных заявок и заявок, требующих внимания.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
 */
export function renderInsights(insights) {
  if (!insights) return '';
  // Insight groups and their explanation come from all filtered records on the
  // server; no ranking is inferred from the currently visible page of 25 cards.
  const sections = [['successful', 'Успешный набор'], ['attention', 'Требуют внимания']],
    thresholds = insights.thresholds || {};
  return `<section class="report-insights">
<div class="report-section-heading">
<h2>Что получилось и где нужна проверка</h2></div>
<p class="report-note">Это признаки по данным заявок, а не оценка качества мероприятия или доказательство причины результата.</p>
<div class="report-insight-grid">${sections.map(([key, label]) => {
    const items = insights[key] || [],
      total = number(insights.totals?.[key]);
    return `<section class="report-insight-column ${key}">
<div class="report-column-heading">
<h3>${label}</h3><strong>${total}</strong></div>${items.length ? items.map(item => `<article>
<h4>${esc(item.request.title)}</h4>
<p class="report-insight-author">${esc(item.author.name)}</p>
<ul class="report-reasons">${item.reasons.map(reason => `<li>${esc(reason.text)}</li>`).join('')}</ul>
<p class="report-insight-metrics">Согласий: <strong>${number(item.summary.students.accepted)}</strong> · В резерве: <strong>${number(item.summary.students.reserved)}</strong> · Согласий и отказов: <strong>${number(item.metrics.responded)}</strong>${item.metrics.acceptanceRate === null ? '' : ` · Доля согласий: <strong>${Math.round(item.metrics.acceptanceRate * 100)}%</strong>`}</p><button type="button" class="text-button" data-action="analytics-detail" data-id="${esc(item.request.id)}">Посмотреть данные ${icon('arrow')}</button></article>`).join('') : `<p class="report-column-empty">По текущим фильтрам таких заявок нет.</p>`}${total > items.length ? `<p class="report-note">Показаны ${items.length} из ${total}. Все заявки доступны в списке ниже.</p>` : ''}</section>`;
  }).join('')}</div><details class="report-method"><summary>Как рассчитываются признаки</summary>
<p>${esc(insights.note || 'Признаки рассчитаны по всем заявкам, соответствующим фильтрам.')}</p>
<p>Доли согласий и отказов считаются только по подтверждённым участиям и отказам. Резерв и ожидание ответа учитываются отдельно.</p>
<ul><li>Успешный набор: заполнен положительный лимит либо доля согласий не ниже ${Math.round(number(thresholds.positiveAcceptanceRate) * 100)}% среди как минимум ${number(thresholds.minResponses)} согласий и отказов.</li><li>Требуют внимания: не менее ${Math.round(number(thresholds.highDeclineRate) * 100)}% отказов среди как минимум ${number(thresholds.minResponses)} согласий и отказов. Для действующих заявок возрастом не менее ${number(thresholds.staleAfterHours)} часов также учитываются признаки: не ответило большинство групп или не получено ни одного ответа на отправленные приглашения.</li><li>Отменённые заявки исключены из этих двух подборок. Завершение само по себе не означает успешный набор. Разные признаки могут отнести заявку к обеим подборкам.</li></ul>
<p>При малом числе ответов доли нестабильны. Здесь оцениваются данные набора, а не посещаемость, впечатления участников или причины результата.</p></details></section>`;
}
/**
 * Отрисовывает данные аналитики.
 * @param {Object} data Разрешённые поля операции; окончательная проверка выполняется сервером.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {Object} options.filters Фильтры списка и параметры серверной пагинации.
 * @param {boolean} options.loading Выполняется ли текущая загрузка отчёта.
 * @param {Error|Object} options.error Ошибка с безопасными message, code и полями валидации.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
 */
export function renderAnalytics(data, {
  filters = {},
  loading = false,
  error = null
} = {}) {
  const f = {
    lifecycle: 'all',
    type: 'all',
    from: '',
    to: '',
    ...filters,
    ...data?.filters
  };
  const heading = `<div class="report-page-heading">
<p class="eyebrow">АДМИНИСТРИРОВАНИЕ</p>
<h1>Аналитика заявок</h1>
<p>Состояние мероприятий, решения групп и ответы студентов. Подробные отчёты доступны для просмотра.</p></div>`;
  const disabled = loading ? 'disabled' : '';
  const controls = `<form id="analytics-filter-form" class="report-filter-form" aria-busy="${loading}">
<div class="report-section-heading">
<h2>Параметры отчёта</h2><span>Даты начала · Магадан, UTC+11</span></div>
<div class="report-admin-filters">
<label>Состояние<select name="lifecycle" ${disabled}>${[['all', 'Все состояния'], ['active', 'Действующие'], ['completed', 'Завершённые'], ['cancelled', 'Отменённые']].map(([key, label]) => `<option value="${key}" ${f.lifecycle === key ? 'selected' : ''}>${label}</option>`).join('')}</select></label>
<label>Тип<select name="type" ${disabled}>${[['all', 'Все типы'], ['help', 'Помощь'], ['event', 'Мероприятие']].map(([key, label]) => `<option value="${key}" ${f.type === key ? 'selected' : ''}>${label}</option>`).join('')}</select></label>
<label>Начиная с<input type="date" ${disabled} name="from" value="${esc(f.from || '')}"></label>
<label>По дату включительно<input type="date" ${disabled} name="to" value="${esc(f.to || '')}"></label></div>
<div class="report-filter-actions"><button type="submit" class="button primary" ${disabled}>Применить фильтры</button><button type="button" class="button secondary" data-action="analytics-reset" ${disabled}>Сбросить</button></div></form>`;
  if (loading) return `${heading}${controls}<div class="report-loading" role="status" aria-live="polite">Собираем отчёт по выбранным параметрам…</div>`;
  if (error) return `${heading}${controls}<section class="report-error" role="alert">
<h2>Не удалось загрузить аналитику</h2>
<p>${esc(error.message || 'Повторите попытку.')}</p><button type="button" class="button secondary" data-action="analytics-retry">Повторить загрузку</button></section>`;
  if (!data) return `${heading}${controls}`;
  const summary = data.summary,
    items = data.items || [],
    pagination = data.pagination,
    page = number(pagination.page) || 1,
    pages = number(pagination.pages) || 1;
  return `${heading}${controls}${summaryPanel('Заявки по текущим фильтрам', summary.requests, requestStates, 'Полный набор мест не означает завершение мероприятия. Состояние меняется отдельным действием автора.')}${renderInsights(data.insights)}<div class="report-summary-grid report-aggregate">${summaryPanel('Согласования групп', summary.groups, groupLabels(f.lifecycle === 'active'), 'Количество согласований по заявкам. Одна учебная группа может учитываться несколько раз.')}${summaryPanel('Ответы на приглашения', summary.students, studentLabels(f.lifecycle === 'active', ['completed', 'cancelled'].includes(f.lifecycle)), 'Количество приглашений, а не уникальных студентов. Один студент может ответить на разные заявки.')}</div>
<section class="report-detail-section" id="analytics-requests" tabindex="-1" aria-labelledby="analytics-requests-title">
<div class="report-section-heading">
<h2 id="analytics-requests-title">Заявки</h2><span>Найдено: <strong>${number(pagination.total)}</strong>${items.length ? ` · ${(page - 1) * number(pagination.perPage) + 1}–${Math.min(page * number(pagination.perPage), number(pagination.total))}` : ''}</span></div>
<div class="report-request-grid">${items.map(requestCard).join('')}</div>${!items.length ? emptyState('По этим фильтрам заявок нет', 'Измените состояние, тип или период и примените фильтры.') : ''}<nav class="report-pagination" aria-label="Страницы аналитики"><button type="button" class="button secondary" data-action="analytics-page" data-report-page="${page - 1}" ${page <= 1 ? 'disabled' : ''}>← Назад</button><span>Страница ${page} из ${pages}</span><button type="button" class="button secondary" data-action="analytics-page" data-report-page="${page + 1}" ${page >= pages ? 'disabled' : ''}>Далее →</button></nav></section>`;
}
