/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module participation-profiles-ui.js
 */

// Публичный фасад сохраняет прежние импорты потребителей и тестов.
export { ParticipationProfilesManager } from './participation/controller.js';
export { PROFILE_RESPONSES } from './participation/common.js';
export { renderParticipationCounts, renderParticipationDecisions, renderParticipationCard, renderParticipationEvent } from './participation/views.js';
