/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module email-queue/views.js
 */

import { action, EMAIL_STATES, when } from "./common.js";
import { icon, esc } from "../ui.js";
import { renderQueueItem } from "./renderers.js";
export const emailQueueViewsMethods = {
  /**
   * Формирует административный экран очереди с поиском, состояниями и пагинацией.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
   */
  render() {
    const counts = this.data?.counts || {},
      pagination = this.data?.pagination;
    return `<div class="email-queue-manager" aria-busy="${this.loading || this.saving}">
<div class="page-heading">
<div>
<div class="eyebrow">УВЕДОМЛЕНИЯ</div>
<h1>Очередь почты</h1>
<p>Проверяйте доставку и управляйте ещё не отправленными письмами. Все даты и время — по Магадану.</p></div>
<div class="heading-actions">${action('refresh', 'Обновить очередь', this.loading || this.saving ? 'disabled' : '')}</div></div>${this.renderQuota()}<div class="email-queue-info">${icon('info')}<p>Можно отложить ожидающее письмо, отменить ожидающее или ошибочное, а после безопасной ошибки — повторить одну попытку. Настройки отправки и защита от повторов действуют и при ручных действиях.</p></div>
<section class="email-queue-overview" aria-label="Состояние очереди">${[['pending', 'Ждут отправки'], ['sent', 'Отправлено'], ['failed', 'Ошибки'], ['uncertain', 'Не подтверждены']].map(([state, label]) => `<button type="button" class="email-queue-counter ${state}" data-email-queue-action="filter" data-state="${state}" aria-pressed="${this.filters.state === state}"><strong>${esc(counts[state] ?? 0)}</strong><span>${label}</span></button>`).join('')}</section>
<form class="panel email-queue-filters" data-email-queue-form="filters">
<label>Состояние<select name="state"><option value="all">Все состояния</option>${Object.entries(EMAIL_STATES).map(([value, label]) => `<option value="${value}"${this.filters.state === value ? ' selected' : ''}>${label}</option>`).join('')}</select></label>
<label>Найти письмо<input type="search" name="search" value="${esc(this.filters.search)}" maxlength="254" placeholder="Имя, адрес или тема"></label><button type="submit" class="button primary" ${this.loading || this.saving ? 'disabled' : ''}>Найти</button>${action('reset', 'Сбросить')}</form>${this.errors.length ? `<div class="email-queue-error" role="alert" tabindex="-1" id="email-queue-error"><strong>Не удалось обновить очередь</strong>
<ul>${this.errors.map(message => `<li>${esc(message)}</li>`).join('')}</ul></div>` : ''}${this.loading ? '<section class="panel email-queue-empty" role="status">Загружаем очередь…</section>' : !this.data ? `<section class="panel email-queue-empty">
<p>Очередь пока не загружена.</p>${action('refresh', 'Повторить загрузку')}</section>` : this.data.items.length ? `<section class="email-queue-list" aria-label="Почтовые уведомления">${this.data.items.map(item => renderQueueItem(item, {
      expanded: this.expanded === item.id,
      loading: this.detailLoading === item.id,
      details: this.details.get(item.id)
    })).join('')}</section>` : '<section class="panel email-queue-empty"><h2>Писем не найдено</h2><p>Измените фильтр или подождите новых событий платформы.</p></section>'}${pagination ? `<div class="email-queue-pagination">${action('page', '← Назад', `data-page-number="${pagination.page - 1}" ${pagination.page <= 1 || this.loading ? 'disabled' : ''}`)}<span>Страница ${esc(pagination.page)} из ${esc(Math.max(1, pagination.pages))}<small>Найдено писем: ${esc(pagination.total)}</small></span>${action('page', 'Вперёд →', `data-page-number="${pagination.page + 1}" ${pagination.page >= pagination.pages || this.loading ? 'disabled' : ''}`)}</div>` : ''}</div>`;
  },
  /**
   * Показывает квоту или явное отсутствие ограничения и фактическую историю последних24часов.
   * @remarks DTO unlimited=true содержит limit/remaining=null, deferred=0; ноль не подменяет отсутствие лимита.
   * @returns {string} Готовая строка либо разметка собственного шаблона.
   * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
   */
  renderQuota() {
    const quota = this.quota;
    if (!quota) return '';
    if (quota.unlimited === true) return `<section class="email-queue-quota" aria-label="Отправка без суточного лимита">
<div><span>За последние ${esc(quota.windowHours ?? 24)} часа</span><strong>${esc(quota.used)} <small>писем и неопределённых отправок</small></strong></div>
<div><span>Суточный лимит</span><strong>Без ограничения</strong></div>
<p>В очереди: <strong>${esc(quota.pending)}</strong>. Повторы и неизвестные результаты защищены от дублирования.</p></section>`;
    return `<section class="email-queue-quota" aria-label="Ограничение отправок">
<div><span>За последние ${esc(quota.windowHours ?? 24)} часа</span><strong>${esc(quota.used)} <small>из ${esc(quota.limit)} писем</small></strong></div>
<div><span>Доступно отправок</span><strong>${esc(quota.remaining)}</strong></div>
<p>Отложено из-за лимита: <strong>${esc(quota.deferred ?? 0)}</strong>. Лишние письма сохраняются в очереди.${quota.nextAvailableAt ? ` Ближайшее освобождение лимита: ${esc(when(quota.nextAvailableAt))}.` : ''}</p></section>`;
  }
};
