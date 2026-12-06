/**
 * Оркестрация состояния и сценариев приложения.
 * @module application/context.js
 */

/**
 * Единственное состояние открытого кабинета. Оно существует только в памяти вкладки.
 * Конфигурация публична: пароли SMTP, сервисные токены и внешние пароли сюда не поступают.
 * @type {Object}
 * @property {Object} config Публичный профиль приложения и путь API.
 * @property {HTMLElement} root Контейнер текущего экрана.
 * @property {Object|undefined} api Активный HTTP-адаптер или изолированный demo-provider.
 * @property {Object|undefined} workspace Последний подтверждённый серверный снимок кабинета.
 * @property {string} page Активный раздел; допустимость повторно проверяет навигация.
 * @property {Object|null} detail Открытая заявка с разрешёнными сервером действиями.
 * @property {boolean} busy Флаг выполняемой команды, защищающий от повторного нажатия.
 * @property {string|null} accessToken Секрет из URL только до погашения/перехода ко входу.
 * @property {string|null} issuedAccess Ссылка только на время открытого окна выдачи.
 */
export const applicationState = {};
/**
 * Реестр оркестрации: модули регистрируют именованные функции до initialize().
 * Это убирает циклические импорты страниц, форм и событий. Обработчик события
 * вызывает application.<действие>, а функция читает/меняет applicationState.
 * @type {Record<string,Function>}
 */
export const application = {};
applicationState.config = JSON.parse(document.querySelector('meta[name="app-config"]').content);
applicationState.root = document.querySelector('#app');
applicationState.api = undefined;
applicationState.workspace = undefined;
applicationState.actors = [];
applicationState.page = 'requests';
applicationState.tab = 'all';
applicationState.search = '';
applicationState.status = '';
applicationState.dateFilter = '';
applicationState.detail = null;
applicationState.detailTab = 'overview';
applicationState.busy = false;
applicationState.responseGroup = '';
applicationState.responseFilter = '';
applicationState.responseSearch = '';
applicationState.maxCode = null;
applicationState.feedbackItems = [];
applicationState.defaultAnalyticsFilters = {
  lifecycle: 'all',
  type: 'all',
  from: '',
  to: '',
  page: 1,
  perPage: 25
};
applicationState.analyticsFilters = {
  ...applicationState.defaultAnalyticsFilters
};
applicationState.analyticsData = null;
applicationState.analyticsLoading = false;
applicationState.analyticsError = null;
applicationState.detailIsAnalytics = false;
applicationState.detailAnalyticsOrigin = 'analytics';
applicationState.refreshedAt = null;
applicationState.accessToken = null;
applicationState.issuedAccess = null;
applicationState.authView = false;
applicationState.availabilitySequence = 0;
applicationState.navigation = [['requests', 'file', 'Мои заявки', 'teacher'], ['approvals', 'check', 'Согласования', 'representative'], ['invitations', 'mail', 'Приглашения', 'student'], ['participation', 'calendar', 'Мои мероприятия', 'student'], ['users', 'users', 'Пользователи', 'admin'], ['groups', 'book', 'Группы', 'admin'], ['schedules', 'calendar', 'Расписание', 'admin'], ['mailqueue', 'mail', 'Почта', 'admin'], ['feedback', 'file', 'Отзывы', 'admin'], ['analytics', 'grid', 'Аналитика', 'admin'], ['profiles', 'users', 'Профили', 'admin']];
applicationState.feedbackKinds = {
  issue: 'Ошибка',
  suggestion: 'Предложение',
  review: 'Отзыв'
};
