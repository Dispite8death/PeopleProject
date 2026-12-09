"""Независимые MVC-цепочки; нативный слой полученного движка описан отдельно в guide_native."""
from reportlab.platypus import PageBreak
from guide_render import WIDTH, heading, para, table

MVC_CHAINS = [
    ('Сборка модуля без предположений о движке', 'Серверный composition root интегратора; пример prefix /events',
     'autoload.php регистрирует только namespace. ModuleFactory не открывает БД/сессию, не регистрирует меню и не включает CAS.',
     ['ModuleFactory::compose', 'EventsModule::routes', 'EventsModule::handle', 'EventsModule::match'],
     'Явно передаются EventsGateway, HostContext, SourceSettings, basePath и необязательный Renderer. handle получает только path и Request(method,input,params,headers); route params вычисляются из manifest, а не доверяются input.',
     'Фабрика создаёт EventsModel и контроллеры; dispatcher выбирает только известные пары controller/action. SQL и внешних подключений на этапе сборки нет. Namespace: PeopleProject\\Events.',
     'Возвращается Response(status, headers, body); адаптер движка сам отправляет результат/встраивает HTML. Неизвестный маршрут 404; неверный метод 405 с Allow. Пути /events - локальная декларация, не найденное API СВГУ.'),
    ('Личность, CSRF и личный список', 'GET {basePath}; полномочие events.view',
     'Личность, сопоставление users.id, роли и CSRF передаёт серверный HostContext. В HTTP нет входа пользователя или параметра userId.',
     ['CallbackHostContext::viewer', 'ModuleController::authorize', 'EventsController::index', 'EventsModel::index',
      'WorkspaceGateway::invitations', 'WorkspaceGateway::verifiedViewer', 'EventsModel::compact', 'PhpRenderer::render'],
     'HostContext::viewer() возвращает id:string, roles:list<string>, active:bool, directoryEnabled?:bool (пропуск=true; явный null запрещён). id - явно сопоставленный внутренний ID модуля. hasPermission(events.view) проверяется сервером; значения тела/query/заголовков не задают личность.',
     'Legacy-мост перечитывает active/directory_enabled из users, роли из user_roles, пересекает их с полномочиями хоста. SQL invitations ограничен user_id текущего viewer. Модель оставляет только allowlist полей приглашения/события; не отдаёт чужие ответы, ФИО или адреса.',
     'HTML list - фрагмент без html/head/body, общего меню и отдельного входа. Пустой список объясняет отсутствие персональных приглашений. Настоящие session-поля, AJAX и шаблонный API ЛК ещё неизвестны.'),
    ('Карточка, ответ и повторная проверка доступа', 'GET {basePath}/requests/{requestId}; POST {basePath}/invitations/{invitationId}/respond',
     'Доступ к карточке проверяется через собственное приглашение. Роль автора/администратора не заменяет персональное приглашение в студенческом разделе.',
     ['EventsController::detail', 'WorkspaceGateway::invitation', 'EventsController::respond', 'EventsModel::respond',
      'WorkspaceGateway::respond', 'WorkspaceGateway::verifiedViewer', 'command', 'respond', 'ModuleController::success'],
     'ID маршрута: 1..36 символов [A-Za-z0-9_-]. POST принимает action=accept/reserve/decline/withdraw, _csrf?, operationKey?; неизвестные поля 422. X-CSRF-Token/Idempotency-Key имеют приоритет над формой. CSRF проверяет хост, ключ формата/повтора - доменный сервис.',
     'WorkspaceGateway строит WorkspaceService с повторяемым resolver. command берёт прежнюю общую транзакционную блокировку и повторно получает актуальный доступ. Сохраняются запрет повторной записи после отказа, временные ограничения, резерв, автозамена и политика уведомлений.',
     'JSON {ok:true,redirect} либо HTTP303 на собственную карточку. Чужая/неприглашённая карточка 404. ModuleProblem и прежний ApiProblem превращаются в безопасный error; неожиданный сбой 503 без SQL/секретов. Нового способа регистрации/входа нет.'),
    ('Настройки внешнего lkstudent: сохранение без сети', 'GET/POST {basePath}/admin/source; events.manageSettings + CSRF для POST',
     'Это отдельный источник MySQL и отдельный приватный файл, а не смена собственной database.*. Авторизация выполняется до доступа к настройкам.',
     ['AdminController::index', 'AdminController::sourceInput', 'AdminController::save', 'ExternalSourceSettings::save',
      'SourceConfig::candidate', 'SourceConnectionFactory::assertAllowed', 'FileSettingsStore::update', 'SourceConfig::publicView'],
     'enabled/tls/clearPassword - bool; port - int 1..65535; host - IP/DNS без DSN-разделителей; database - 1..64 латинских знаков/цифр/_/$/дефисов; username - UTF-8 до 128 знаков. Пропуск сохраняет значение. null недопустим. password отсутствует/пустой сохраняет секрет; clearPassword=true явно удаляет. Неизвестные поля 422.',
     'Сохранение использует file lock + временный файл 0600 + atomic rename, каталог 0700. Включение требует полного конфига и серверной политики разрешений, но не открывает соединение. При выключенном источнике можно сохранить неполный черновик. Нельзя одновременно удалить и заменить пароль.',
     'Публичный DTO: enabled,host,port,database,username,tls,hasPassword. Пароля, пути файла, CA и allowlist в форме/JSON нет. Store заменяем реализацией SourceSettings; существующие users, роли, схемы и данные не меняются.'),
    ('Явная проверка кандидата подключения', 'POST {basePath}/admin/source/test; только нажатие уполномоченного администратора',
     'Кандидат берётся из текущих полей формы с сохранённым паролем при пустом поле; проверка не сохраняет настройки и допускает enabled=false.',
     ['AdminController::test', 'ExternalSourceSettings::test', 'SourceConfig::requireConnection', 'SourceConnectionFactory::connect',
      'SourceConnectionPolicy::assertAllowed', 'SourceConnectionPolicy::pdoOptions'],
     'Действуют те же строгие поля. На сервере allowedHosts=[] означает запрет любого адреса. tls=true требует заданного читаемого CA-файла и проверки сертификата; tls=false допускается только для явного loopback-исключения. localhost запрещён, чтобы PDO не выбрал socket и не проигнорировал порт.',
     'PDO: timeout 3 с, real prepares, запрет multi statements и LOCAL INFILE, utf8mb4. При TLS проверяется ненулевой Ssl_cipher. SELECT information_schema.COLUMNS проверяет id/group; SELECT id,group WHERE 1=0 проверяет доступ без чтения строк. MySQL hints ограничивают запросы; это не универсальный сетевой wall-clock timeout.',
     'Ответ содержит только ok/table/availableFields/missingOptionalFields/message и безопасный settings кандидата. Нет строк студентов/сырого PDO-текста. Для HTML сохраняются только безопасные поля; пароль всегда пуст в разметке. Реальный источник СВГУ этим тестом не проверялся.'),
    ('Read-only каталог с разными целями чтения', 'Только явно вызванный серверный StudentDirectory; публичных маршрутов каталога нет',
     'Репозиторий не импортирует людей, не назначает роли и не сопоставляет email/guid автоматически. Полномочия и цель чтения проверяет вызывающий серверный сценарий.',
     ['StudentDirectory::findReference', 'StudentDirectory::forGroup', 'StudentDirectory::emailForNotification',
      'StudentDirectory::reportIdentity', 'ExternalSourceSettings::enabledConfiguration'],
     'findReference(id): decimal ID 1..2147483647 -> {id:string,group:?string}|null. forGroup(group,limit=200): group 1..15, limit 1..500 -> список этих проекций. emailForNotification(id) -> проверенный email|null; reportIdentity(id) -> id/surname/name/patronymic|null. Нет SELECT* или скрытой полной выгрузки.',
     'Каждый метод читает только выбранные колонки lkstudent через отдельный SourceConnectionFactory. Выключенный источник отклоняет чтение. Доступ источника должен быть read-only; методы не содержат DML. Значения ФИО/email не копируются в users или локальное хранилище.',
     'id и guid не считаются идентичностью ЛК до подтверждения владельца движка. Отсутствие строки означает null/пустой список, а не удаление локального профиля. Групповой лимит не является согласованным механизмом полного экспорта.'),
]


def mvc_contracts(sty):
    """Показывает все входы/выходы новых портов и границы хоста в одной обзорной части."""
    out = [PageBreak(), heading('2.1. Текущий MVC-срез: кто чем владеет', 'mvc-contracts', sty, 1)]
    out.append(para('Независимый MVC-срез подготовлен 7 декабря. 9 декабря получен движок, для него добавлен отдельный нативный мост (следующий раздел). Порты и синтетический стенд сохраняются; доверенная личность/права требуют явного подключения владельцем. Реальной установки в ЛК ещё не было.', sty['body']))
    rows = [['Контракт / вход', 'Выход и ответственность']]
    rows += [
        ['ModuleFactory::compose(gateway, host, source, basePath, renderer=null)', 'EventsModule. Ни одного неявного подключения/входа. renderer=null выбирает собственный PhpRenderer, который выдаёт только partial.'],
        ['HostContext::viewer() / hasPermission(permission)', 'Свежий серверный viewer и bool права. Не ввод пользователя. events.view и events.manageSettings задаёт интегратор; неизвестное право запрещено.'],
        ['HostContext::csrfToken() / assertCsrf(token)', 'Текущий токен движка и void при успехе проверки. Модуль не создаёт/не очищает $_SESSION и не реализует второй CAS-login.'],
        ['EventsGateway::invitations() / invitation(requestId)', 'Только личные приглашения; отсутствие приглашения скрывает карточку (404), независимо от общего каталога.'],
        ['EventsGateway::respond(invitationId, input, operationKey)', 'Актуальное приглашение после общей транзакционной команды. Повторная проверка пользователя требуется также внутри блокировки.'],
        ['SourceSettings::publicSettings() / save(input) / test(input)', 'Публичный DTO без пароля; сохранение без сети; явный тест без сохранения. Реализацию хранения может заменить движок.'],
        ['Renderer::render(view, data)', 'HTML-строка собственного фрагмента. view выбирается только серверным allowlist; text/атрибуты экранируются по контексту.'],
        ['Request(method, input=[], params=[], headers=[])', 'Объект без чтения суперглобальных переменных. Разбор JSON/POST и ограничение размера тела выполняет адаптер маршрутизатора.'],
        ['Response(status, headers, body)', 'Значение для движка. html/json/redirect возвращают Content-Type и no-store; сам Response не выводит заголовки/тело.']]
    out.append(table(rows, [WIDTH*.43, WIDTH*.57], sty))
    out.append(para('Серверный адаптер WorkspaceGateway сохраняет прежние users/user_roles и бизнес-правила. Он отдельная зависимость с legacy bootstrap; ModuleFactory, контроллеры и источник настроек подключаются без глобального приложения. Вариант ID+группа пока является обсуждением, не миграцией.', sty['body']))
    out.append(para('examples/portal/compose.php возвращает closure(PDO moduleDb, HostContext host, array options, string publicRoot): ?EventsModule. moduleDb уже открыт и относится к своей БД; options - закрытая копия комментированного конфига; publicRoot - существующий корень публикуемых файлов. enabled=false даёт null. При явном включении необходим абсолютный settingsFile; фабрика связывает store/policy/settings/gateway, не выполняет запросов к внешней БД и сама не отправляет ответ.', sty['body']))
    out.append(para('Подключение JS и жизненный цикл', sty['h2']))
    out.append(para('Хост явно вызывает mount(root, {fetch?, navigate?}) из portal-events/index.js для своего data-events-module и вызывает cleanup/unmount(root) при закрытии вкладки. Повторный mount не удваивает события. Нет сканирования всего документа, изменения общего меню, автозапуска CAS или перезаписи глобальных стилей.', sty['body']))
    out.append(para('Собственные POST-формы работают без JS: согласованный action и CSRF, ответ 303 либо HTML. JS добавляет JSON fetch того же origin, блокирует только кнопки этой формы, запрещает внешние/чужие пути и отменяет текущие запросы при unmount. Текст статуса выводится textContent. Автоповторов нет; operationKey остаётся тем же для данной команды.', sty['body']))
    out.append(para('Что не является готовым контрактом 1С', sty['h2']))
    out.append(para('Приглашения должны поступать из отдельного плагина «1С:Университет ПРОФ» без изменения типовой конфигурации. Не известны тип расширения/обработки, метаданные, пакет адресатов, внешние ID, отзыв/обновление приглашения, транспорт и права сервисного пользователя. Старый POST создания заявки и BSL-hook описывают прежний прототип. Их нельзя включать как окончательный приёмник приглашений.', sty['body']))
    out.append(para('tests/portal/serve.php и fixture.php создают только локальную имитацию оболочки/пользователя. Заголовки/параметры синтетического стенда не переносятся в реальный движок. Пример iup.svgu.local.zip помогает понять MVC-стиль, но не разрешает угадывать session-поля, правила маршрутизации или встроенные вкладки ЛК.', sty['body']))
    return out
