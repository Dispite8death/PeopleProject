/**
 * Оркестрация состояния и сценариев приложения.
 * @module application/data.js
 */

import { applicationState, application } from "./context.js";
import { toast } from "../ui.js";
/**
 * Загружает новое рабочее пространство и перерисовывает кабинет.
 * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
async function reload() {
  applicationState.workspace = await applicationState.api.getWorkspace();
  applicationState.refreshedAt = new Date().toISOString();
  application.paint();
}
/**
 * Обновляет данные активного раздела, не затирая редактируемую форму.
 * @param {boolean} background Мягкое обновление, которое не заменяет редактируемые поля.
 * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
async function refreshCurrentPage(background = false) {
  const targetPage = applicationState.page,
    requestId = targetPage === 'detail' ? applicationState.detail?.request.id : null;
  const nextWorkspace = await applicationState.api.getWorkspace();
  let nextDetail = null,
    nextFeedback = null,
    nextAnalytics = null,
    detailUnavailable = false;
  if (requestId) {
    if (applicationState.detailIsAnalytics && !nextWorkspace.viewer.roles.includes('admin')) detailUnavailable = true;else try {
      nextDetail = await (applicationState.detailIsAnalytics ? applicationState.api.getAnalyticsRequest(requestId) : applicationState.api.getRequest(requestId));
    } catch (error) {
      if (error.code === 'NOT_FOUND') detailUnavailable = true;else throw error;
    }
  }
  if (targetPage === 'feedback' && nextWorkspace.viewer.roles.includes('admin')) nextFeedback = await applicationState.api.getFeedback();
  if (targetPage === 'analytics' && nextWorkspace.viewer.roles.includes('admin')) nextAnalytics = await fetchAnalytics(applicationState.analyticsFilters);
  if (background && (document.querySelector('#modal').open || document.activeElement?.matches('input,textarea,select,[contenteditable]'))) return;
  applicationState.workspace = nextWorkspace;
  applicationState.refreshedAt = new Date().toISOString();
  if (applicationState.page === targetPage) {
    if (nextDetail && applicationState.detail?.request.id === requestId) applicationState.detail = nextDetail;
    if (detailUnavailable) {
      applicationState.detail = null;
      applicationState.page = application.allowedNavigation()[0]?.[0] || 'profile';
    }
    if (nextFeedback) applicationState.feedbackItems = nextFeedback;
    if (nextAnalytics) {
      applicationState.analyticsData = nextAnalytics;
      applicationState.analyticsFilters = {
        ...nextAnalytics.filters
      };
      applicationState.analyticsError = null;
    }
  }
  if (applicationState.workspace.max?.linked) applicationState.maxCode = null;
  application.paint();
  if (detailUnavailable) toast('Заявка больше недоступна вашему профилю.');
}
/**
 * Мягко обновляет кабинет после возвращения во вкладку.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function refreshOnReturn() {
  if (applicationState.config.mode !== 'http' || applicationState.authView || !applicationState.workspace || applicationState.busy || document.visibilityState !== 'visible' || document.querySelector('#login-form') || document.querySelector('#modal').open) return;
  const focused = document.activeElement;
  if (focused?.matches('input,textarea,select,[contenteditable]')) return;
  if (applicationState.page === 'schedules' && applicationState.scheduleManager.dirty) return;
  if (applicationState.refreshedAt && Date.now() - Date.parse(applicationState.refreshedAt) < 5000) return;
  void application.run(() => refreshCurrentPage(true));
}
/**
 * Переводит фокус к началу отчёта для клавиатурной навигации.
 * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
function focusReportStart(id = 'main') {
  const target = document.getElementById(id);
  if (target) {
    target.focus({
      preventScroll: true
    });
    target.scrollIntoView({
      block: 'start',
      behavior: 'auto'
    });
  }
}
/**
 * Загружает карточку заявки и открывает указанный раздел отчёта.
 * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
 * @param {string} initialTab Исходная вкладка карточки: обзор, группы либо ответы.
 * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
async function loadDetail(id, initialTab = 'overview') {
  applicationState.detail = await applicationState.api.getRequest(id);
  applicationState.detailIsAnalytics = false;
  applicationState.page = 'detail';
  applicationState.detailTab = initialTab;
  applicationState.responseGroup = '';
  applicationState.responseFilter = '';
  applicationState.responseSearch = '';
  application.paint();
  focusReportStart();
}
/**
 * Получает административную аналитику с выбранными фильтрами.
 * @param {Object} filters Фильтры списка и параметры серверной пагинации.
 * @returns {Promise<void>} Завершение обновления analyticsData; ошибки сохраняются в состоянии либо передаются обработчику.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
async function fetchAnalytics(filters) {
  const data = await applicationState.api.getAnalytics(filters),
    lastPage = Math.max(1, data.pagination.pages);
  return data.pagination.page > lastPage ? applicationState.api.getAnalytics({
    ...filters,
    page: lastPage
  }) : data;
}
/**
 * Обновляет фильтры и результаты аналитики с защитой состояния загрузки.
 * @param {Object} filters Фильтры списка и параметры серверной пагинации.
 * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
async function loadAnalytics(filters = applicationState.analyticsFilters) {
  applicationState.analyticsFilters = {
    ...applicationState.defaultAnalyticsFilters,
    ...filters,
    perPage: 25
  };
  applicationState.analyticsData = null;
  applicationState.analyticsError = null;
  applicationState.analyticsLoading = true;
  applicationState.detailIsAnalytics = false;
  applicationState.page = 'analytics';
  application.paint();
  try {
    applicationState.analyticsData = await fetchAnalytics(applicationState.analyticsFilters);
    applicationState.analyticsFilters = {
      ...applicationState.analyticsData.filters
    };
  } catch (error) {
    if (error.code === 'UNAUTHORIZED') throw error;
    applicationState.analyticsError = error;
  } finally {
    applicationState.analyticsLoading = false;
    if (applicationState.page === 'analytics') application.paint();
  }
}
/**
 * Открывает полный административный отчёт заявки с возвратом к исходному разделу.
 * @param {string} id Идентификатор записи; не подменяет проверку серверных прав.
 * @param {string} origin Раздел, к которому нужно вернуться после просмотра отчёта.
 * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
async function loadAnalyticsDetail(id, origin = 'analytics') {
  applicationState.detail = await applicationState.api.getAnalyticsRequest(id);
  applicationState.detailIsAnalytics = true;
  applicationState.detailAnalyticsOrigin = origin;
  applicationState.page = 'detail';
  applicationState.detailTab = 'overview';
  applicationState.responseGroup = '';
  applicationState.responseFilter = '';
  applicationState.responseSearch = '';
  application.paint();
  focusReportStart();
}
Object.assign(application, {
  reload,
  refreshCurrentPage,
  refreshOnReturn,
  focusReportStart,
  loadDetail,
  fetchAnalytics,
  loadAnalytics,
  loadAnalyticsDetail
});
