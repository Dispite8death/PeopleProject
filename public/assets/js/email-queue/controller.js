/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module email-queue/controller.js
 */

import { queueErrors, emailItemActions, action, emailDelay } from "./common.js";
import { esc, localDateTime, openModal, closeModal, toast } from "../ui.js";
import { emailQueueViewsMethods } from "./views.js";
import { emailQueueEventsMethods } from "./events.js";
export class EmailQueueManager {
  /**
   * Создаёт экземпляр и сохраняет явно переданные зависимости.
   * @param {Object} options Именованные параметры и зависимости операции.
   * @param {function():Object} options.getApi Возвращает текущий HTTP-адаптер без копирования credentials.
   * @param {function():void} options.paint Перерисовывает активный раздел.
   * @param {function():boolean} options.isActive Проверяет, открыт ли управляемый раздел.
   * @param {function(Error):void} options.onUnauthorized Переводит ко входу при потере авторизации.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  constructor({
    getApi,
    paint,
    isActive,
    onUnauthorized
  }) {
    Object.assign(this, {
      getApi,
      paint,
      isActive,
      onUnauthorized
    });
    this.filters = {
      state: 'all',
      search: '',
      page: 1,
      perPage: 25
    };
    this.data = null;
    this.quota = null;
    this.errors = [];
    this.loading = false;
    this.saving = false;
    this.expanded = null;
    this.details = new Map();
    this.detailLoading = null;
    this.editing = null;
    this.sequence = 0;
  }
  /**
   * Перерисовывает очередь только если её раздел остаётся активным.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  repaint() {
    if (this.isActive()) this.paint();
  }
  /**
   * Получает страницу очереди и доступную квоту; устаревший ответ не заменяет новые фильтры.
   * @param {Object} filters Фильтры списка и параметры серверной пагинации.
   * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  async load(filters = this.filters) {
    if (this.saving) return;
    const sequence = ++this.sequence;
    this.filters = {
      ...filters,
      perPage: 25
    };
    this.loading = true;
    this.errors = [];
    this.repaint();
    try {
      const [data, quota] = await Promise.all([this.getApi().getEmailQueue(this.filters), this.getApi().getNotificationQuota().catch(() => null)]);
      if (sequence !== this.sequence) return;
      this.data = data;
      this.quota = quota;
      this.details.clear();
      this.expanded = null;
      if (data.pagination.page > Math.max(1, data.pagination.pages)) {
        this.loading = false;
        await this.load({
          ...this.filters,
          page: Math.max(1, data.pagination.pages)
        });
        return;
      }
    } catch (error) {
      if (error.code === 'UNAUTHORIZED') this.onUnauthorized?.(error);else this.errors = queueErrors(error);
    } finally {
      if (sequence === this.sequence) {
        this.loading = false;
        this.repaint();
      }
    }
  }
  /**
   * Раскрывает письмо и при необходимости запрашивает подробности один раз.
   * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
   * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  async toggleDetails(id) {
    if (this.expanded === id) {
      this.expanded = null;
      this.repaint();
      return;
    }
    this.expanded = id;
    this.errors = [];
    if (this.details.has(id)) {
      this.repaint();
      return;
    }
    this.detailLoading = id;
    this.repaint();
    try {
      const item = await this.getApi().getEmailQueueItem(id);
      this.details.set(id, item);
      const index = this.data.items.findIndex(row => row.id === id);
      if (index >= 0) this.data.items[index] = item;
    } catch (error) {
      if (error.code === 'UNAUTHORIZED') this.onUnauthorized?.(error);else this.errors = queueErrors(error);
      if (this.expanded === id) this.expanded = null;
    } finally {
      if (this.detailLoading === id) this.detailLoading = null;
      this.repaint();
    }
  }
  /**
   * Открывает подтверждение только разрешённого сервером действия над письмом.
   * @param {Object} item Запись списка в формате соответствующего API.
   * @param {string} name Имя локальной команды или поля из фиксированного набора.
   * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  openAction(item, name) {
    if (!emailItemActions(item).includes(name)) return;
    this.editing = {
      item,
      name
    };
    const recipient = item.recipient || {},
      notice = item.notification || {};
    const title = name === 'reschedule' ? 'Когда отправить письмо?' : name === 'cancel' ? 'Отменить это письмо?' : 'Повторить отправку один раз?';
    const explanation = name === 'reschedule' ? 'Укажите самое раннее время отправки. Квота, выбранный канал уведомлений и актуальность события по-прежнему проверяются.' : name === 'cancel' ? 'Письмо будет убрано из отправки. Уведомление в личном кабинете пользователя сохранится.' : 'Доступна одна ручная попытка после ошибки, при которой сервер не принял письмо. Лимит не сбрасывается; автоматических повторов этой попытки не будет.';
    const serverTime = Date.parse(this.data.serverTime),
      defaultDate = new Date(Math.max(Number.isFinite(serverTime) ? serverTime + 5 * 60000 : Date.now() + 5 * 60000, Date.parse(item.availableAt) || 0));
    const form = name === 'reschedule' ? `<form data-email-queue-form="reschedule">
<div class="form-error" role="alert" tabindex="-1" hidden></div>
<label>Не раньше · Магадан<input name="deliverAfter" type="datetime-local" value="${esc(localDateTime(defaultDate))}" required></label>
<p class="field-note">Можно отложить максимум на 30 дней. Это время постановки на отправку, доставка может занять дольше.</p>
<div class="form-footer"><button type="button" class="button secondary" data-action="close-modal">Отмена</button><button type="submit" class="button primary">Изменить время</button></div></form>` : `<div class="form-error" role="alert" tabindex="-1" hidden></div>
<div class="form-footer"><button type="button" class="button secondary" data-action="close-modal">Назад</button>${action('confirm', name === 'cancel' ? 'Отменить письмо' : 'Повторить одну попытку', '', true)}</div>`;
    openModal(`<h2 id="dialog-title">${title}</h2>
<p class="email-queue-modal-recipient">${esc(recipient.name)} · ${esc(recipient.email)}</p>
<p><strong>${esc(notice.title)}</strong></p>
<p class="modal-intro">${explanation}</p>${form}`);
  }
  /**
   * Сохраняет отмену, отсрочку либо безопасный повтор с ожидаемой версией письма.
   * @param {string|undefined} deliverAfter Время datetime-local по Магадану; обязательно только для отсрочки.
   * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  async commit(deliverAfter) {
    if (this.saving || !this.editing) return;
    const {
      item,
      name
    } = this.editing;
    if (!emailItemActions(item).includes(name)) return;
    this.saving = true;
    this.repaint();
    const controls = [...document.querySelectorAll('#modal button')];
    for (const control of controls) control.disabled = true;
    try {
      const payload = {
        action: name,
        expectedVersion: item.version
      };
      if (name === 'reschedule') payload.deliverAfter = emailDelay(deliverAfter, this.data.serverTime);
      await this.getApi().updateEmailQueueItem(item.id, payload);
      this.editing = null;
      closeModal();
      this.saving = false;
      await this.load();
      toast(name === 'cancel' ? 'Письмо отменено' : name === 'retry' ? 'Письмо возвращено в очередь на одну попытку' : 'Время отправки изменено');
    } catch (error) {
      if (error.code === 'UNAUTHORIZED') {
        closeModal();
        this.onUnauthorized?.(error);
      } else {
        const holder = document.querySelector('#modal .form-error');
        if (holder) {
          holder.textContent = queueErrors(error).join(' ');
          holder.hidden = false;
          holder.focus();
        } else this.errors = queueErrors(error);
      }
    } finally {
      this.saving = false;
      for (const control of controls) if (control.isConnected) control.disabled = false;
      this.repaint();
    }
  }
}
Object.assign(EmailQueueManager.prototype, emailQueueViewsMethods, emailQueueEventsMethods);
