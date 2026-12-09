#!/usr/bin/env python3
"""Создаёт PDF карты БД из безопасного metadata JSON; не подключается к университетским системам."""
from pathlib import Path
import json
from html import escape

from reportlab.lib import colors
from reportlab.lib.enums import TA_LEFT
from reportlab.lib.pagesizes import A4, landscape
from reportlab.lib.styles import ParagraphStyle, getSampleStyleSheet
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.platypus import SimpleDocTemplate, Paragraph, Spacer, PageBreak, Table, TableStyle, KeepTogether

from database_content import TABLES, DOMAINS, column_meaning, table_domain
from database_diagrams import RelationPanel, GREEN, INK
from database_mvc import mvc_data_pages
from database_native import native_data_pages

ROOT = Path(__file__).resolve().parents[2]
SOURCE = ROOT / 'docs/sdo/database-schema.json'
OUTPUT = ROOT / 'output/pdf/Карта базы данных.pdf'
PAGE = landscape(A4)
WIDTH = PAGE[0] - 80
STYLES = {}


def typography() -> None:
    """Регистрирует DejaVu и стили русского PDF.
    Аргументы: нет. Результат: None. Меняет только реестр шрифтов и STYLES.
    Ошибки: отсутствие файлов шрифта либо неверный формат шрифта."""
    fonts = Path('/usr/share/fonts/truetype/dejavu')
    for name, filename in [('DejaVu','DejaVuSans.ttf'),('DejaVu-Bold','DejaVuSans-Bold.ttf'),('DejaVuMono','DejaVuSansMono.ttf')]:
        pdfmetrics.registerFont(TTFont(name, str(fonts / filename)))
    specs = {
        'body': ('DejaVu', 9, 13, INK), 'small': ('DejaVu', 8, 11, INK),
        'code': ('DejaVuMono', 7.4, 10, INK), 'cell': ('DejaVu', 8, 10.8, INK),
        'tiny': ('DejaVu', 7.2, 9.8, INK), 'label': ('DejaVu-Bold', 9, 12, GREEN),
        'title': ('DejaVu-Bold', 29, 36, GREEN), 'h1': ('DejaVu-Bold', 18, 23, GREEN),
        'h2': ('DejaVu-Bold', 12, 17, GREEN), 'white': ('DejaVu-Bold', 8, 11, colors.white),
    }
    for name, (font, size, leading, color) in specs.items():
        STYLES[name] = ParagraphStyle(name, fontName=font, fontSize=size, leading=leading, textColor=color,
            spaceAfter=7 if name not in ('cell','tiny','white','code') else 0, keepWithNext=name in ('h1','h2'))


def text(value, style='body') -> Paragraph:
    """Экранирует schema-значение и создаёт русский Paragraph.
    Аргументы: value - значение, style - ключ STYLES. Результат: Paragraph.
    Ошибки: неизвестный стиль. Дисковые и сетевые операции отсутствуют."""
    raw = str(value).replace('\u2011','-').replace('\u2013','-').replace('\u2014','-')
    return Paragraph(escape(raw).replace('\n','<br/>'), STYLES[style])


def grid(rows: list, widths: list, *, header=True) -> Table:
    """Создаёт таблицу с повторяемой шапкой и переносами.
    Аргументы: rows - ячейки, widths - ширины pt, header - повтор шапки.
    Результат: Table. Ошибки: некорректная геометрия. Внешних изменений нет."""
    table = Table(rows, colWidths=widths, repeatRows=1 if header else 0, hAlign='LEFT')
    rules = [('VALIGN',(0,0),(-1,-1),'TOP'),('LEFTPADDING',(0,0),(-1,-1),7),('RIGHTPADDING',(0,0),(-1,-1),7),
             ('TOPPADDING',(0,0),(-1,-1),5),('BOTTOMPADDING',(0,0),(-1,-1),5),
             ('LINEBELOW',(0,0),(-1,0),.5,GREEN),('LINEBELOW',(0,1),(-1,-1),.25,colors.HexColor('#dce8df'))]
    if header:
        rules += [('BACKGROUND',(0,0),(-1,0),GREEN),('ROWBACKGROUNDS',(0,1),(-1,-1),[colors.white,colors.HexColor('#f5f8f5')])]
    table.setStyle(TableStyle(rules))
    return table


def footer(canvas, doc) -> None:
    """Рисует единую навигацию и номер страницы без личных данных.
    Аргументы: canvas - холст PDF, doc - текущий документ и его номер страницы.
    Результат: None; изменяет только холст. Ошибки рисования передаются вызывающему."""
    canvas.saveState()
    canvas.setStrokeColor(colors.HexColor('#cadbd0'))
    canvas.line(40, PAGE[1]-33, PAGE[0]-40, PAGE[1]-33)
    canvas.setFillColor(GREEN)
    canvas.setFont('DejaVu-Bold', 8)
    canvas.drawString(40, PAGE[1]-24, 'ПОКЕМОН / SDO - карта базы данных')
    canvas.setFont('DejaVu', 7.5)
    canvas.setFillColor(colors.HexColor('#64796e'))
    canvas.drawString(40, 21, 'Текст подготовлен агентом Codex. Структура БД без пользовательских записей.')
    canvas.drawRightString(PAGE[0]-40, 21, str(doc.page))
    canvas.restoreState()


def cover(schema: dict) -> list:
    """Создаёт вводные страницы с границами данных и решениями SDO.
    Аргументы: schema - безопасная metadata структуры. Результат: список Flowable.
    Ошибки: отсутствие обязательных metadata. Дисковые и сетевые операции отсутствуют."""
    count = sum(len(t['columns']) for t in schema['tables'])
    story = [Spacer(1,32),text('АРХИТЕКТУРА ДАННЫХ / ВЕТКА SDO','label'),text('Карта базы данных','title'),
        text('ПОКЕМОН: локальная подготовка MVC-раздела существующего ЛК студента. Приглашения ожидаются из отдельного плагина «1С:Университет ПРОФ» без изменения типовой конфигурации.'),
        Spacer(1,12),text(f"Таблиц: {len(schema['tables'])} • полей: {count} • внешних ключей: {len(schema['relations'])}",'h1'),
        text('PHP 8.5 / MariaDB / миграции 001-018. Обновлено 10 декабря 2026; добавлены direct workflow и отдельные связи студентов/авторов 1С.'),
        text('Документ построен по information_schema отдельной синтетической БД peopleproject_sdo_test на 127.0.0.1:13327. Это снимок структуры, а не выгрузка записей. Пароли, Bearer-токены и настоящие персональные данные в PDF отсутствуют.'),
        Spacer(1,12),text('Как читать','h2'),
        text('Сначала актуальные границы MVC и справочный внешний lkstudent. Затем существующие домены/карты FK/полный словарь локальной БД. Внешний источник не добавлен в локальные FK и не объявлен копией пользователей.'),
        text('Движок и структура БД ЛК получены и изучены приватно. Его существующие файлы не менялись. Доверенные callbacks личности/прав ещё согласуются; самостоятельный CAS-вход не включается. Номер zachetka подтверждён как ключ сопоставления; новая локальная проекция хранит только необходимые имя, связь, группу и контакт.'),PageBreak(),
        text('Существующая самостоятельная схема: контекст','h1'),
        text('Ниже перечислены ранее реализованные механики. Новые границы7 декабря не подтверждают их готовность как контрактов настоящего ЛК/1С. В частности, прежний POST создания заявки нельзя считать договором приёма персональных приглашений.')]
    items = [
        ('Справочник людей и групп','Авторитетный общий каталог вуза, точный продукт которого ещё уточняется, предоставляет согласованный JSON или файл с устойчивыми внешними ID. Карточки могут заполняться из «1С:Университет ПРОФ» и других систем. Синхронизация сохраняет локальные проекции; отсутствие человека в снимке не означает удаление.'),
        ('Локальная привязка','directory_users связывает provider + external_id и CAS login_id с users.id. Совпадение email не доказывает тождество: коллизия требует ручного решения. Совпавшее название группы также нельзя автоматически считать устойчивым ID. Справочник не назначает admin.'),
        ('Заявка из 1С','Новый teacherAPI использует source+UUID текущего пользователя и его полное имя. onec_teacher_identities отделяет автора 1С от центрального каталога. integration_requests связывает заявки, integration_receipts и idempotency_results предотвращают дубли.'),
        ('Единый вход','Использование CAS вузом подтверждено, но локально интеграция по умолчанию выключена. Подготовленный адаптер проверяет ticket сервером и связывает login_id с directory_users, затем проверяет directory_enabled и роль портала. Пароль центральной учётки не передаётся и не хранится в приложении.'),
        ('Direct и совместимость','Новый teacherAPI вызывает createDirect: персональные приглашения сразу студентам без кураторов/старост. approval остаётся для старых данных. Ответы, резерв, автозамена и проверка актуальности уведомлений общие. MAX/привязки и почта по умолчанию выключены.'),
    ]
    for title, body in items:
        story += [text(title,'h2'),text(body)]
    story += [text('CAS и продукт «1С:Университет ПРОФ» подтверждены. Версия/атрибуты CAS, конфигурация 1С, источник общего каталога и правила обмена согласуются отдельно. В локальном профиле интеграции и внешние отправки выключены по умолчанию.','small'),PageBreak()]
    return story


def catalog(schema: dict) -> list:
    """Показывает все таблицы по доменам, включая таблицы без FK.
    Аргументы: schema - metadata для единого интерфейса. Результат: список Flowable.
    Ошибки: неполный словарь TABLES. Внешних изменений нет."""
    story = [text('Обзор доменов','h1')]
    rows = [[text('Домен','white'),text('Таблицы','white'),text('Назначение','white')]]
    for domain, names in DOMAINS.items():
        rows.append([text(domain,'cell'),text('\n'.join(names),'code'),text('; '.join(TABLES[n][0] for n in names),'cell')])
    table = grid(rows,[135,310,WIDTH-445])
    table.setStyle(TableStyle([('TOPPADDING',(0,0),(-1,-1),2),('BOTTOMPADDING',(0,0),(-1,-1),2)]))
    story += [table,Spacer(1,7),
        text('PK - первичный ключ. UQ - участие в уникальном индексе. I - обычный индекс. FK - физический внешний ключ. Участие поля в составном UQ не делает это поле уникальным отдельно. NULL указан независимо от наличия DEFAULT.','small'),
        text('Локальные users.email/password_hash - это не учётные данные CAS. Сервисные endpoint/token/SMTP-password не входят в directory_sources и не входят в эту схему: они находятся в закрытом PHP-конфиге.','small'),PageBreak()]
    return story


def diagrams(schema: dict) -> list:
    """Разбивает ER-связи по доменам и отмечает логические ссылки квоты.
    Аргументы: schema - таблицы и связи. Результат: список Flowable.
    Ошибки: неизвестная таблица. Внешних изменений нет."""
    by_name = {table['name']:table for table in schema['tables']}
    story = []
    for domain, names in DOMAINS.items():
        relations = [r for r in schema['relations'] if r['table'] in names]
        if domain == 'Почта и уведомления':
            for source, column, target, target_column in [('email_quota_usage','account_key','email_quota_accounts','account_key'),('email_quota_usage','outbox_id','email_outbox','id')]:
                relations.append({'table':source,'columns':[column],'targetTable':target,'targetColumns':[target_column],'logical':True})
        story += [text('Связи: ' + domain,'h1'),text('Слева - ссылающаяся таблица, справа - владелец ключа. Сплошная стрелка - FK. Слева 0..N/0..1: сколько дочерних строк может ссылаться на одну родительскую. Справа 1/0..1: обязательная/необязательная ссылка.','small')]
        story += [RelationPanel(relations,by_name,WIDTH)]
        unlinked = [n for n in names if not any(r['table']==n for r in schema['relations'])]
        if unlinked:
            story += [Spacer(1,7),text('Без исходящих FK в этом домене: ' + ', '.join(unlinked) + '. Их поля и индексы полностью описаны в словаре.','small')]
        if domain == 'Почта и уведомления':
            story += [text('Пунктир - логическая связь без FK. Журнал квоты переживает удаление outbox; очистка очереди не освобождает использованные слоты.','small')]
        story += [PageBreak()]
    return story


def key_marks(table: dict, name: str, relations: list) -> str:
    """Определяет PK/UQ/I/FK, учитывая составные индексы.
    Аргументы: table - таблица, name - столбец, relations - исходящие FK.
    Результат: строка меток либо «-». Ошибки структуры передаются; изменений нет."""
    marks = []
    for index in table['indexes']:
        if name not in [c['name'] for c in index['columns']]:
            continue
        mark = 'PK' if index['name']=='PRIMARY' else 'UQ' if index['unique'] else 'I'
        if mark not in marks:
            marks.append(mark)
    if any(name in r['columns'] for r in relations):
        marks.append('FK')
    return ', '.join(marks) or '-'


def index_description(index: dict) -> str:
    """Описывает индекс, порядок полей, уникальность, префикс и тип.
    Аргументы: index - одна запись metadata индекса. Результат: строка описания.
    Ошибки: неполная metadata. Внешних изменений нет."""
    columns = []
    for item in index['columns']:
        name = item['name'] or '(expression)'
        if item['prefixLength'] is not None:
            name += '(' + str(item['prefixLength']) + ')'
        if item['order'] == 'D':
            name += ' DESC'
        columns.append(name)
    kind = 'PRIMARY' if index['name']=='PRIMARY' else 'UNIQUE' if index['unique'] else 'INDEX'
    return index['name'] + ': ' + kind + ' (' + ', '.join(columns) + '), ' + index['type']


def dictionary_table(table: dict, relations: list, domain: str | None = None) -> list:
    """Готовит словарь одной таблицы без значений пользовательских строк.
    Аргументы: table - metadata, relations - исходящие FK, domain - шапка раздела.
    Результат: список Flowable. Ошибки: неизвестное поле; внешних изменений нет."""
    name = table['name']
    label, meaning = TABLES[name]
    story = ([text(domain,'h1')] if domain else []) + [text(name + ' - ' + label,'h2'),text(meaning,'small'),
        text('Engine: ' + str(table['engine']) + '; collation: ' + str(table['collation']) + '.','tiny')]
    rows = [[text(h,'white') for h in ['Поле / '+name,'SQL-тип','NULL','Ключи','DEFAULT / EXTRA','Назначение']]]
    for column in table['columns']:
        default = 'NULL / не задан' if column['defaultValue'] is None else str(column['defaultValue'])
        if column['extra']:
            default += '\n' + column['extra']
        description = column_meaning(name,column['name'])
        if column['collation'] and column['collation'] != table['collation']:
            description += ' Collation: ' + column['collation'] + '.'
        rows.append([text(column['name'],'code'),text(column['type'],'code'),text('да' if column['nullable'] else 'нет','cell'),
            text(key_marks(table,column['name'],relations),'tiny'),text(default,'tiny'),text(description,'cell')])
    story += [grid(rows,[135,111,41,56,105,WIDTH-448]),Spacer(1,5)]
    story += [text('Индексы и ограничения: ' + name,'tiny')]
    for index in table['indexes']:
        story += [text(name + ': ' + index_description(index),'code')]
    for relation in relations:
        description = name + ': ' + relation['name'] + ': (' + ', '.join(relation['columns']) + ') -> ' + relation['targetTable'] + '(' + ', '.join(relation['targetColumns']) + '); ON DELETE ' + relation['onDelete'] + ', ON UPDATE ' + relation['onUpdate']
        story += [text(description,'code')]
    for check in table.get('checks',[]):
        story += [text(name + ': CHECK ' + check['name'] + ': ' + check['clause'],'code')]
    story += [Spacer(1,12)]
    return [KeepTogether(story)]


def dictionary(schema: dict) -> list:
    """Собирает полный словарь, начиная каждый домен с новой страницы.
    Аргументы: schema - безопасная metadata. Результат: список Flowable.
    Ошибки: неизвестное поле/таблица. Внешних изменений нет."""
    story = [text('Полный словарь данных','h1'),
        text('Значения DEFAULT приведены как metadata MariaDB. «NULL / не задан» означает, что отдельное значение по умолчанию не объявлено в metadata; возможность NULL указана в соседнем столбце. Составные ключи нужно читать целиком.','small')]
    by_name = {table['name']:table for table in schema['tables']}
    for position, (domain, names) in enumerate(DOMAINS.items()):
        if position:
            story += [PageBreak()]
        for number, name in enumerate(names):
            relations = [r for r in schema['relations'] if r['table']==name]
            story += dictionary_table(by_name[name],relations,domain if number == 0 else None)
    return story


def main() -> None:
    """Создаёт PDF из metadata JSON, не читая приватные конфиги и строки БД.
    Аргументы: нет; пути SOURCE/OUTPUT заданы в модуле. Результат: None.
    Создаёт PDF и папку вывода. Ошибки чтения/схемы/рендеринга прерывают генерацию."""
    schema = json.loads(SOURCE.read_text())
    if not schema.get('metadataOnly') or schema.get('containsPersonalData') or schema.get('containsSecrets'):
        raise RuntimeError('Допускается только безопасный экспорт metadata.')
    assert set(TABLES)=={t['name']for t in schema['tables']}
    for table in schema['tables']:
        table_domain(table['name'])
        for column in table['columns']:
            column_meaning(table['name'],column['name'])
    typography()
    OUTPUT.parent.mkdir(parents=True,exist_ok=True)
    story = cover(schema) + mvc_data_pages(text, grid, WIDTH, PageBreak, Spacer)
    story += native_data_pages(text, grid, WIDTH, PageBreak, Spacer)
    story += catalog(schema) + diagrams(schema) + dictionary(schema)
    doc = SimpleDocTemplate(str(OUTPUT),pagesize=PAGE,rightMargin=40,leftMargin=40,topMargin=48,bottomMargin=39,
        title='ПОКЕМОН SDO - полная карта базы данных',author='Агент Codex',pageCompression=1)
    doc.build(story,onFirstPage=footer,onLaterPages=footer)
    print('Created: ' + str(OUTPUT))


if __name__=='__main__':
    main()
