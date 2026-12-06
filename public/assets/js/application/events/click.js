/**
 * Обработчики декларативных действий интерфейса.
 * @module application/events/click.js
 */

import { scheduleInteraction, mailInteraction, profilesInteraction, guardScheduleNavigation, openSchedules, openMailQueue, openProfiles, refreshSchedules, refreshMailQueue, refreshProfiles } from "./managed-pages.js";
import { previewAvailability, openAnalytics, openFeedback, changePage, changeTab, changeDetailTab, openRequest, openAnalyticsRequest, backFromAnalytics, toggleNavigation, goHome, showResponses } from "./navigation.js";
import { resetAnalytics, retryAnalytics, changeAnalyticsPage, openFeedbackForm } from "./report-actions.js";
import { closeDialog, createRequest, editRequest, showMaxConsent, confirmMaxUnlink, showDemoSettings, editUser, editGroup } from "./dialogs.js";
import { backToLogin, showAccessHelp, requestAccountLink, logout, showDemoLogin } from "./access-actions.js";
import { confirmReserve, confirmDecline, confirmWithdraw, confirmLifecycle, confirmGroupRejection, confirmDemoReset } from "./confirmations.js";
import { issueAccountAccess, copyAccountAccess } from "./account-commands.js";
import { refreshWorkspace, refreshFeedback, retryLoad } from "./refresh-commands.js";
import { refreshMaxState, setNotificationChannel, toggleMax, unlinkMax } from "./delivery-commands.js";
import { applyDemoActor, resetDemo } from "./demo-commands.js";
import { decideGroup, respondParticipation, updateLifecycle } from "./participation-commands.js";
import { applicationState, application } from '../context.js';
const clickRoutes = [scheduleInteraction, mailInteraction, profilesInteraction, guardScheduleNavigation, openSchedules, openMailQueue, openProfiles, refreshSchedules, refreshMailQueue, refreshProfiles, previewAvailability, openAnalytics, openFeedback, changePage, changeTab, changeDetailTab, openRequest, openAnalyticsRequest, backFromAnalytics, resetAnalytics, retryAnalytics, changeAnalyticsPage, openFeedbackForm, closeDialog, toggleNavigation, backToLogin, showAccessHelp, requestAccountLink, goHome, createRequest, editRequest, showResponses, showMaxConsent, confirmMaxUnlink, showDemoSettings, logout, showDemoLogin, confirmReserve, confirmDecline, confirmWithdraw, confirmLifecycle, confirmGroupRejection, confirmDemoReset, editUser, editGroup];
const commands = [issueAccountAccess, copyAccountAccess, refreshWorkspace, refreshFeedback, refreshMaxState, setNotificationChannel, toggleMax, unlinkMax, applyDemoActor, resetDemo, retryLoad, decideGroup, respondParticipation, updateLifecycle];
/**
 * Обрабатывает нажатие декларативного элемента своего раздела.
 * @param {Event} event Событие DOM; стандартное действие может быть отменено.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
export function handleClick(event) {
  const el = event.target.closest('button,[data-action]');
  if (!el) return;
  const context = {
    event,
    el,
    action: el.dataset.action,
    id: el.dataset.id
  };
  if (context.action) event.preventDefault();
  for (const route of clickRoutes) if (route(context)) return;
  if (!context.action) return;
  event.preventDefault();
  application.run(() => executeCommand(context), el);
}
/**
 * Передаёт распознанную команду последовательным обработчикам API внутри общей блокировки.
 * @param {Object} context Параметры события: элемент, id записи и имя команды.
 * @returns {Promise<void>} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Меняет состояние раздела и DOM; вызванные методы адаптера могут читать или изменять сервер через API.
 */
async function executeCommand(context) {
  for (const command of commands) if (await command(context)) return;
}
