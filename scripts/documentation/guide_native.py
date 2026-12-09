"""Дополнение руководства по собственному мосту к полученному движку СВГУ, без приватных исходников."""
from reportlab.platypus import PageBreak
from guide_render import WIDTH, heading, para, table


def native_contracts(sty):
    """Возвращает цепочки native MVC/CLI; все пути относятся только к нашему публичному коду."""
    out = [PageBreak(), heading('2.2. Нативный мост ЛК: 9 декабря', 'native-bridge', sty, 1)]
    paragraphs = [
        'Исходники настоящего ЛК получены и изучены приватно. Отдельные настоящие Router/Controller/View проверены с синтетическим gateway. index.php, конфиги с реквизитами и родная модель/БД не запускались. Содержимое архива не включается в репозиторий. Существующие файлы движка не изменены.',
        'Собственный routes.events.php загружается родным Router автоматически. EventsController наследует родной Controller, но не вызывает конструктор, который открывает Model/Db. Собственное представление выводится через родной View/layout. Меню жёстко записано в общем шаблоне: ссылку добавляет владелец, наш код шаблон не меняет.',
        'Пути: integrations/portal/svgu/application/{config/routes,controllers,views}. Bridge/bootstrap/config-location размещаются в modules/peopleproject-events. Точный mapping и копирование ресурсов описаны в README моста. projectRoot и все секретные файлы остаются вне documentRoot. Успешный HTML требует layoutReadyResolver()===true: контекст общего layout подготавливает владелец, а не наш код.',
        'Студенческие маршруты: GET /events; GET /events/requests/{requestid}; POST /events/invitations/{invitationid}/respond. Query учитывается отдельно; lowercase-захваты соответствуют парсеру хоста. 1С использует отдельный POST-префикс /events/service/onec/v1 через OneceventsController, без browser cookie/CSRF. Нативные admin-страницы не подключены.',
    ]
    out.extend(para(value, sty['body']) for value in paragraphs)
    rows = [['Звено / реальные параметры', 'Результат / защита']]
    rows += [
        ['EventsController::__construct(route), dispatchAction()', 'Новый View(events/module). Без автоматической модели; разбирает свой HTTP-вход, отправляет Response или родной layout только при успешном HTML.'],
        ['PortalRuntime::kernel(); ModuleConfig::load(path)', 'Фиксированный config-location, выключенные callbacks по умолчанию. Путь не берётся из query/заголовка. Серверный PHP-конфиг приватен.'],
        ['BridgeKernel::handle(uri, Request)', 'Только три личных маршрута. Method 405/Allow; unknown404; enabledfalse503. Доступ до gateway, исключения без реквизитов.'],
        ['TrustedHost::viewer(), hasPermission(permission)', 'Только callbacks владельца. authorized/zachetka/guid не используются как доказательство личности; явный mapping в local users.id.'],
        ['SessionCsrf::token(principal), verify(token, principal)', 'Уже открытая сессия; только peopleproject_events. Смена субъекта меняет токен. Чужие ключи сохраняются.'],
        ['LegacyGateway::create(config, host)', 'Совпадение приватного appConfigFile с серверным POKEMON_CONFIG; проверка глобальных символов; timezone восстанавливается. Потом прежний WorkspaceGateway.'],
        ['EventsModel → WorkspaceGateway → WorkspaceService', 'Персональное приглашение, повторная проверка личности под command_mutex, прежний резерв/окончательный отказ/уведомления.'],
    ]
    out.append(table(rows, [WIDTH*.42, WIDTH*.58], sty))
    out += [PageBreak(), heading('2.3. Закрытая диагностика внешних БД', 'native-db-check', sty, 1)]
    for value in [
        'Четыре области не смешиваются: собственная БД мероприятий, отдельная БД ЛК, справочник lkstudent и пока неизвестный источник расписания. В полученном дампе ЛК 18 таблиц/148 колонок, без строк людей. Он не содержит lkstudent или учебного расписания; student_application_group не является учебной группой.',
        'EVENTS_PORTAL_CONFIG указывает закрытый конфиг модуля. CLI scripts/sdo/portal-db-check.php принимает students|lk|schedule и --json|--text. --help не читает секреты. Под HTTP скрипт возвращает404 до чтения конфига/сети. Пароль через argv не передаётся.',
        'CliCommand::execute → PrivateSettings → ModuleConfig → DatabaseProbe → SourceConnectionPolicy/Factory → SchemaInspector. Проверка читает metadata и выполняет SELECT фиксированных полей WHERE1=0. Нет строк людей, записи в БД, сохранения конфига, миграций или отправки.',
        'Пустой allowlist запрещает соединение. Для удалённой БД проверяется TLS/CA. students проверяет известный lkstudent; lk — производную карту 18 таблиц; schedule возвращает SCHEMA_UNKNOWN без угаданного запроса. Настройки источников default-disabled.',
        'До подтверждения административного guard публичная страница настроек в нативном мосте не регистрируется. Исходники указывают устройство framework, но не устанавливают надёжный контракт входа/ролей. Реальные callbacks, ID mapping, источник расписания и среда ПРОФ остаются условиями подключения владельцем.'
    ]:
        out.append(para(value, sty['body']))
    return out
