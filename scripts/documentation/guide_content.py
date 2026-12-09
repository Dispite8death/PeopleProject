"""Содержательные разделы руководства; цепочки связаны с автоматически извлечёнными контрактами."""
from collections import defaultdict
from html import escape
from reportlab.platypus import Spacer, PageBreak
from guide_chains import CHAINS
from guide_mvc import MVC_CHAINS, mvc_contracts
from guide_native import native_contracts
from guide_render import WIDTH, anchor, heading, para, table, toc
from guide_reference import php_reference, js_reference, js_entry


def cover(catalog, sty):
    """Объясняет состояние адаптеров и границы документа до подробных справочников."""
    out = [Spacer(1, 52), para('ПОКЕМОН', sty['title']), para('РУКОВОДСТВО РАЗРАБОТЧИКА', sty['h1']),
           para('Ветка sdo / MVC-раздел существующего ЛК', sty['h2']), Spacer(1, 18)]
    for text in [
        'От первой HTTP-точки до изменений в БД, очередей и возвращаемого результата. Полные входы и выходы именованных функций включены в справочники.',
        'Состояние: 9 декабря 2026. Получены исходники ЛК и DDL. Добавлены наши маршруты/контроллер/представление; исходные файлы движка не изменены. Native Router/View проверены с синтетической личностью. Настоящие callbacks и подключения ещё согласуются; main/VPS не менялись.',
        'app/modules/events содержит framework-independent ModuleFactory/EventsModule, порты хоста, контроллеры, модель и фрагменты. Вход, сессия и оболочка принадлежат ЛК. Доверенные callbacks личности/прав подключает владелец; собственный CSRF модуля изолирован. Отдельный CAS-вход автоматически не включается.',
        'Источник приглашений - отдельный плагин «1С:Университет ПРОФ» без изменения типовой конфигурации. Пакет, транспорт, метаданные и связь внешних ID ещё не согласованы. Прежний HTTP POST создания заявки и BSL-hook - прототип старого договора, не готовый приёмник приглашений.',
        'Настройки внешней MySQL/lkstudent отделены от собственной БД. Источник выключен, allowlist пуст. Схемы БД не менялись; ID-only миграции, копирования людей и автоматической привязки по guid/email нет.',
        'Документ не содержит действующих паролей, Bearer-токенов, ссылок активации, персональных выгрузок и слепков БД.'
    ]:
        out.append(para(text, sty['body']))
    out.append(para(f"Каталог: PHP - {len(catalog['php'])}; JavaScript - {len(catalog['javascript'])}; Python локальных утилит - {len(catalog['python'])}.", sty['small']))
    return out


def overview(catalog, sty):
    """Показывает границы ответственности, запуск и расположение механик."""
    out = [PageBreak(), heading('1. Карта решения и правила чтения', 'overview', sty)]
    out.append(para('В актуальном MVC-срезе вход уже выполнен движком ЛК. Он передаёт серверную личность и явно сопоставленный внутренний users.id через HostContext. CAS остаётся технологией общего входа университета; это не основание подключать ещё один login или угадывать session-поля. Старые самостоятельные API и синхронизация сохранены как существующие механики, но не объявляются API настоящего ЛК.', sty['body']))
    out.append(table([
        ['Источник', 'Граница обмена', 'Локальная проекция'],
        ['Движок ЛК', 'Native MVC-мост + HostContext; Router/View проверены, callback личности/прав ещё согласуется', 'Явное сопоставление с текущими users/user_roles; сессию ведёт хост'],
        ['Внешняя MySQL', 'Отдельный SourceSettings + закрытый файл; default-deny сеть', 'lkstudent - справочный read-only источник; проекции id/group, отдельно ФИО/email'],
        ['«1С:Университет ПРОФ»', 'Отдельный плагин, не меняющий типовую конфигурацию; новый пакет ещё неизвестен', 'Персональные приглашения; прежний POST создания заявки не окончательный договор'],
        ['Студент / админ', 'MVC-фрагменты + собственные POST/JSON; session и CSRF движка', 'Только свои приглашения / разрешённые настройки источника']
    ], [WIDTH*.23, WIDTH*.39, WIDTH*.38], sty))
    out.append(para('Каждая цепочка ниже указывает адрес/триггер, вход, путь функций, чтение/запись и результат. Подчёркнутое имя функции ведёт к её полному PHPDoc. В справочнике traits обозначают фактический файл метода WorkspaceService. Наличие прямого SQL отмечается отдельно; transitive-эффекты описаны цепочкой.', sty['body']))
    out.append(para('Платформа', sty['h2']))
    evidence = catalog['dependencyEvidence']
    out.append(para(f"Локально проверен PHP 8.5.13; composer platform требует {evidence['phpConstraint']}. Composer runtime-пакетов: {evidence['composerPackages']}, dev-пакетов: {evidence['composerDevPackages']}; npm runtime-зависимостей: {evidence['npmRuntimeDependencies']}. Это не отменяет обновлений PHP, OpenSSL, MariaDB и сопровождения собственного протокольного кода.", sty['body']))
    out.append(para('Проверка: bash scripts/php.sh -v; расширения -m. Нужны PDO/pdo_mysql, mbstring, OpenSSL, ctype, session, JSON и DOM. JS работает как собственные ESM-модули/локальная сборка; Node нужен сборщику и тестам, а не отдельному серверу Haraka.', sty['body']))
    out.append(para('Расположение', sty['h2']))
    rows = [['Путь', 'Ответственность']]
    rows += [['app/modules/events/', 'Текущий MVC-срез: composition root, Contracts, Controllers, Models, Http, Infrastructure и Views.'],
             ['config/modules/events.example.php', 'Серверные точки подключения: basePath, assets, приватный источник; всё выключено. HostContext передаётся отдельно.'],
             ['examples/portal/compose.php', 'Вызываемая хостом closure(moduleDb,host,options,publicRoot): ?EventsModule. Не запускается самостоятельно.'],
             ['public/assets/js/portal-events/', 'Явный mount/unmount собственного контейнера, progressive enhancement POST-форм.'],
             ['app/http/', 'Прежнее самостоятельное JSON-ядро; не bootstrap настоящего ЛК.'], ['app/backend/workspace/', 'Создание, согласования, приглашения, резерв и представления.'],
             ['app/backend/schedule/', 'Документы расписаний, нормализация, импорт и вычисление доступности.'],
             ['app/integrations/', 'Нейтральный справочник, выключенный CAS и HTTP-приёмник 1С.'],
             ['app/backend/mail/ и email-*', 'SMTP, очередь, квота и админские команды.'],
             ['app/backend/max-* и max-ui/', 'Привязки, callback, актуальные кнопки и доставка.'],
             ['public/assets/js/', 'Состояние интерфейса, формы, HTTP-клиент, расписания и отчёты.'],
             ['scripts/sdo/', 'Отдельный локальный запуск, БД, CLI справочника.'],
             ['docs/sdo/code-map.json', 'Обновляемый каталог сигнатур, комментариев и прямых зависимостей.']]
    out.append(table(rows, [WIDTH*.4, WIDTH*.6], sty))
    return out


def configuration(sty):
    """Описывает только имена публичных настроек, не раскрывая приватные значения."""
    out = [PageBreak(), heading('2. Настройка и договорённости с вузом', 'configuration', sty)]
    out.append(para('Актуальный MVC-пример: config/modules/events.example.php. Это декларация без автозапуска. Хост передаёт готовые порты в ModuleFactory::compose; конкретный config loader, router и hooks ЛК ещё неизвестны. Прежние config/sdo.example.php, config/integrations/sdo.example.php и POKEMON_CONFIG относятся к локальной самостоятельной среде, не автоматически к движку вуза.', sty['body']))
    rows = [['Параметры', 'Назначение и обязательное решение']]
    rows += [['enabled / basePath / assets', 'По умолчанию выключено; prefix /events - пример. Хост явно регистрирует controller/routes и mount/unmount.'],
             ['HostContext (отдельный аргумент)', 'viewer/csrfToken/assertCsrf/hasPermission и явное соответствие ID задаёт серверный адаптер, а не поля конфига/браузера.'],
             ['externalStudents.settingsFile / allowedHosts', 'Серверный закрытый путь вне web root и точный allowlist=[]; оба не редактируются произвольным HTTP-вводом.'],
             ['externalStudents.caFile / allowPlaintextLoopback', 'CA только сервера; TLS с проверкой сертификата. Plaintext исключение выключено, допускается только loopback-стенд.'],
             ['portal.mode / database.*', 'Прежняя локальная среда sdo с отдельной БД на 13327; не внешняя lkstudent.'],
             ['directory.provider / endpoint / token', 'Устойчивое имя источника и утверждённая read-only JSON-выгрузка центрального каталога. Название/продукт и способ авторизации подтверждает вуз.'],
             ['directory.maxBytes / timeout', 'Предел ответа 2 MiB и ожидание 15 секунд; redirect запрещён. Изменять осознанно после оценки объёма.'],
             ['onec.source / authorProvider / token', 'Отдельный источник заявок; authorProvider согласуется с каталогом людей. Bearer аутентифицирует сервер, а личность преподавателя проверяет сервер 1С.'],
             ['cas.enabled / serverUrl / serviceUrl / provider', 'CAS подтверждён, параметры ещё согласуются. serviceUrl - точный зарегистрированный callback. provider связывает principal с существующим внешним логином. По умолчанию выключено.'],
             ['mail.* / dailyLimit', 'Согласованное SMTP-реле, TLS, логин/пароль приложения; лимит 1..300 в скользящих 24 часах. По умолчанию выключено.'],
             ['max.enabled / botToken / webhookSecret / caFile', 'Секреты на сервере; по умолчанию выключено. Webhook проверяет отдельный секрет, polling запускается отдельным worker.'],
             ['allowLoopbackHttp', 'Исключение только для изолированных fake-протокольных тестов на 127.0.0.1/::1. Не разрешает внешний открытый HTTP.']]
    out.append(table(rows, [WIDTH*.42, WIDTH*.58], sty))
    out += [PageBreak(), para('Нужно получить до реального подключения', sty['h2'])]
    for text in [
        '1. Обезличенный движок ЛК: базовый контроллер, router/menu, шаблоны и hooks открытия/закрытия раздела. Серверный способ получить личность, актуальные полномочия и существующий CSRF.',
        '2. Связь host identity с users.id, lkstudent.id и guid; смысл group и внешних ID. Read-only доступ к MySQL, допустимые поля/цели и условия защиты персональных данных. Из DDL эта семантика не следует.',
        '3. Релиз/метаданные «1С:Университет ПРОФ», допустимый вид плагина без изменения типовой конфигурации, пример пакета приглашений, адресатов, повторов, изменений/отзыва и серверной аутентификации.',
        '4. Согласованное размещение модуля/собственной БД, уведомления и SMTP-реле. Не выполнять загрузку ПДн, импорт, включение CAS или использование прежнего POST до утверждения этих границ.'
    ]:
        out.append(para(text, sty['body']))
    return out


def chain_story(catalog, sty):
    """Связывает каждое описание сценария с реальными символами и полными контрактами."""
    out = [PageBreak(), heading('3. Полные цепочки функций', 'chains', sty)]
    by_name = defaultdict(list)
    for symbol in catalog['php']:
        by_name[symbol['name']].append(symbol)
    for number, item in enumerate(MVC_CHAINS + CHAINS, 1):
        title, entry, intro, names, inputs, database, result = item
        out += [heading(f'3.{number}. {title}', 'chain-' + str(number), sty, 1), para(entry, sty['code']), para(intro, sty['body'])]
        if number > len(MVC_CHAINS):
            out.append(para('Существующая самостоятельная платформа/доменная механика. Её URL, bootstrap, CAS и прежний обмен 1С не являются договором подключения настоящего ЛК. Актуальные порты MVC приведены в первых шести цепочках.', sty['small']))
        for label, value in [('Вход и проверки', inputs), ('Данные и эффекты', database), ('Результат и ограничения', result)]:
            out.append(para('<b>' + label + '.</b> ' + escape(value), sty['body'], True))
        if not names:
            continue
        rows = [['Порядок / функция', 'Где / проверяемая ответственность']]
        for index, name in enumerate(names, 1):
            candidates = [s for s in catalog['php'] if s['symbol'] == name] if '::' in name else by_name.get(name, [])
            if not candidates:
                raise ValueError('Цепочка ссылается на отсутствующую функцию: ' + name)
            symbol = candidates[0]
            link = '<a href="#' + anchor(symbol) + '"><u>' + escape(symbol['symbol']) + '</u></a>'
            purpose = symbol['summary'].split('\n')[0]
            rows.append([para(str(index) + '. ' + link, sty['small'], True), symbol['file'] + ':' + str(symbol['line']) + '\n' + purpose])
        out.append(table(rows, [WIDTH*.35, WIDTH*.65], sty))
    return out


def browser_chains(catalog, sty):
    """Дополняет серверные цепочки реальным frontend-маршрутом и точками регистрации."""
    out = [PageBreak(), heading('4. Как интерфейс доходит до API', 'browser-chains', sty)]
    for index, chain in enumerate(catalog['frontendChains'], 1):
        out.append(heading(chain['name'], 'browser-chain-' + str(index), sty, 1))
        for index, step in enumerate(chain['steps'], 1):
            out.append(para(str(index) + '. ' + step, sty['list']))
    return out


def verification(sty):
    """Отделяет выполненную регрессию от реального вузовского подключения."""
    out = [PageBreak(), heading('5. Проверка и сопровождение', 'verification', sty)]
    out.append(para('На PHP 8.5.13 в отдельной peopleproject_sdo_core_test пройдены 2522 проверки прежних доменных сценариев. Это проверка сохранения бизнес-правил после декомпозиции, а не результат реального входа в университетскую систему.', sty['body']))
    out.append(table([['Набор', 'Проверок'], ['HTTP/БД, конкурентность и миграции', '1225'],
        ['Расписание: чистые / БД / сервис', '68 / 19 / 11'], ['Почта: выключенный канал / очередь / админка / квота', '4 / 89 / 104 / 57'],
        ['MAX: связь/доставка и callback', '209 / 404'], ['Политика уведомлений', '262'], ['Профили участия', '70']], [WIDTH*.76, WIDTH*.24], sty))
    out.append(para('Дополнительно основной агент проверяет новые институциональные протоколы и локальный запуск. Их окончательные результаты фиксируются в сопровождающих документах ветки; не подменяем их результатами старого набора. Все регрессии очередей использовали fake-транспорты без настоящей рассылки.', sty['body']))
    out.append(para('Новый MVC-срез: 60 проверок ядра, 19 независимой сборки, 25 PHP-представлений, 46 source unit с fake PDO, 18 source DB в локальной синтетической *_test БД и 28 loopback HTTP; npm - 126 проверок, включая 11 новых lifecycle-cases. Прежний backend-http - 1225 PASS после добавления resolver и строгой проверки флагов доступа. Браузером проверены личная карточка, ответ через JS и административная форма. Итоги сообщены ответственными агентами; это не испытания настоящего ЛК, реального university TLS или реальных пользователей.', sty['body']))
    out.append(para('Обновление документа', sty['h2']))
    out.append(para('После изменений обновите frontend-map через scripts/documentation/frontend-map.cjs, затем scripts/documentation/guide.py подходящим Python с ReportLab. --catalog-only обновляет code-map и MVC-часть backend-map. PHP-каталог извлекается token_get_all без загрузки приложения/БД/приватных настроек. database_pdf.py читает только сохранённые безопасные metadata схемы и справочный DDL. После сборки PDF требуется рендер и визуальная проверка.', sty['body']))
    out.append(para('На другом компьютере', sty['h2']))
    out.append(para('Локальный Linux-бинарник PHP и .local не переносятся как готовая macOS-среда. На MacBook устанавливают совместимую PHP 8.5/MariaDB, выбирают интерпретатор и путь сервера БД, затем отдельный setup/run. Пошаговые актуальные правила передачи: docs/sdo/CODEX-HANDOFF.md и AGENTS.md. Действующие секреты берутся только из согласованного защищённого канала.', sty['body']))
    out.append(para('Для явного выбора используются POKEMON_PHP_BIN, POKEMON_MARIADB_PREFIX и при необходимости POKEMON_SDO_HTTP_PORT. MariaDB запускается своим процессом с отдельным каталогом данных; существующая системная БД и brew services не используются. Файл локального доступа .local/sdo/admin-access.json содержит секрет и в документацию не копируется.', sty['body']))
    return out


def python_reference(symbols, sty):
    """Добавляет функции локального запуска и синхронизации из AST/docstrings."""
    out = [PageBreak(), heading('Справочник Python: локальная среда SDO', 'python-reference', sty)]
    for symbol in symbols:
        out.append(para(symbol['file'], sty['small']))
        out.extend(js_entry(symbol, sty))
    return out


def sources(sty):
    """Разделяет подтверждение технологий со слов пользователя и описание протоколов."""
    refs = [('PHP 8.5 и стандартные расширения', 'https://www.php.net/releases/8.5/en.php'),
            ('PHP: PDO prepared statements', 'https://www.php.net/manual/en/pdo.prepared-statements.php'),
            ('Apereo: CAS2 protocol specification', 'https://apereo.github.io/cas/8.0.x/protocol/CAS-Protocol-V2-Specification.html'),
            ('1С: HTTP-сервисы', 'https://v8.1c.ru/platforma/http-servisy/'),
            ('1С: JSON', 'https://v8.1c.ru/platforma/json/'),
            ('1С: REST-интерфейс', 'https://v8.1c.ru/platforma/rest-interfeys/')]
    out = [PageBreak(), heading('Источники и границы подтверждения', 'sources', sty)]
    out.append(para('Описание основано на исходниках sdo, уточнениях пользователя и приватном аудите полученного движка/DDL 9 декабря 2026. Доверенная личность, реальные подключения и плагин ПРОФ ещё требуют согласования. CAS и «1С:Университет ПРОФ» подтверждены со слов пользователя6 декабря. Материалы ниже - общие протоколы, не доказательство конкретных API/параметров вуза. Ссылки сохранены из версии6 декабря; новых внешних проверок этой сборкой не выполнялось.', sty['body']))
    for title, url in refs:
        out.append(para('<a href="' + url + '"><u>' + escape(title) + '</u></a><br/>' + escape(url), sty['body'], True))
    out.append(para('Сопутствующая карта БД: output/pdf/sdo-database-map.pdf. Примеры обмена находятся в examples/sdo. Здесь не публикуются фактические данные студентов и преподавателей.', sty['body']))
    return out


def guide_story(catalog, sty):
    """Создаёт завершённый документ с оглавлением, цепочками и полными справочниками."""
    story = cover(catalog, sty)
    story += [PageBreak(), para('Содержание', sty['h1']), toc(sty)]
    story += overview(catalog, sty) + configuration(sty) + mvc_contracts(sty) + native_contracts(sty) + chain_story(catalog, sty)
    story += browser_chains(catalog, sty) + verification(sty)
    story += php_reference(catalog['php'], sty) + js_reference(catalog['javascript'], sty)
    story += python_reference(catalog['python'], sty) + sources(sty)
    return story
