"""Содержательные разделы руководства; цепочки связаны с автоматически извлечёнными контрактами."""
from collections import defaultdict
from html import escape
from reportlab.platypus import Spacer, PageBreak
from guide_chains import CHAINS
from guide_render import WIDTH, anchor, heading, para, table, toc
from guide_reference import php_reference, js_reference, js_entry


def cover(catalog, sty):
    """Объясняет состояние адаптеров и границы документа до подробных справочников."""
    out = [Spacer(1, 52), para('ПОКЕМОН', sty['title']), para('РУКОВОДСТВО РАЗРАБОТЧИКА', sty['h1']),
           para('Ветка sdo / локальная институциональная интеграция', sty['h2']), Spacer(1, 18)]
    for text in [
        'От первой HTTP-точки до изменений в БД, очередей и возвращаемого результата. Полные входы и выходы именованных функций включены в справочники.',
        'Состояние: 6 декабря 2026. Ветка sdo сохраняет отдельную БД приложения. Производственный сайт и инфраструктура VPS этим документом не объявляются перенастроенными.',
        'По сообщению пользователя от 6 декабря 2026 Копченко подтвердил CAS для единого входа и «1С:Университет ПРОФ». Версия CAS, URL/service, principal/атрибуты, API центрального каталога и метаданные 1С ещё не согласованы. Адаптеры выключены по умолчанию.',
        'Наличие CAS не определяет место хранения учёток и не предоставляет само по себе API полного каталога. PHP-приёмник создания заявок 1С реализован; реального подключения пока нет. Два hook в BSL требуют адаптации к метаданным «1С:Университет ПРОФ».',
        'Документ не содержит действующих паролей, Bearer-токенов, ссылок активации, персональных выгрузок и слепков БД.'
    ]:
        out.append(para(text, sty['body']))
    out.append(para(f"Каталог: PHP - {len(catalog['php'])}; JavaScript - {len(catalog['javascript'])}; Python локальных утилит - {len(catalog['python'])}.", sty['small']))
    return out


def overview(catalog, sty):
    """Показывает границы ответственности, запуск и расположение механик."""
    out = [PageBreak(), heading('1. Карта решения и правила чтения', 'overview', sty)]
    out.append(para('Учётки не считаем записями самой 1С. В 1С и других ИС заполняют сведения; общий каталог и его API пока уточняются. Подтверждённый CAS проверяет личность, но не определяет хранение учёток или выгрузку. Поэтому каталог, вход и подача заявок разделены.', sty['body']))
    out.append(table([
        ['Источник', 'Граница обмена', 'Локальная проекция'],
        ['1С и другие ИС', 'Центральный каталог учёток; endpoint/продукт уточняются', 'directory_* -> users / user_roles / group_memberships'],
        ['Единый вход CAS', 'CAS подтверждён; версия/URL ещё уточняются. Адаптер выключен', 'Проверенная личность -> существующая привязка -> локальные роли/сессия'],
        ['«1С:Университет ПРОФ»', 'TLS + Bearer + устойчивые внешние ID; метаданные формы ещё неизвестны', 'integration_* -> requests -> согласования -> приглашения'],
        ['Студент / куратор / админ', 'Браузерный JSON API, CSRF и сессия', 'Бизнес-правила -> БД -> единственный выбранный канал']
    ], [WIDTH*.23, WIDTH*.39, WIDTH*.38], sty))
    out.append(para('Каждая цепочка ниже указывает адрес/триггер, вход, путь функций, чтение/запись и результат. Подчёркнутое имя функции ведёт к её полному PHPDoc. В справочнике traits обозначают фактический файл метода WorkspaceService. Наличие прямого SQL отмечается отдельно; transitive-эффекты описаны цепочкой.', sty['body']))
    out.append(para('Платформа', sty['h2']))
    evidence = catalog['dependencyEvidence']
    out.append(para(f"Локально проверен PHP 8.5.13; composer platform требует {evidence['phpConstraint']}. Composer runtime-пакетов: {evidence['composerPackages']}, dev-пакетов: {evidence['composerDevPackages']}; npm runtime-зависимостей: {evidence['npmRuntimeDependencies']}. Это не отменяет обновлений PHP, OpenSSL, MariaDB и сопровождения собственного протокольного кода.", sty['body']))
    out.append(para('Проверка: bash scripts/php.sh -v; расширения -m. Нужны PDO/pdo_mysql, mbstring, OpenSSL, ctype, session, JSON и DOM. JS работает как собственные ESM-модули/локальная сборка; Node нужен сборщику и тестам, а не отдельному серверу Haraka.', sty['body']))
    out.append(para('Расположение', sty['h2']))
    rows = [['Путь', 'Ответственность']]
    rows += [['app/http/', 'JSON-ядро, входы и маршрутизация.'], ['app/backend/workspace/', 'Создание, согласования, приглашения, резерв и представления.'],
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
    out.append(para('Примеры: config/sdo.example.php и config/integrations/sdo.example.php. Доверенный приватный файл выбирается POKEMON_CONFIG, права 0600. Копировать действующие настройки в Git или PDF нельзя. Переменные окружения подставляют секреты в конфигурацию процесса.', sty['body']))
    rows = [['Параметры', 'Назначение и обязательное решение']]
    rows += [['portal.mode / database.*', 'sdo, отдельная БД; локальный пример 13327. Университетскую БД паролей приложение не открывает.'],
             ['directory.provider / endpoint / token', 'Устойчивое имя источника и утверждённая read-only JSON-выгрузка центрального каталога. Название/продукт и способ авторизации подтверждает вуз.'],
             ['directory.maxBytes / timeout', 'Предел ответа 2 MiB и ожидание 15 секунд; redirect запрещён. Изменять осознанно после оценки объёма.'],
             ['onec.source / authorProvider / token', 'Отдельный источник заявок; authorProvider согласуется с каталогом людей. Bearer аутентифицирует сервер, а личность преподавателя проверяет сервер 1С.'],
             ['cas.enabled / serverUrl / serviceUrl / provider', 'CAS подтверждён, параметры ещё согласуются. serviceUrl - точный зарегистрированный callback. provider связывает principal с существующим внешним логином. По умолчанию выключено.'],
             ['mail.* / dailyLimit', 'Согласованное SMTP-реле, TLS, логин/пароль приложения; лимит 1..300 в скользящих 24 часах. По умолчанию выключено.'],
             ['max.enabled / botToken / webhookSecret / caFile', 'Секреты на сервере; по умолчанию выключено. Webhook проверяет отдельный секрет, polling запускается отдельным worker.'],
             ['allowLoopbackHttp', 'Исключение только для изолированных fake-протокольных тестов на 127.0.0.1/::1. Не разрешает внешний открытый HTTP.']]
    out.append(table(rows, [WIDTH*.42, WIDTH*.58], sty))
    out.append(para('Нужно получить до реального подключения', sty['h2']))
    for text in [
        '1. Версия CAS, тестовый server URL, регистрация service, формат principal/атрибутов. Отдельно - продукт центрального каталога, владелец данных и разрешённый API выгрузки.',
        '2. Пример разрешённой выгрузки людей/групп с постоянными ID и семантикой enabled, login, переводов и неполных снимков. Пароли не запрашиваются.',
        '3. Релиз и метаданные подтверждённой «1С:Университет ПРОФ», форма заявки, серверный способ установить текущего преподавателя и связь его ID с центральным каталогом.',
        '4. Согласованное размещение приложения и отдельной БД, состав передаваемых персональных данных, разрешённые роли и SMTP-реле. Ни частный VPS, ни перенос персональных данных не считаются согласованными автоматически.'
    ]:
        out.append(para(text, sty['body']))
    return out


def chain_story(catalog, sty):
    """Связывает каждое описание сценария с реальными символами и полными контрактами."""
    out = [PageBreak(), heading('3. Полные цепочки функций', 'chains', sty)]
    by_name = defaultdict(list)
    for symbol in catalog['php']:
        by_name[symbol['name']].append(symbol)
    for number, item in enumerate(CHAINS, 1):
        title, entry, intro, names, inputs, database, result = item
        out += [heading(f'3.{number}. {title}', 'chain-' + str(number), sty, 1), para(entry, sty['code']), para(intro, sty['body'])]
        for label, value in [('Вход и проверки', inputs), ('Данные и эффекты', database), ('Результат и ограничения', result)]:
            out.append(para('<b>' + label + '.</b> ' + escape(value), sty['body'], True))
        if not names:
            continue
        rows = [['Порядок / функция', 'Где / проверяемая ответственность']]
        for index, name in enumerate(names, 1):
            candidates = by_name.get(name, [])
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
    out.append(para('Обновление документа', sty['h2']))
    out.append(para('После изменений сначала обновите frontend-map генератором интерфейса, затем запустите scripts/documentation/guide.py подходящим Python с ReportLab. --catalog-only обновляет только code-map. PHP-каталог извлекается token_get_all без загрузки приложения, БД и приватных настроек. Финальный PDF нужно визуально перепроверить после вёрстки.', sty['body']))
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
    out.append(para('Описание приложения основано на исходниках ветки sdo. Подтверждение CAS и «1С:Университет ПРОФ» получено от пользователя со слов Копченко 6 декабря 2026. Это не протокол реального подключения. Официальные материалы ниже описывают общие возможности платформ и не подтверждают вузовские URL, версию CAS, настройки service, API каталога или метаданные 1С. Дата проверки ссылок: 6 декабря 2026.', sty['body']))
    for title, url in refs:
        out.append(para('<a href="' + url + '"><u>' + escape(title) + '</u></a><br/>' + escape(url), sty['body'], True))
    out.append(para('Сопутствующая карта БД: output/pdf/sdo-database-map.pdf. Примеры обмена находятся в examples/sdo. Здесь не публикуются фактические данные студентов и преподавателей.', sty['body']))
    return out


def guide_story(catalog, sty):
    """Создаёт завершённый документ с оглавлением, цепочками и полными справочниками."""
    story = cover(catalog, sty)
    story += [PageBreak(), para('Содержание', sty['h1']), toc(sty)]
    story += overview(catalog, sty) + configuration(sty) + chain_story(catalog, sty)
    story += browser_chains(catalog, sty) + verification(sty)
    story += php_reference(catalog['php'], sty) + js_reference(catalog['javascript'], sty)
    story += python_reference(catalog['python'], sty) + sources(sty)
    return story
