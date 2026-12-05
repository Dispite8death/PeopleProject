# Подготовленные конфигурации VPS

Для одного Ubuntu 24.04 VPS: nginx → PHP 8.3-FPM → MariaDB на loopback, webhook MAX с отдельным доставщиком очереди и email-worker. Рендер и установка выполняются администратором. Шаблоны не содержат секретов.

**Действующее развёртывание на 25 ноября 2026:** AdminVPS 402820, Германия, `89.125.117.87`, Ubuntu 24.04, 2 vCPU / 4 ГБ RAM / 30 ГБ. Доменный HTTPS работает с `/usr/bin/certbot` 2.9; MAX принимает события через webhook. Почта выключена до разрешения SMTP и настройки PTR. БД создана чистой с одним администратором, прежние тестовые данные не переносились. Полное состояние и результаты проверок — в [cloud-deployment.md](../../docs/cloud-deployment.md). Ниже порядок установки, а не команда повторить все действия на уже работающем VPS.

## Значения и размещение

| Параметр | Текущее значение / назначение |
|---|---|
| `@APP_ROOT@` | `/srv/peopleproject/app` |
| `@PUBLIC_HOST@` | `delodrug.ru`, канонический адрес |
| `@REDIRECT_HOST@` | `xn--c1abad4aspy.xn--p1ai` — делодруг.рф |
| `@PUBLIC_IP@` | Публичный IPv4 VPS, для ACME/IP-варианта |
| `@CERT_NAME@` | Имя Certbot lineage: `delodrug.ru` либо IPv4 в IP-варианте |

Перед установкой замени все встречающиеся `@...@`; не передавай неотрендеренный файл nginx/systemd. Пути APP_ROOT предполагаются абсолютными, без пробелов. Применяется один из HTTPS-вариантов, а не оба default_server одновременно.

| Шаблон | Назначение на сервере |
|---|---|
| `nginx-acme-http.conf` | `/etc/nginx/sites-available/peopleproject`; первый этап, только HTTP ACME |
| `nginx-https-domain.conf` | Тот же site после доверенного сертификата домена |
| `nginx-https-ip.conf` | Альтернатива для HTTPS по IP |
| `nginx-https-redirect.conf` | Дополнительный HTTPS alias после DNS и SAN на кириллический домен |
| `php-fpm-pool.conf` | `/etc/php/8.3/fpm/pool.d/peopleproject.conf` |
| `mariadb-local.cnf` | `/etc/mysql/mariadb.conf.d/60-peopleproject.cnf` |
| `peopleproject-max-delivery.service`, `.timer` | `/etc/systemd/system/`, производственная доставка MAX без polling |
| `peopleproject-max.service` | Альтернативный polling-worker для локальных тестов без webhook; на рабочем VPS выключен |
| `peopleproject-email.service` | `/etc/systemd/system/`, включается после проверки внешней почты |
| `peopleproject-certbot-renew.service`, `.timer` | `/etc/systemd/system/` |
| `certbot-deploy-hook.sh` | `/usr/local/sbin/peopleproject-certbot-deploy`, mode 0755 |
| `backup.sh` (рядом с templates) | `/usr/local/sbin/peopleproject-backup`, root:root, mode 0750 |
| `peopleproject-backup.service`, `.timer` | `/etc/systemd/system/`, ежедневно 03:00 Magadan |

На VPS создаётся системный пользователь и группа `peopleproject`, без интерактивного shell. FPM и worker работают от него. nginx работает от `www-data`, доступ к FPM-сокету — group www-data, mode 0660. Параметры PDO/SMTP/MAX находятся в `/etc/peopleproject/config.json`, root:peopleproject, 0640; каталог `/etc/peopleproject` — 0750. В FPM pool явно передаётся `env[POKEMON_CONFIG]`; стандартный clear_env остаётся включённым. В worker тот же путь задан через Environment, без секретов в аргументах.

Код принадлежит root:peopleproject, файлы 0640, непубличные каталоги 0750. Для nginx нужны **права прохода на всей цепочке**: `/srv/peopleproject` и сам APP_ROOT — минимум 0751; public и его подкаталоги — 0755, публичная статика — 0644. PHP-файл public/index.php может оставаться 0640: его читает FPM. PHP-процессу не нужны права записи в код или конфиг.

Сессии FPM/CLI worker: `/var/lib/peopleproject/sessions`, peopleproject:peopleproject, 0700. Для администраторских CLI-команд, использующих PHP-сессию, задаётся тот же session.save_path. Worker имеют ProtectSystem=strict и единственный разрешённый writable-каталог `/var/lib/peopleproject`; обычное состояние очередей хранится в БД, сообщения журналируются через journald. SQL-дампы создаёт администратор и сохраняет отдельно от публичной статики.

## Порядок первого развёртывания

1. Проверить SSH-ключ и вторую рабочую SSH-сессию, установить обновления ОС и время. Разрешить SSH в firewall до ограничений; MariaDB/FPM/локальный SMTP наружу не открывать.
2. Установить штатные пакеты nginx, PHP 8.3 FPM/CLI/MySQL/mbstring, Composer и MariaDB; проверить openssl/ctype. Установить зависимости приложения по composer.lock без dev-пакетов. Не переносить `.local/`, тестовую БД, дампы или браузерные учётные файлы вместе с кодом.
3. Подготовить пользователей/права выше. Создать отдельную utf8mb4 БД и локального PDO-пользователя. Runtime достаточно SELECT/INSERT/UPDATE/DELETE; миграции выполняет отдельная операционная учётка. PDO использует TCP 127.0.0.1:3306; при skip-name-resolve grant должен соответствовать этому источнику.
4. Согласованно перенести основную БД либо подготовить чистую пилотную, применить миграции и выдать первого реального администратора. Учебный seed автоматически в публичной среде не выполнять. Скопировать только нужный закрытый конфиг, mode=http. Явно указанный отсутствующий POKEMON_CONFIG должен останавливать приложение, а не выбирать демо.
5. Установить FPM pool и начальный ACME-only nginx. Убрать конфликтующий default-site, проверить `php-fpm8.3 -t` и `nginx -t`, затем перезагрузить службы. На публичном HTTP доступны только файлы ACME, `/`, `/index.php` и `/api/` возвращают 404; вход приложения не опубликован.
6. Получить доверенный сертификат по одному из вариантов ниже; проверить сертификат и путь lineage. Только затем заменить site HTTPS-вариантом и выполнить nginx -t/reload. Для домена HTTP GET/HEAD перенаправляется на канонический HTTPS, HTTP API и POST не исполняются. В IP-варианте HTTP остаётся ACME-only.
7. Проверить статические JS/CSS, вход, Secure/HttpOnly/SameSite-cookie, CSRF, CRUD, чужие доступы и 404 на `/config/local.json`, `/.git/config`, `/API/engine.php`, `/assets/probe.php`. TLS проверять обычным клиентом без отключения проверки сертификата.
8. Для production MAX подготовить публичный HTTPS endpoint `/api/v1/max/webhook`, отдельный закрытый `max.webhookSecret` и канонический `publicUrl`. Остановить прежние poller на всех машинах, проверить существующие подписки и зарегистрировать единственный webhook с нужными типами событий. Включить `peopleproject-max-delivery.timer`, запускающий `--deliver-only`; `peopleproject-max.service` оставить выключенным. При активном webhook Long Polling не работает по [документации MAX](https://dev.max.ru/docs-api/methods/POST/subscriptions). MySQL GET_LOCK не координирует разные БД; перенос очередей не должен повторять доставленные/uncertain сообщения. `max-worker --check` проверяет API без отправки сообщения. Полная схема — в [max-integration.md](../../docs/max-integration.md).
9. Email unit подготовлен, но остаётся выключенным до решения о своём SMTP или управляемом релее и живой проверке выбранного маршрута. Локальный Haraka с приостановленной внешней отправкой не является готовой внешней доставкой.
10. Настроить резервное копирование/восстановление, перезапуск и просмотр журналов. После смены кода перезапускать CLI worker; они держат прежние PHP-функции в памяти. После изменения FPM-параметров — reload FPM.

256 MiB buffer pool MariaDB, 25 соединений и два ondemand FPM-процесса — консервативные начальные ограничения шаблонов, а не результат нагрузочного теста. Рабочий AdminVPS имеет 4 ГБ RAM. После запуска измерь RSS/свободную память и задержки перед увеличением параллелизма. Общая бизнес-блокировка приложения сохраняется.

## DNS, доменный HTTPS и alias

Основной адрес — `https://delodrug.ru/`. Домен должен фактически разрешаться в IP этого VPS. Второй домен делодруг.рф (`xn--c1abad4aspy.xn--p1ai`) подключается как redirect после готовности его DNS и наличия имени в SAN сертификата. Если готов только основной домен, сначала можно выпустить сертификат только для него; alias не должен задерживать основной сайт.

В bootstrap-конфиге challenge обслуживается из `/var/lib/letsencrypt/.well-known/acme-challenge`. Для Certbot используй webroot `/var/lib/letsencrypt`. На Ubuntu 24.04 для обычных доменов используется штатный **`/usr/bin/certbot` 2.9**. Сначала `certonly --dry-run` с нужными `-d` для проверки ACME; тестовый сертификат при dry-run не сохраняется. Затем обычный certonly с теми же доменами и явным `--cert-name delodrug.ru`.

На текущем VPS сертификат уже выпущен до **22 февраля 2027** для `delodrug.ru`, `www.delodrug.ru`, `xn--c1abad4aspy.xn--p1ai` и `www.xn--c1abad4aspy.xn--p1ai`. Все четыре внешних HTTPS-адреса и перенаправления проверены с обычной проверкой TLS.

[Технический домен Timeweb](https://timeweb.cloud/docs/domains/technical-domain) бесплатен, но панель не позволяет заказывать для него SSL или создавать почтовый ящик. Возможности автоматического HTTPS у отдельной App Platform/CDN не описывают обычный VPS. Купленный домен с управляемой DNS-зоной подходит каноническому сайту и будущим почтовым настройкам.

## IP HTTPS: отдельный запасной вариант, сейчас не используется

Let’s Encrypt [поддерживает сертификаты IP и профиль shortlived](https://letsencrypt.org/2026/01/15/6day-and-ip-general-availability/), действующие 160 часов. Для [webroot с IP нужен Certbot 5.4+](https://letsencrypt.org/2026/03/11/shorter-certs-certbot/). Обычный nginx-installer IP-сертификат не устанавливает: конфиг загружается отдельно.

Этот вариант применялся на прежнем Timeweb. Он требует отдельного актуального Certbot в `/opt/certbot`; это **не описание установленного на AdminVPS доменного Certbot 2.9**. При осознанном выборе IP-варианта сначала проверь версию. Начальная проверка ACME, пока HTTP обслуживает только challenge:

```bash
/opt/certbot/bin/certbot certonly --dry-run --webroot \
  --webroot-path /var/lib/letsencrypt \
  --preferred-profile shortlived --ip-address PUBLIC_IP --cert-name PUBLIC_IP
```

`PUBLIC_IP` здесь подставляется вручную, без символов `@`. После успешной проверки выполняется настоящий выпуск без `--dry-run`; регистрация ACME-аккаунта и контактные настройки выполняются оператором. В HTTPS-конфиг подставляется lineage именно с этим именем. Staging-сертификат не публикуется пользователям, предупреждение браузера не обходится.

## Продление и проверки конфигурации

Один `peopleproject-certbot-renew.timer` запускает `certbot renew` дважды в сутки с задержкой до часа. В service/hook задаётся одинаковый CERT_NAME. **При рендере доменной установки замени `ExecStart=/opt/certbot/bin/certbot` в шаблоне службы на `ExecStart=/usr/bin/certbot`**, сохранив остальные аргументы. `/opt/certbot/bin/certbot` нужен только отдельному IP-варианту; на действующем AdminVPS используется `/usr/bin/certbot` 2.9. Секреты ACME остаются в `/etc/letsencrypt`.

После успешного обновления hook выполняет `nginx -t` и reload. Служба имеет `ProtectSystem=strict`; в `ReadWritePaths` необходим `/run/nginx.pid`, потому что даже проверка nginx открывает существующий PID-файл с правом записи. Шаблон содержит это разрешение. Ошибка deploy-hook не всегда меняет код завершения Certbot, поэтому проверяются журнал hook и фактически загруженный nginx сертификат.

Проверь `certbot renew --dry-run --run-deploy-hooks --cert-name CERT_NAME` **в том же systemd-окружении с теми же ограничениями доступа, что рабочая служба**, затем unit/timer и следующий запуск. Успешная ручная команда вне этих ограничений недостаточна. На AdminVPS полный dry-run и настоящий reload nginx уже прошли; custom timer включён, стандартный Ubuntu `certbot.timer` выключен во избежание двух планировщиков. Подтверждение dry-run не является продлением производственного сертификата. При IP-сроке 160 часов мониторинг истечения особенно важен. Фактический срок доменного сертификата определяется центром сертификации.

После рендера на целевой машине:

```bash
php-fpm8.3 -t
nginx -t
systemd-analyze verify /etc/systemd/system/peopleproject-max-delivery.service
systemd-analyze verify /etc/systemd/system/peopleproject-max-delivery.timer
systemd-analyze verify /etc/systemd/system/peopleproject-email.service
systemd-analyze verify /etc/systemd/system/peopleproject-certbot-renew.service
systemd-analyze verify /etc/systemd/system/peopleproject-certbot-renew.timer
```

Только после успешных проверок используются daemon-reload/enable --now для нужных служб. Delivery timer выполняет следующий проход через три секунды после завершения oneshot-службы; она не должна постоянно отображаться как `active`. Email по умолчанию не включается. Регистрация доменов, DNS, выпуск TLS и пользовательская приёмка подтверждаются результатами действий, а не наличием шаблонов.

## Ограниченный живой тест собственной почты

`smtp-live-test.py` предназначен только для двух согласованных технических писем, не для общей рассылки. При установке он размещается в `/opt/peopleproject-smtp/smtp-live-test.py`. Получатели читаются из root-only `/etc/peopleproject/smtp/live-test-recipients.json`; адреса не добавляются в код или документацию.

На новом AdminVPS проверены локальные STARTTLS и аутентификация Haraka от пользователя приложения, без SMTP-команд передачи письма. Внешних отправок ещё не было; `mail.enabled=false`. Обращение №422153 ожидает разрешения провайдера на SMTP и настройки PTR. Опубликованные SPF/DKIM сами по себе не разрешают включать отправку.

```bash
python3 /opt/peopleproject-smtp/smtp-live-test.py prepare
python3 /opt/peopleproject-smtp/smtp-live-test.py status
python3 /opt/peopleproject-smtp/smtp-live-test.py offline-check
```

Эти команды не обращаются к DNS или SMTP. `prepare` создаёт закрытое состояние двух сообщений с постоянными Message-ID и approval-файл с разрешениями `false`. Проверяется, что прежнее синтетическое письмо уже изолировано в root-only карантине, а политика SMTP разрешает ровно два согласованных адреса. Эти проверки выполняются до снятия ограничений внешней отправки.

После регистрации домена и отдельного подтверждения провайдера оператор проверяет DNS/PTR, фиксирует ссылку на разрешение порта 25 в закрытом approval-файле и осознанно включает внешний маршрут SMTP. Только затем используются `preflight` и явный `send --confirm-two-messages`. Сам сценарий ничего не разблокирует, не меняет SMTP/systemd и оставляет основную почту приложения выключенной. Состояния `accepted`, `uncertain` и `rejected` автоматически не повторяются; оставшийся после прерывания `prepared` становится `uncertain`. Принятие SMTP не доказывает доставку во входящие — её проверяют отдельно по двум Message-ID.

## Резервное копирование

Перед backup unit создай `/var/backups/peopleproject` как root:root 0700. Установи `backup.sh` в указанный путь и проверь один ручной запуск службы. Timer использует 16:00 UTC (03:00 Magadan), Persistent=true. Копии приватные, сохраняются 14 суток; публикация архива атомарная, временный/неуспешный дамп не считается готовым.

Политика хранения, границы дампа и репетиция восстановления — в [инструкции восстановления](../../docs/disaster-recovery.md). Важно: `--databases peopleproject` сохраняет USE/CREATE DATABASE; такой SQL нельзя слепо направить в соседнюю тестовую БД простым аргументом клиента.
