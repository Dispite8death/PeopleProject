/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module email-queue/renderers.js
 */

import { emailItemActions, stateLabel, when, emailDeliveryReason, action } from "./common.js";
import { esc } from "../ui.js";
/**
 * Отрисовывает письмо, получателя, состояние и разрешённые действия.
 * @param {Object} item Запись списка в формате соответствующего API.
 * @param {Object} options Именованные параметры и зависимости операции.
 * @param {unknown} options.expanded Зависимость или настройка expanded.
 * @param {boolean} options.loading Выполняется ли текущая загрузка отчёта.
 * @param {unknown} options.details Зависимость или настройка details.
 * @returns {string} Готовая строка либо разметка собственного шаблона.
 * @remarks Возвращает разметку или текст; пользовательские значения выводятся через экранирование.
 */
export function renderQueueItem(item, {
  expanded = false,
  loading = false,
  details = null
} = {}) {
  const person = item.recipient || {},
    notice = item.notification || {},
    allowed = emailItemActions(item),
    entry = details || item;
  return `<article class="email-queue-card ${esc(item.state)}">
<div class="email-queue-card-heading"><span class="email-queue-state ${esc(item.state)}">${esc(stateLabel(item.state))}</span><span class="email-queue-attempts">Попыток: ${esc(item.attempts ?? 0)}</span></div>
<h3>${esc(notice.title || 'Уведомление')}</h3>
<p class="email-queue-recipient"><strong>${esc(person.name || 'Пользователь')}</strong><span>${esc(person.email || 'Адрес не указан')}</span></p>
<div class="email-queue-timing"><span>Создано <strong>${esc(when(item.createdAt))}</strong></span><span>${item.state === 'sent' ? 'Отправлено' : 'Не раньше'} <strong>${esc(when(item.state === 'sent' ? item.sentAt : item.availableAt))}</strong></span></div>${item.lastError ? `<p class="email-queue-last-error">Причина: ${esc(emailDeliveryReason(item.lastError))}</p>` : ''}${item.blockedReason ? `<p class="email-queue-blocked">${esc(item.blockedReason)}</p>` : ''}${item.state === 'uncertain' ? '<p class="email-queue-blocked">Почтовый сервер мог уже принять письмо. Повторная отправка недоступна, чтобы получатель не получил дубликат.</p>' : ''}<div class="email-queue-card-actions">${action('details', expanded ? 'Скрыть письмо' : 'Посмотреть письмо', `data-id="${esc(item.id)}" aria-expanded="${expanded}" aria-controls="email-details-${esc(item.id)}"`)}<div>${allowed.includes('reschedule') ? action('reschedule', 'Изменить время', `data-id="${esc(item.id)}"`) : ''}${allowed.includes('retry') ? action('retry', 'Повторить один раз', `data-id="${esc(item.id)}"`) : ''}${allowed.includes('cancel') ? action('cancel', 'Отменить письмо', `data-id="${esc(item.id)}"`) : ''}</div></div>${expanded ? `<section class="email-queue-details" id="email-details-${esc(item.id)}" aria-label="Содержимое письма">${loading ? '<p role="status">Загружаем письмо…</p>' : `<dl>
<div><dt>Получатель в очереди</dt><dd>${esc(entry.recipient?.email)}</dd></div>
<div><dt>Текущая почта профиля</dt><dd>${esc(entry.recipient?.currentEmail || 'Не указана')}</dd></div>
<div><dt>Канал уведомлений</dt><dd>${esc({
    email: 'Почта',
    max: 'MAX',
    none: 'Отключены'
  }[entry.recipient?.channel] || 'Неизвестен')}</dd></div>${entry.lastError ? `<div><dt>Диагностический код</dt><dd><code>${esc(entry.lastError)}</code></dd></div>` : ''}</dl>
<h4>${esc(entry.notification?.title || 'Уведомление')}</h4>
<div class="email-queue-body">${esc(entry.notification?.text || 'Текст отсутствует')}</div>
<p class="field-note">Адрес и содержимое формируются событием платформы. В очереди они доступны для просмотра; произвольно изменить их нельзя.</p>`}</section>` : ''}</article>`;
}
