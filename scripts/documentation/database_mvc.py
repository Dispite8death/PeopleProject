"""Карта границ данных MVC; внешний DDL является справкой, а не локальной миграцией."""

REFERENCE_FIELDS = [
    ('id', 'int, PK, AUTO_INCREMENT', 'нет', 'Внешний ID строки. Связь с ID личности ЛК и users.id не подтверждена.'),
    ('zachetka', 'varchar(45)', 'да', '[ПДн] Подтверждённый ключ номера студента; source+zachetka → local users.id. Сам по себе не авторизация.'),
    ('surname', 'varchar(45)', 'да', '[ПДн] Фамилия; часть минимальной подписи локальной проекции для отчётов.'),
    ('name', 'varchar(45)', 'да', '[ПДн] Имя; часть локальной подписи, не способ связать существующий профиль.'),
    ('patronymic', 'varchar(45)', 'да', 'Отчество; null сохраняется как отсутствие значения.'),
    ('email', 'varchar(45)', 'да', '[ПДн] Валидный контакт в source_student_identities.notification_email; не локальный логин.'),
    ('phone_number', 'varchar(30)', 'нет', 'Телефон в справочном DDL обязателен; текущие проекции его не читают.'),
    ('group', 'varchar(15)', 'да', 'Строка группы; preview/apply создаёт явный mapping. Переименование не объединяет группы догадкой.'),
    ('guid', 'varchar(64)', 'да', 'Смысл и устойчивость неизвестны; не используется как principal CAS или готовая связь ID.'),
    ('faculty', 'varchar(64)', 'да', 'Справочное поле источника; текущая MVC-заготовка его не копирует.'),
    ('form_training', 'varchar(45)', 'да', 'Справочное поле формы обучения; не назначает локальные права.'),
    ('direction', 'varchar(64)', 'да', 'Справочное поле направления; семантика значений требует пояснения владельца.'),
    ('profile', 'varchar(64)', 'да', 'Справочное поле профиля; не относится к локальному паролю/входу.'),
    ('period', 'varchar(16)', 'да', 'Справочный период; формат не установлен, преобразования дат не придуманы.'),
    ('is_aspirant', "varchar(1), DEFAULT '0'", 'да', 'Флаг в исходной схеме; допустимые значения кроме default не заданы CHECK.')]



def field_pages(text, grid, width, page_break, spacer):
    """Показывает только предоставленный DDL и цели чтения, без строк внешнего источника."""
    out = [text('Внешняя lkstudent: справочная структура', 'h1'),
           text('Источник: docs/sdo/reference/lkstudent.schema.sql. Это не локальная миграция и не metadata реального подключения. Импорт читает разрешённую минимальную проекцию; телефон, guid и образовательные поля не нужны.', 'small')]
    rows = [[text(x, 'white') for x in ['Поле', 'Тип / ключ / default', 'NULL', 'Назначение и граница']]]
    rows += [[text(field, 'code'), text(sql, 'code'), text(nullable, 'cell'), text(meaning, 'cell')]
             for field, sql, nullable, meaning in REFERENCE_FIELDS]
    out += [grid(rows, [112, 185, 42, width-339]), spacer(1, 7),
            text('InnoDB, utf8mb4_0900_ai_ci; UNIQUE(zachetka) в предоставленном DDL нет. Пустые/повторные номера и смена номера при прежнем id дают конфликт. Внешний DDL под MariaDB не переписывается и не устанавливается.', 'small'), page_break()]
    return out


def mvc_data_pages(text, grid, width, page_break, spacer):
    """Описывает актуальные локальные связи 015-018 отдельно от доверия ЛК и внешней схемы."""
    out = [text('Границы и новые связи: 9 декабря 2026', 'h1')]
    for value in [
        'Собственная отдельная БД модуля отражает миграции 001-018. Внешние БД не изменяются. Администратор создаёт схему/пользователей, наш мигратор создаёт только собственные таблицы. Не устанавливать их внутрь БД ЛК: имена users/requests не изолированы префиксом.',
        'Движок подтверждает текущего человека callback-функцией. После доверенного номера zachetka локальная связь source_student_identities разрешает users.id; номер из браузера или произвольный session-флаг не доказывает вход. Собственная сессия/CAS не подменяет вход ЛК.',
        '015-016: onec_teacher_identities хранит source+UUID и origin_owned. Допущенный к обработке пользователь 1С считается преподавателем. Внешний профиль имеет email=NULL, active=0 и случайный неизвестный хеш; локальная ссылка доступа без email запрещена. Имя/email не присваивают local/admin профиль.',
        '017: requests.workflow=direct для новых заявок teacherAPI; мгновенные персональные invitations без старост/кураторов. group_approvals остаётся техническим реестром групп direct-заявки. Старое approval сохранено как совместимость.',
        '018: source_student_identities сохраняет source+номер/id строки, local user, контакт, хеш и managed_group_id. [ПДн] Связь и имя нужны отчётам, контакт - уведомлениям. Телефон и образовательный профиль не импортируются. Пропавшие люди не удаляются; ручные членства защищены.',
    ]:
        out.append(text(value))
    out += [page_break(), text('Настройка и операции', 'h1')]
    rows = [[text(x, 'white') for x in ['Операция', 'Чтение / запись', 'Граница']]]
    for row in [
        ('portal-db-check.php students|lk|schedule', 'SELECT 1, metadata, WHERE 1=0; без строк людей', 'Закрытый CLI; HTTP404 до конфигов. schedule=SCHEMA_UNKNOWN.'),
        ('source-groups.php preview/apply', 'lkstudent.group и минимальный roster; запись только своей схемы', 'По умолчанию preview; apply и roster требуют явного разрешения; общий mutex.'),
        ('trustedIdentityResolver → WorkspaceGateway', 'users/user_roles и собственные invitations', 'Права и персональная видимость перепроверяются, в том числе внутри команды.'),
        ('teacherAPI → createDirect', 'Отдельная связь автора; requests/группы/invitations/идемпотентность', 'HTTPS+Bearer; текущий UUID сервера 1С; чужие заявки404.'),
        ('notify_user / email_claim_next', 'Свой контакт либо source notification_email; snapshot outbox', 'Один канал, актуальность, в SDO квота отключена dailyLimit=null; MAX и привязка выключены.')]:
        rows.append([text(x, 'cell') for x in row])
    out += [grid(rows, [width*.27, width*.36, width*.37]), spacer(1, 10),
            text('Приватный JSON задаёт host/port/database/username/password/tls, серверный PHP - allowlist/CA/пути. Все источники выключены до настройки; HTTP admin-страницы native нет. Внешнее подключение read-only с TLS. Политика хранения [ПДн] определяется владельцем.', 'small'), page_break()]
    out += field_pages(text, grid, width, page_break, spacer)
    return out
