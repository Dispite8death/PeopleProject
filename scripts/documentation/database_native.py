"""Карта внешней структуры ЛК, полученная из безопасных metadata, без исходного SQL или значений."""
import json
from pathlib import Path


def native_data_pages(text, grid, width, page_break, spacer):
    """Возвращает справочник 18 таблиц ЛК, не объединяя их с локальными FK и lkstudent."""
    root = Path(__file__).resolve().parents[2]
    schema = json.loads((root / 'docs/sdo/reference/host-lk-schema.json').read_text())
    if schema['tableCount'] != 18 or schema['columnCount'] != 148 or schema['foreignKeyCount'] != 0:
        raise ValueError('Изменена подтверждённая граница схемы ЛК; сначала проверьте metadata.')
    out = [text('Полученная структура ЛК: 9 декабря 2026', 'h1')]
    for value in [
        'Это отдельная внешняя база, не миграция нашей схемы мероприятий. По присланному DDL извлечены 18 таблиц и 148 полей. Строки людей не выгружались. Исходный дамп содержит DROP TABLE и не исполнялся. Архив/настройки подключений остаются приватными; ниже только структура.',
        'Внешние ключи не объявлены. Имена guid/student_guid/*_guid не создают физические FK и не определяют доверенную личность текущей сессии. Совпадение почты или имени не связывает профили. Права администратора из system_responsible_roles не выводятся.',
        'В этом наборе нет lkstudent, учебных групп и подтверждённого расписания. student_application_group — категории заявлений. Справочник студентов подключается отдельно профилем students; структура расписания всё ещё требуется от владельца.',
        'Источник: docs/sdo/reference/host-lk-schema.json. Клиент выгрузки 8.0.45, исходный сервер MySQL 8.4.10. Локальная MariaDB используется только для синтетических проверок, без изменения исходного DDL. Проверка lk — только совместимость чтения фиксированных колонок.',
    ]:
        out.append(text(value))
    rows = [[text(x, 'white') for x in ['Область', 'Конфигурация', 'Проверка/ограничение']]]
    for row in [
        ('БД мероприятий', 'appConfigFile и явный серверный POKEMON_CONFIG', 'Прежние транзакции/локальный users.id; native identity mapping не угадывается'),
        ('БД существующего ЛК', 'profiles.lk + приватный settingsFile', '18 таблиц; SELECT metadata и WHERE 1=0; без чтения записей'),
        ('Внешний lkstudent', 'profiles.students + отдельный settingsFile', 'Минимальный roster; zachetka - ключ, доверенную личность подтверждает движок'),
        ('Расписание', 'profiles.schedule; схема не получена', 'SCHEMA_UNKNOWN; запросы по догадке и импорт отсутствуют')
    ]:
        rows.append([text(x, 'cell') for x in row])
    out += [grid(rows, [width*.2, width*.32, width*.48]), spacer(1, 10),
            text('CLI: EVENTS_PORTAL_CONFIG=/private/svgu.php bash scripts/php.sh scripts/sdo/portal-db-check.php lk --text', 'code'),
            text('По HTTP CLI возвращает пустой404 до чтения настроек. Пустой allowlist запрещает сеть. Удалённый MySQL требует TLS/CA. По текущему решению реквизиты задаются закрытыми конфигами и CLI; нативная страница не регистрируется.', 'small'), page_break()]
    for number, table in enumerate(schema['tables']):
        if number and number % 2 == 0:
            out.append(page_break())
        out += [text(table['name'], 'h2'),
                text('PK: ' + ', '.join(table['primaryKey']) + '; engine: ' + table['engine']
                     + '; collation: ' + table['collation'] + '; FK не объявлены.', 'small')]
        rows = [[text(x, 'white') for x in ['Поле', 'Тип из DDL', 'NULL', 'Автонумерация']]]
        for column in table['columns']:
            rows.append([text(column['name'], 'code'), text(column['type'], 'code'),
                         text('да' if column['nullable'] else 'нет', 'cell'),
                         text('да' if column['autoIncrement'] else '-', 'cell')])
        out += [grid(rows, [width*.41, width*.33, width*.1, width*.16]), spacer(1, 8)]
        if table['indexes']:
            out.append(text('Вторичный индекс: student_account_service_guid; уникальность не объявлена.', 'small'))
    out.append(page_break())
    return out
