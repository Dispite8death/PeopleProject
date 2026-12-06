/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module reports-ui.js
 */

// Публичный фасад отчётов; содержимое разделено по представлениям.
export { organizerSummary, reportCounts } from './reports/model.js';
export { renderCompactGroupDecisions, renderReportOverview } from './reports/overview.js';
export { renderGroupsReport } from './reports/groups.js';
export { renderResponsesReport } from './reports/responses.js';
export { renderAnalytics } from './reports/analytics.js';
