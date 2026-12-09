# Нативный контроллер СВГУ

Это отдельная поставка **новых файлов** поверх предоставленного MVC-контракта. Исходные Router, Controller, View, index, конфигурация БД и общее меню не изменяются. Код оригинального движка и реквизиты в Git не входят. Production-подключение пока выключено.

## Размещение

`<ЛК>` — действительный HTTP-корень с `index.php`, `<ПРОЕКТ>` — отдельный каталог ПОКЕМОН **вне HTTP-корня**.

| Исходник относительно этого каталога | Новый путь назначения |
| --- | --- |
| `application/config/routes/routes.events.php` | `<ЛК>/application/config/routes/routes.events.php` |
| `application/controllers/EventsController.php` | `<ЛК>/application/controllers/EventsController.php` |
| `application/config/routes/routes.onecevents.php` | `<ЛК>/application/config/routes/routes.onecevents.php` |
| `application/controllers/OneceventsController.php` | `<ЛК>/application/controllers/OneceventsController.php` |
| `application/views/events/module.php` | `<ЛК>/application/views/events/module.php` |
| `autoload.php`, `bootstrap.php`, `config-location.php` | `<ЛК>/modules/peopleproject-events/` |
| весь каталог `bridge/` | `<ЛК>/modules/peopleproject-events/bridge/` |
| `public/mount.js` | `<ЛК>/modules/peopleproject-events/public/mount.js` |
| `<ПРОЕКТ>/public/assets/css/portal-events.css` | `<ЛК>/assets/css/portal-events.css` |
| весь `<ПРОЕКТ>/public/assets/js/portal-events/` | `<ЛК>/assets/js/portal-events/` |

Не копировать приватный оригинал, дампы, весь `public` проекта или конфиги движка. Новые пути назначения должны быть свободны; существующие файлы не заменять. `mount.js` импортирует `/assets/js/portal-events/index.js`, который через относительные ESM-импорты использует `forms.js`, `navigation.js`, `status.js`: нужны все четыре файла. Без JavaScript собственная форма работает обычным POST с CSRF и перенаправлением 303.

Рабочую копию `<ПРОЕКТ>/config/modules/svgu.example.php` хранить вне `<ЛК>` и Git с закрытыми правами. Только в собственном `config-location.php` оператор указывает её абсолютный путь вместо `null`. Ни query, ни POST, ни заголовок не выбирают файл. `projectRoot`, `documentRoot`, `appConfigFile` задаются явно; `documentRoot` нельзя угадывать как `<ЛК>/public`, поскольку полученный движок имеет `index.php` в корне.

## Границы доступа

- `enabled=false` и callbacks `null` оставляют раздел закрытым. `trustedIdentityResolver(): array` должен вернуть актуальную подтверждённую проекцию `id: string`, `roles: list<string>`, `active: true`; необязательный `directoryEnabled`, если передан, обязан быть `true`.
- `id` относится к отдельной таблице `users` модуля. Автоматической привязки по внешнему `guid`, зачётке или email нет. Прежний `WorkspaceGateway` дополнительно проверяет локальные `users`/`user_roles` под общей блокировкой.
- `permissionResolver(string $permission, array $viewer): bool` разрешает персональный раздел только точным `true` для `events.view`. Не передавать эти callbacks в браузер и не строить их на одном `$_SESSION['authorized']`: полученный код входа не гарантирует привязку этого флага к субъекту. Production-resolver согласует владелец ЛК.
- `layoutReadyResolver(): bool` отдельно подтверждает готовность существующего layout. Он требует профиль, который в полученном движке лениво появляется в `$_SESSION['user'][0]` при открытии профиля; прямой переход после входа этого не гарантирует. Модуль **не заполняет** чужие session-поля и не угадывает готовность по их наличию. Пока callback не задан или возвращает не строго `true`, успешный HTML не выводится даже фрагментом: безопасный 503. JSON-ответы и 303 не используют оболочку. Готовность layout сама по себе никого не авторизует.
- Свой CSRF хранится только в `$_SESSION['peopleproject_events']`, меняется при смене подтверждённого внутреннего субъекта и проверяется через `hash_equals`. Мост использует уже открытую сессию; не вызывает `session_start`, не меняет auth-поля, cookies, имя сессии или чужой ключ `events`.
- Маршрутов `admin/source` нет вообще. В присланном коде не найден подтверждённый признак администратора, поэтому тест внешних БД предоставляется отдельным CLI. Наличие или отсутствие ссылки не является проверкой права.

## Цепочка запроса

Родной `Router` читает добавленный `routes.events.php` → создаёт нативный `EventsController($route)` → вызывает `dispatchAction()` без аргументов → `PortalRuntime::kernel()` загружает только операторский конфиг → `HttpInput` отделяет query и разбирает тело → `BridgeKernel` проверяет собственный маршрут, метод и доверенные callbacks → `ModuleFactory` передаёт запрос существующим контроллерам, моделям и персональному gateway.

Для успешного HTML нативный `View::render()` включает только наш `application/views/events/module.php` и существующую оболочку ЛК. JSON и 303 передаются напрямую. Ошибки входа не вызывают общий layout, которому может требоваться загруженный профиль.

Пути по умолчанию: `GET /events`, `GET /events/requests/<внутренний-id>`, `POST /events/invitations/<внутренний-id>/respond`. Родной Router видит URI вместе с query: собственные regex допускают query и используют lowercase-захваты, а наш dispatcher независимо выделяет path и проверяет ID. Параметры запроса не изменяют личность или маршрут. При изменении `basePath` оператор также меняет **собственный** `routes.events.php`; основной Router не редактируется.

## Доменный runtime и внешние источники

Для реальной доменной БД сервер заранее задаёт `POKEMON_CONFIG` **точно тому же приватному файлу**, который указан в `appConfigFile`. Мост не устанавливает окружение из HTTP, не использует fallback и отказывает при несовпадении. Перед ленивой загрузкой проверяются коллизии функций и классов; часовой пояс движка восстанавливается и при успехе, и при исключении. Само создание gateway не выполняет миграций и не запускает почтовые/MAX-workers; доменные ответы могут ставить предусмотренные уведомления в свою очередь.

Например, владелец добавляет в конфигурацию **собственного серверного PHP-FPM-пула**, обслуживающего ЛК, `env[POKEMON_CONFIG] = /ABS/PRIVATE/pokemon-runtime.json`, а в приватной рабочей копии svgu-конфига задаёт `appConfigFile` этому же файлу. Для Apache с mod_php применяется соответствующая серверная директива `SetEnv POKEMON_CONFIG /ABS/PRIVATE/pokemon-runtime.json`; при проксировании к FPM окружение настраивается в согласованном месте самим администратором. Поставка не редактирует веб-сервер/пул автоматически и не предлагает `putenv` в контроллере. Одного заполнения `appConfigFile` недостаточно: без серверного окружения доменный runtime вернёт 503.

`profiles.students` и `profiles.lk` относятся к отдельным внешним read-only подключениям: собственная БД мероприятий им не подменяется. Схема недельного расписания ещё не предоставлена; `profiles.schedule` выключен. Реальные университетские подключения не проверялись. Нужны согласованный resolver личности, внутреннее сопоставление пользователей, полномочия и реквизиты. Исходный дамп ЛК не содержит `lkstudent`, учебных групп и недельного расписания.

В родном layout пункт меню захардкожен, публичного расширителя меню не обнаружено. Владелец ЛК самостоятельно регистрирует переход на `/events` согласованным способом. До этого собственная страница доступна через нативный маршрут; движок и меню поставка не правит.

## Локальные проверки

Из корня отдельного проекта с PHP 8.5:

```bash
bash scripts/php.sh tests/svgu-portal-unit.php
bash scripts/php.sh tests/svgu-portal-native.php \
  /ABS/PRIVATE/svgu-host/original \
  /ABS/PRIVATE/svgu-host/original-manifest.json
```

Без приватного original и SHA-манифеста второй тест завершится кодом 77 без скачивания или подмены оригинала. Он использует только настоящие `Router`, `Controller`, `View` и layout в отдельном временном overlay; `index.php`, конфиги, vendor, модели и БД оригинала не запускаются. Все исходные SHA проверяются до и после. Тестовый callback личности и fake gateway — исключительно синтетический стенд, **не пример production-авторизации**. Проверяются персональная видимость, методы, CSRF/ротация, неприкосновенность session-ключей, отсутствие admin/config-маршрутов, закрытый runtime и отсутствие конфигурации из HTTP. Внешних писем, API-запросов и реальной БД в этих проверках нет.

## Отдельный сервис преподавателей 1С

Новый `OneceventsController` принимает `/events/service/onec/v1/...` независимо от браузерного раздела. Для него не нужны callbacks личности/готовности layout, cookie или CSRF ЛК; родной index может уже открыть сессию, но сервис её не читает и не меняет. `onecService.enabled=false` в bridge-конфиге оставляет вход закрытым независимо от browser `enabled`. Bearer/TLS и политика дополнительно задаются в приватном `appConfigFile.integrations.onec`: `enabled`, `token`, `source`, **`groupProvider`**, **`provisionPolicy`**, `allowLoopbackHttp=false`. CORS не включается, входящие Cookie и Origin отвергаются. Для тестов открытый HTTP разрешается только loopback-политикой. Старый endpoint создания сохранён отдельно для совместимости.

Все методы — POST JSON. Общая оболочка: `schemaVersion:1`, `instructorExternalId` — UUID текущего пользователя платформы, `instructorName` — его полное имя, обязательная строка 1–120 символов. Эти данные извлекает **сервер 1С**, не поля формы. ФИО служит отображению, а не поиску/слиянию пользователей; email из 1С не требуется. Успех `{ok:true,data}`, ошибка `{ok:false,error:{code,message,fields}}`.

| Метод после `/events/service/onec/v1` | Дополнительные поля | Результат `data` |
| --- | --- | --- |
| `/groups/query` | `offset?`, `limit?`, `search?` | `groups`, `pagination` |
| `/availability/query` | `startsAt`, `endsAt`, `offset?`, `limit?`, `search?` | `groups`, `interval`, `hasKnownSchedule`, `pagination` |
| `/requests` | `externalId`, `request` | Узкая карточка, 201 при создании/200 при точном повторе |
| `/requests/query` | `offset?`, `limit?`, `lifecycle?` | `requests`, `pagination`, `totals` всех своих заявок |
| `/requests/detail` | `externalId` | `request`, `summary`, группы рассылки `groups` с числом ответов |
| `/requests/responses/query` | `externalId`, `offset?`, `limit?` | `students`, `pagination` |
| `/requests/update` | `externalId`, `request` с разрешёнными изменениями | Узкая карточка |
| `/requests/lifecycle` | `externalId`, `action: cancel|complete` | Узкая карточка |

Страница ограничена 100 строками, `offset` — 0–100000. Даты — ISO 8601 с timezone; подбор допускает не более 31 суток. `search` фильтрует выдачу свободности, а не сам доменный алгоритм. Создание принимает `title` (1–160), `description` (1–5000), `type: event|help`, `location` (до 255), `startsAt`, `endsAt`, `audience: selected|all|free`, `limit` (обязательный `null` или положительное целое), `groupExternalIds` для ручного выбора. Редактирование допускает только `title`, `description`, `location`, `limit`; время/тип/аудитория не меняются прежним доменом. Неизвестные поля отклоняются.

`requests/query.totals` содержит `total`, `active`, `cancelled`, `completed` по всему собственному source+UUID+локальному автору, независимо от текущей страницы и фильтра lifecycle. `pagination.total` относится к выбранному фильтру. Все числа и строки текущей страницы читаются в одном согласованном снимке; чужие источники или UUID в сводку не попадают.

Группа имеет `externalId|null`, `name`, `selectable`, `reason`, `availability`; свободность дополнительно содержит численность. Доступна группа с явной `directory_groups`-привязкой к `groupProvider` и подтверждённым составом студентов (`active=1`, `directory_enabled=1`, роль student). Староста, куратор и прежний draft/active статус не являются условием direct-приглашения. Группы без привязки или состава видны с объяснением, выбрать их нельзя. `all/free` вычисляются только внутри серверного mapped-каталога с составом и не приглашают посторонние legacy-группы. Расписание используется только существующее локальное; неизвестную внешнюю схему сервис не угадывает.

Новый teacherAPI **всегда** выбирает `workflow=direct` сервером. После создания сразу появляются персональные приглашения студентов и соответствующие задания уведомлений; согласование старостой/куратором отсутствует. Миграция 017 сохраняет `workflow=approval` у старых заявок. Технические строки старого реестра групп direct-заявки не являются решениями людей и не показываются как «согласовано». `request.workflow` явно различает режимы; direct-сводка групп содержит только `total`, а каждая строка `groups` — `externalId`, `name`, `counts:{total,pending,accepted,reserved,declined}`. Персональные строки ответов доступны отдельной ограниченной страницей.

Персональные строки доступны **только автору этого source+UUID и фактическому локальному автору заявки**: `studentName`, `groupName`, `status`, `reservePosition`. Скрытые причины/контакты не выдаются, `withdrawn` представлен как `declined`. Даже несколько UUID одного локального человека не открывают origin другого UUID. Для create/update/lifecycle требуется стабильный `Idempotency-Key`; точный повтор не создаёт заявку и не повторяет уведомления. 422 откатывает незавершённую команду, а после тайм-аута следует повторить прежнее тело и ключ.

Миграция 015 создаёт **отдельную** `onec_teacher_identities(source_id,platform_user_id,user_id)`: UUID платформы не занимает привязку каталога/CAS в `directory_users`. Миграция 016 разрешает `users.email=NULL` и добавляет `origin_owned`. Политики:

- `disabled`/отсутствие — teacherAPI закрыт.
- `admitted-platform-users` — каждый пользователь, которому администратор 1С разрешил плагин, считается преподавателем. Первое обращение под общей блокировкой создаёт отдельного автора с `active=0`, `email=NULL`, случайным недоступным паролем и только ролью teacher. Нет локального входа, писем активации или прав admin. Совпавшие ФИО не связывают профили. Имя обновляется только у своего auto-profile, который не стал локальным admin и не связан с каталогом.
- `explicit-bindings` — альтернативный ручной режим с проверкой существующей локальной роли teacher. CLI `scripts/sdo/onec-bind.php --source=... --platform-user=UUID --user=existing-id --confirm` работает только с явным приватным `POKEMON_CONFIG`; существующие профили и роли не создаёт/не меняет. Перепривязка занятого UUID другому профилю запрещена. Нестандартный стабильный adapter ID требует и отдельного CLI-флага, и явного серверного `allowAdapterInstructorIds`; UUID — основной контракт.

Любая политика сохраняет отзыв `directory_enabled=0`; источник его не снимает. Локальные/CLI-bound/admin-профили не переименовываются. Подтверждение допуска к плагину и формирование доверенного текущего пользователя остаются обязанностью администратора и сервера 1С.

Полная HTTP/PDO-регрессия сервиса: `POKEMON_CONFIG=.local/sdo/test-config.json python3 tests/onec-teacher-http.py`. Скрипт работает только со своим loopback:13327 `_test`, останавливает только собственные процессы, проверяет настоящий нативный контроллер при наличии приватного original и не отправляет внешних писем/MAX.

### Проверка реальной доменной сборки

После запуска локальной SDO MariaDB и подготовки только выделенной `_test` fixture:

```bash
POKEMON_CONFIG=.local/sdo/test-config.json bash scripts/php.sh scripts/migrate.php
POKEMON_CONFIG=.local/sdo/test-config.json bash scripts/php.sh tests/backend-fixture.php prepare
POKEMON_CONFIG=.local/sdo/test-config.json bash scripts/php.sh tests/svgu-portal-legacy.php
```

Последний тест использует настоящий LegacyGateway/PDO/WorkspaceService с явно
синтетическим callback: личный список, недоступная чужая карточка, принятие,
повтор команды, отзыв доступа, сохранение host session/timezone и отсутствие
почтовых/MAX заданий. Он не запускает чужой движок и не проверяет настоящую
университетскую авторизацию. Fixture не использовать на пользовательской БД.
