/**
 * Оркестрация состояния и сценариев приложения.
 * @module application/managers.js
 */

import { applicationState, application } from "./context.js";
import { ScheduleManager } from "../schedule-ui.js";
import { EmailQueueManager } from "../email-queue-ui.js";
import { ParticipationProfilesManager } from "../participation-profiles-ui.js";
/**
 * Подключает менеджеры разделов после регистрации функций приложения.
 * @returns {void} Отдельного результата нет; завершение и побочные эффекты описаны выше.
 * @remarks Побочные эффекты ограничены собственным состоянием соответствующего раздела.
 */
export function configureManagers() {
  applicationState.scheduleManager = new ScheduleManager({
    getApi: () => applicationState.api,
    getGroups: () => applicationState.workspace?.groups || [],
    paint: application.paint,
    isActive: () => applicationState.page === 'schedules' && !applicationState.authView,
    onGroupsChanged: async () => {
      applicationState.workspace = await applicationState.api.getWorkspace();
    },
    onUnauthorized: error => application.renderLogin(error.message)
  });
  applicationState.emailQueueManager = new EmailQueueManager({
    getApi: () => applicationState.api,
    paint: application.paint,
    isActive: () => applicationState.page === 'mailqueue' && !applicationState.authView,
    onUnauthorized: error => application.renderLogin(error.message)
  });
  applicationState.participationProfiles = new ParticipationProfilesManager({
    getApi: () => applicationState.api,
    paint: application.paint,
    isActive: () => applicationState.page === 'profiles' && !applicationState.authView,
    onUnauthorized: error => application.renderLogin(error.message),
    onOpenRequest: id => application.loadAnalyticsDetail(id, 'profiles')
  });
}
