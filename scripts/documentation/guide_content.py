"""Содержательные разделы руководства; цепочки связаны с автоматически извлечёнными контрактами."""
from collections import defaultdict
from html import escape
from reportlab.platypus import Spacer, PageBreak
from guide_chains import CHAINS
from guide_mvc import MVC_CHAINS, mvc_contracts
from guide_native import native_contracts
from guide_onec import onec_contracts, bsl_reference
from guide_render import WIDTH, anchor, heading, para, table, toc
from guide_reference import php_reference, js_reference, js_entry


def cover(catalog, sty):
    """Объясняет состояние адаптеров и границы документа до подробных справочников."""
    out = [Spacer(1, 52), para('ПОКЕМОН', sty['title']), para('РУКОВОДСТВО РАЗРАБОТЧИКА', sty['h1']),
           para('Ветка sdo / MVC-раздел существующего ЛК', sty['h2']), Spacer(1, 18)]
    for text in [
        'От первой HTTP-точки до изменений в БД, очередей и возвращаемого результата. Полные входы и выходы именованных функций включены в справочники.',
        'Состояние: 10 декабря 2026. Получены исходники ЛК и DDL. Добавлены наши маршруты/контроллер/представление; исходные файлы движка не изменены. Native Router/View проверены с синтетической личностью. Настоящие callbacks и подключения ещё согласуются; main/VPS не менялись.',
        'app/modules/events содержит framework-independent ModuleFactory/EventsModule, порты хоста, контроллеры, модель и фрагменты. Вход, сессия и оболочка принадлежат ЛК. Доверенные callbacks личности/прав подключает владелец; собственный CSRF модуля изолирован. Отдельный CAS-вход автоматически не включается.',
        'Источник приглашений - внешняя обработка «1С:Университет ПРОФ» без изменения типовой конфигурации. Четыре формы: Main создаёт, Reports показывает плоский личный список, RequestCard открывает самостоятельную карточку, Edit меняет разрешённые поля. Текущие UUID/ФИО, свои результаты и direct-приглашения проверяются нашим teacherAPI. Native сборка и отдельный ObjectModule smoke23 пройдены; полный UI-проход финальных форм и Windows ПРОФ ещё не подтверждены.',
        'Настройки внешней MySQL/lkstudent отделены от собственной БД. Источник выключен, allowlist пуст. Миграции 015-018 добавляют отдельные связи авторов 1С и студентов, nullable email и direct. Разрешённый CLI читает минимальный roster по zachetka; привязки по guid/email нет.',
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
        ['«1С:Университет ПРОФ»', 'Собственная EPF, server-to-server POST JSON schemaVersion=1; типовая конфигурация не меняется', 'Новый teacherAPI создаёт direct-приглашения; автор source+UUID и ФИО, отдельная таблица связи'],
        ['Студент / админ', 'MVC-фрагменты + собственные POST/JSON; session и CSRF движка', 'Native: только свои приглашения; настройки источников только закрытыми файлами и CLI']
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
    out.append(para('Нативный пример: config/modules/svgu.example.php. Свой config-location.php указывает приватную копию вне web-root. Router/View изучены; callbacks личности, прав и готовности layout предоставляет владелец. Независимый ModuleFactory сохраняется для тестов и иных движков. Прежние config/sdo.example.php, config/integrations/sdo.example.php и POKEMON_CONFIG относятся к локальной самостоятельной среде, не автоматически к движку вуза.', sty['body']))
    rows = [['Параметры', 'Назначение и обязательное решение']]
    rows += [['enabled / basePath / assets', 'По умолчанию выключено; prefix /events - пример. Хост явно регистрирует controller/routes и mount/unmount.'],
             ['HostContext (отдельный аргумент)', 'viewer/csrfToken/assertCsrf/hasPermission и явное соответствие ID задаёт серверный адаптер, а не поля конфига/браузера.'],
             ['profiles.students.settingsFile / allowedHosts', 'Native svgu: закрытый путь вне web-root и точный allowlist=[]; источник включается отдельно. externalStudents относится к независимому MVC-порту, не заменяет native profiles.'],
             ['profiles.students.caFile / allowPlaintextLoopback', 'Native источник: CA только сервера; TLS с проверкой сертификата. Plaintext исключение выключено и допускается только для loopback-стенда.'],
             ['portal.mode / database.*', 'Прежняя локальная среда sdo с отдельной БД на 13327; не внешняя lkstudent.'],
             ['directory.provider / endpoint / token', 'Устойчивое имя источника и утверждённая read-only JSON-выгрузка центрального каталога. Название/продукт и способ авторизации подтверждает вуз.'],
             ['directory.maxBytes / timeout', 'Предел ответа 2 MiB и ожидание 15 секунд; redirect запрещён. Изменять осознанно после оценки объёма.'],
             ['onec.source / groupProvider / provisionPolicy / token', 'source задаёт пространство UUID авторов; groupProvider - каталог групп. admitted-platform-users допускает текущих пользователей обработки; Bearer аутентифицирует сервер 1С, который сообщает UUID/FullName.'],
             ['cas.enabled / serverUrl / serviceUrl / provider', 'CAS подтверждён, параметры ещё согласуются. serviceUrl - точный зарегистрированный callback. provider связывает principal с существующим внешним логином. По умолчанию выключено.'],
             ['mail.* / dailyLimit', 'Согласованное SMTP-реле, TLS, логин/пароль приложения; mail.dailyLimit=null снимает прикладную квоту для университетского SMTP; отсутствующее поле сохраняет300 для прежнего профиля Яндекса. Очередь/защита от повторов сохраняются.'],
             ['max.enabled / profileLinkingEnabled / botToken / caFile', 'Отправка и привязка полностью выключены в целевой поставке; нет автоматического перевода прежнего канала на email.'],
             ['allowLoopbackHttp', 'Исключение только для изолированных fake-протокольных тестов на 127.0.0.1/::1. Не разрешает внешний открытый HTTP.']]
    out.append(table(rows, [WIDTH*.42, WIDTH*.58], sty))
    out += [PageBreak(), para('Нужно получить до реального подключения', sty['h2'])]
    for text in [
        '1. Движок получен и native Router/View проверены. Нужны серверные callbacks подтверждённой личности/полномочий и контекст layout; существующий вход не заменяется.',
        '2. Доверенный номер zachetka из текущей личности ЛК и его local mapping; read-only MySQL/TLS/allowlist, политика минимальной проекции и схема источника расписания.',
        '3. Релиз платформы/ПРОФ, тип клиента и допуск к внешней обработке. Проверка форм, текущих UUID/FullName и нашего контракта в целевой среде.',
        '4. Отдельная БД модуля, закрытые конфиги сервиса, университетский SMTP и проверка внедрения. Настройки источников задаются файлами, не нативной admin-страницей.'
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
    out.append(para('Последние завершённые прогоны 9 декабря перечислены отдельно по границам. Результаты разных наборов не суммируются в одно число тестов проекта. Только синтетическая *_test БД, fake-транспорты и loopback; реального вузовского входа, SMTP/MAX или пилота эти результаты не доказывают.', sty['body']))
    out.append(table([['Последний выполненный набор', 'PASS'], ['Backend HTTP/БД / institutional HTTP', '1225 / 106'],
        ['Teacher API после onlyFree', '317'], ['Источник групп/состава: unit / native DB', '38 / 46'],
        ['Контакт источника / nullable email', '39'], ['Почта: finite / unlimited-transition / pure', '69 / 23 / 28'],
        ['SMTP/TLS loopback', '177'], ['JavaScript', '130'], ['Native ObjectModule / toolchain', '23 / 8']], [WIDTH*.76, WIDTH*.24], sty))
    out.append(para('Исторический ранний срез декомпозиции содержал 2522 проверки прежних доменных сценариев на peopleproject_sdo_core_test. Старые числа 25 представлений и 126 JS относились к другим частичным срезам; они не являются последней сводкой текущей версии. Ни один прошлый браузерный просмотр не объявляется полной приёмкой окончательных четырёх форм 1С.', sty['body']))
    out.append(para('Публичная EPF с четырьмя формами прошла native import/reverse dump. Отдельная private smoke-копия ObjectModule прошла 23 проверки: 11 mock-вызовов, одно создание и один повтор. Самопроверка не равна пользовательским кликам по Main/Reports/RequestCard/Edit. Реальная регистрация БСП, разрешения закрытого файла/HTTPS и Windows ПРОФ остаются задачей владельца среды.', sty['body']))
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
            ('1С: REST-интерфейс', 'https://v8.1c.ru/platforma/rest-interfeys/'),
            ('ITS: ручные сведения регистрации внешней обработки', 'https://its.1c.ru/db/content/metod8dev/src/developers/dataexchange/esb/i8105998.htm'),
            ('БСП: подключение и права дополнительных обработок', 'https://kb.1ci.com/1C_Standard_Subsystems_Library/Guides/1C_Standard_Subsystems_Developer_Guide/Chapter_2._Library_integration_guide/'),
            ('EDT: модель InputField и локализованные форматы', 'https://edt.1c.ru/dev/edt/2025.2/apidocs/com/_1c/g5/v8/dt/form/model/InputFieldExtInfo.html')]
    out = [PageBreak(), heading('Источники и границы подтверждения', 'sources', sty)]
    out.append(para('Описание основано на исходниках sdo, уточнениях пользователя, приватном аудите движка/DDL и выполненных синтетических проверках 9 декабря 2026. Регистрация и форматы дополнительно сверялись с официальными материалами БСП/EDT и установленной справкой 1С. CAS и «1С:Университет ПРОФ» подтверждены пользователем; это не подтверждает конкретный релиз, API, полномочия или адреса вуза. Доверенная личность, реальные подключения и целевая приёмка ещё требуют владельца среды.', sty['body']))
    for title, url in refs:
        out.append(para('<a href="' + url + '"><u>' + escape(title) + '</u></a><br/>' + escape(url), sty['body'], True))
    out.append(para('Сопутствующая карта БД: output/pdf/Карта базы данных.pdf. Примеры обмена находятся в examples/sdo. Здесь не публикуются фактические данные студентов и преподавателей.', sty['body']))
    return out


def guide_story(catalog, sty):
    """Создаёт завершённый документ с оглавлением, цепочками и полными справочниками."""
    story = cover(catalog, sty)
    story += [PageBreak(), para('Содержание', sty['h1']), toc(sty)]
    story += overview(catalog, sty) + configuration(sty) + mvc_contracts(sty) + native_contracts(sty) + onec_contracts(catalog, sty) + chain_story(catalog, sty)
    story += browser_chains(catalog, sty) + verification(sty)
    story += php_reference(catalog['php'], sty) + js_reference(catalog['javascript'], sty)
    story += python_reference(catalog['python'], sty) + bsl_reference(catalog, sty) + sources(sty)
    return story
