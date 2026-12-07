/** Статические пояснения карты frontend; не входят в runtime приложения и не загружают его код. */
const purposes = {
  "application/context.js": "Публичная конфигурация, состояние открытого кабинета и явный реестр функций; секретов внешних систем нет.",
  "application/shell.js": "Оболочка, навигация по ролям, выбор страницы и единая перерисовка.",
  "application/policy.js": "Подсказки ролей SDO: создание заявок у admin; внешний teacher-only работает через 1С.",
  "application/managers.js": "Сборка зависимостей расписания, очереди писем и профилей.",
  "application/auth.js": "Вход, установка пароля, чтение фрагмента ссылки, инициализация и сигнал готовности.",
  "application/data.js": "Обновление рабочего пространства, карточки заявки и аналитики.",
  "application/errors.js": "Единая блокировка команды и безопасный показ ошибок.",
  "app.js": "Точка ESM-входа: регистрация страниц, подключение менеджеров и запуск.",
  "startup.js": "Загрузка собственного ESM-графа с безопасным состоянием ошибки и таймером готовности.",
  "data-source.js": "Выбор HTTP либо явно включённой изолированной демонстрации.",
  "account-access.js": "Одноразовая ссылка только во фрагменте; проверки пароля в клиенте.",
  "form-guard.js": "Снимки обычных форм и предупреждение о потере черновика; пароли и коды исключены.",
  "domain.js": "Ошибки, состояния, роли и чистые проверки демонстрационных данных.",
  "request-groups-ui.js": "Поиск доступных и недоступных групп без потери выбранных флажков.",
  "invitation-ui.js": "Разрешённые действия студента, подтверждение отказа и предупреждение о резерве.",
  "seed.js": "Создание независимого вымышленного набора для демонстрации.",
  "ui.js": "Стабильный фасад собственных HTML-помощников и жизненного цикла диалога.",
  "schedule-ui.js": "Стабильный фасад редактора, проверок расписания и предварительной доступности.",
  "http-provider.js": "Стабильный фасад собственного HTTP-клиента.",
  "demo-provider.js": "Стабильный фасад изолированного демонстрационного адаптера.",
  "email-queue-ui.js": "Стабильный фасад админского редактора очереди писем.",
  "participation-profiles-ui.js": "Стабильный фасад профилей участия студентов и групп.",
  "reports-ui.js": "Стабильный фасад кратких и подробных сводок и аналитики."
};

const directories = [
  {
    "directory": "public/assets/js/portal-events",
    "purpose": "Изолированный MVC-контейнер ЛК: явный mount/unmount, собственные POST-формы, проверенные переходы и textContent статусы."
  },
  {
    "directory": "public/assets/js/application/pages",
    "purpose": "Разметка заявок, согласований, приглашений, справочников и собственного профиля."
  },
  {
    "directory": "public/assets/js/application/forms",
    "purpose": "Формы и отдельные функции отправки каждой операции."
  },
  {
    "directory": "public/assets/js/application/events",
    "purpose": "Последовательная маршрутизация DOM-событий в именованные UI-действия и API-команды."
  },
  {
    "directory": "public/assets/js/http",
    "purpose": "Собственный адаптер серверного JSON API, CSRF, таймауты и идемпотентные повторы."
  },
  {
    "directory": "public/assets/js/schedule",
    "purpose": "Модель, проверки, состояние, действия, импорт и отдельные представления расписаний."
  },
  {
    "directory": "public/assets/js/email-queue",
    "purpose": "Админская очередь: отдельные API-загрузки, подтверждения, фильтры и представления."
  },
  {
    "directory": "public/assets/js/participation",
    "purpose": "Статистические профили студентов и групп по завершённым неотменённым мероприятиям."
  },
  {
    "directory": "public/assets/js/reports",
    "purpose": "Чистые модели и визуальные сводки ответов, решений групп и аналитики."
  },
  {
    "directory": "public/assets/js/ui",
    "purpose": "Экранирование и время, собственные SVG-значки и защищённые диалоги."
  },
  {
    "directory": "public/assets/js/demo",
    "purpose": "Только вымышленные данные для демонстрации и тестов; не подмена ошибок HTTP."
  }
];

const chains = [
  {
    "name": "MVC-раздел существующего ЛК (актуально 7 декабря)",
    "steps": [
      "Движок явно загружает portal-events/index.js и вызывает mount(root,{fetch?,navigate?}); собственной общей оболочки/входа нет",
      "Повторный mount возвращает прежний cleanup; обработчик submit прикреплён только к data-events-module",
      "forms.formValues(): только поля своей формы, checkbox boolean, port integer; password не кешируется",
      "formTarget + navigation.localURL: same-origin и путь в серверном basePath; чужой URL запрещён",
      "perform(): JSON POST + CSRF движка + Idempotency-Key; await response, без автоматического повтора",
      "Ответ ok/redirect ведёт только на свой путь; test() показывает message без перехода; status через textContent",
      "Хост закрывает вкладку -> cleanup/unmount(root): abort fetch + свои listeners, восстановление кнопок. Настоящий lifecycle движка ещё неизвестен"
    ]
  },
  {
    "name": "Запуск и готовность",
    "steps": [
      "templates/layout.php → startup.js:startLoader(): только локальный адрес entry из манифеста",
      "app.js → импорт регистраций application, configureManagers(), installEvents()",
      "application/auth.js:initialize() → takeAccessFromAddress() → createDataSource(config)",
      "Обычный вход: application.reload() → HttpProvider.getWorkspace() → /api/v1/workspace",
      "Нет сессии: renderLoadError(UNAUTHORIZED) → renderLogin(); есть сессия: application.paint()",
      "Окончание initialize() → pokemon:ready → startup.ready(); 20 секунд без готовности → безопасная ошибка"
    ]
  },
  {
    "name": "Вход через вуз",
    "steps": [
      "Публичный portal.institutionalLogin===true → обычная ссылка /api/v1/auth/institutional/start",
      "Backend выполняет внешний вход; клиент не читает пароль/тикет внешнего провайдера",
      "Backend возвращает на /; initialize() загружает разрешённый кабинет",
      "EXTERNAL_TEACHER_PORTAL отображается на форме входа с пояснением о 1С"
    ]
  },
  {
    "name": "UI-команда",
    "steps": [
      "installEvents() → events/click.js:handleClick(event)",
      "Декларативные data-атрибуты → именованные синхронные clickRoutes; диалоги запрашивают подтверждение",
      "application.run() → executeCommand(context) → соответствующая async-команда",
      "applicationState.api.<операция>() → http/*.js → HttpProvider.call(path,method,body,options)",
      "call(): CSRF одной сессии, ключ повтора логической команды, same-origin cookies, таймаут15с; ошибки → ApiError",
      "Ответ API → reload/loadDetail/paint; сервер остаётся источником прав и разрешённых действий"
    ]
  },
  {
    "name": "Расписание и импорт",
    "steps": [
      "ScheduleManager.load() → getScheduleSettings/getScheduleOverview",
      "switchGroup(id) → guard() → getGroupSchedule(id) → normalizeSchedule()",
      "handleInput/handleChange → состояние черновика; снимки определяют несохранённые изменения",
      "handleSubmit() → validateBells/validateCalendar/validateGroupSchedule → save API с revision",
      "Импорт: readImportFile() → importPayload() → previewScheduleImport() → проверка fingerprint → applyScheduleImport()",
      "renderAvailability() показывает свободность отдельно от занятости и неизвестности"
    ]
  },
  {
    "name": "Админские отчёты и почта",
    "steps": [
      "EmailQueueManager.load(filters) → getEmailQueue + getNotificationQuota → render()",
      "openAction(item,name) проверяет разрешённые действия; commit() передаёт expectedVersion",
      "ParticipationProfilesManager.load/open → серверная пагинация завершённых неотменённых мероприятий",
      "application.fetchAnalytics() → getAnalytics(filters) → renderAnalytics(); карточка → getAnalyticsRequest(id)",
      "Чистые reports/* строят сводки без пересчёта общей статистики по видимой странице"
    ]
  }
];

const build = {
  "tool": "scripts/build-frontend.mjs",
  "command": "npm run build",
  "dependencies": "Только стандартная библиотека Node; npm install не требуется.",
  "format": "Нативный ESM без транспиляции и минификации.",
  "output": "public/assets/js/build/<16 hex SHA256>/ + build-manifest.json",
  "cache": "Версия вычисляется по всему графу: относительные импорты одной версии не смешиваются с другой.",
  "browser": "Сохранены использованные ранее возможности Safari16.4; сторонних polyfill нет.",
  "deployment": "Собрать перед публикацией; доставить build и манифест вместе. Исходный app.js остаётся резервным входом при отсутствии сборки."
};

module.exports = {purposes, directories, chains, build};
