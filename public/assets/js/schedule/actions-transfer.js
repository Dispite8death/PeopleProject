/**
 * Редактор учебного расписания: отдельная механика.
 * @module schedule/actions-transfer.js
 */

import { toast } from "../ui.js";
import { importCanApply } from "./model.js";
export const scheduleTransferActions = {
  /**
   * Получает JSON расписаний и предлагает сохранить его в файл.
   * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "export"(el) {
    void this.perform(async () => {
      const document = await this.getApi().exportSchedules();
      this.download(document);
      toast('Экспорт JSON подготовлен');
    });
    return true;
  },
  /**
   * Очищает текст импорта и делает прежнюю проверку недействительной.
   * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "import-clear"(el) {
    this.importState.text = '';
    this.importState.filename = '';
    this.importState.preview = null;
    this.importState.mappings = Object.create(null);
    this.invalidatePreview();
    this.errors = [];
    this.repaint();
    return true;
  },
  /**
   * Запрашивает план импорта без записи новых расписаний.
   * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "import-preview"(el) {
    void this.perform(async () => {
      const payload = this.importPayload();
      const fingerprint = this.importFingerprint();
      this.importState.preview = await this.getApi().previewScheduleImport(payload);
      this.importState.fingerprint = fingerprint;
    });
    return true;
  },
  /**
   * Применяет только неизменённый подтверждённый план импорта.
   * @param {HTMLElement} el Элемент с декларативными data-параметрами действия.
   * @returns {boolean} Признак результата; у обработчика true означает распознанное действие.
   * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
   */
  "import-apply"(el) {
    if (!importCanApply(this.importState.preview, this.importFingerprint(), this.importState.fingerprint)) return true;
    void this.perform(async () => {
      await this.getApi().applyScheduleImport({
        ...this.importPayload(),
        previewToken: this.importState.preview.previewToken
      });
      this.importState.text = '';
      this.importState.filename = '';
      this.importState.preview = null;
      this.importState.mappings = Object.create(null);
      this.invalidatePreview();
      await this.onGroupsChanged?.();
      await this.load();
      toast('Импорт применён. Проверьте черновики и замечания перед публикацией.');
    });
    return true;
  }
};
