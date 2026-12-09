"""Небольшой renderer собственных Markdown-справочников в PDF; PHP/BSL и конфиги не исполняет."""
from html import escape
from pathlib import Path
import hashlib
import re
import textwrap
from reportlab.lib import colors
from reportlab.lib.pagesizes import A4, landscape
from reportlab.platypus import BaseDocTemplate, Frame, PageTemplate, Paragraph, Spacer
from reportlab.platypus import PageBreak, NextPageTemplate, LongTable, TableStyle, Image, Preformatted
from guide_render import styles, WIDTH, MUTED, GREEN, PALE, toc


def inline(value):
    """Экранирует исходный текст; поддерживает только безопасное выделение, без сырого HTML."""
    value = escape(str(value)).replace('\u2011', '-').replace('—', '-').replace('–', '-')
    value = re.sub(r'`([^`]+)`', r'<font name="Mono">\1</font>', value)
    value = re.sub(r'\*\*([^*]+)\*\*', r'<b>\1</b>', value)
    value = re.sub(r'\[([^\]]+)\]\(([^)]+)\)', r'\1 (\2)', value)
    value = value.replace('[ПДн]', '<font color="#A3333D"><b>[ПДн]</b></font>')
    return value


def paragraph(value, sty):
    """Возвращает переносимый Paragraph с разрывами длинных путей и кириллицей."""
    return Paragraph(inline(value), sty)


class Handbook(BaseDocTemplate):
    """A4, оглавление, закладки и нумерация; не включает реальные данные профилей."""
    def __init__(self, target, title):
        """Создаёт документ по пути target; title — публичное название, не путь конфига."""
        super().__init__(str(target), pagesize=A4, leftMargin=47, rightMargin=47,
                         topMargin=48, bottomMargin=45, title=title, author='Агент Codex')
        self.short_title = title
        frame = Frame(47, 45, WIDTH, A4[1] - 93, id='main', leftPadding=0,
                      rightPadding=0, topPadding=0, bottomPadding=0)
        self.addPageTemplates(PageTemplate(id='pages', frames=frame, onPage=self.chrome))
        wide = landscape(A4)
        image_frame = Frame(47, 45, wide[0] - 94, wide[1] - 93, id='illustration',
                            leftPadding=0, rightPadding=0, topPadding=0, bottomPadding=0)
        self.addPageTemplates(PageTemplate(id='illustrations', frames=image_frame,
                                          pagesize=wide, onPage=self.illustration_chrome))

    def chrome(self, canvas, doc, page_size=A4):
        """Рисует короткий ориентир и номер вне полезной области страницы."""
        canvas.saveState()
        canvas.setFont('Body', 7)
        canvas.setFillColor(MUTED)
        canvas.drawString(47, page_size[1] - 25, 'ПОКЕМОН / МОДУЛЬ ЛК СВГУ / СПРАВОЧНИК')
        canvas.drawString(47, 23, 'Текст подготовлен агентом Codex')
        canvas.drawRightString(page_size[0] - 47, 23, str(doc.page))
        canvas.restoreState()

    def illustration_chrome(self, canvas, doc):
        """Сохраняет авторство и нумерацию на широких страницах настоящих скриншотов."""
        self.chrome(canvas, doc, landscape(A4))

    def afterFlowable(self, item):
        """Добавляет только настоящие заголовки в PDF outline/оглавление второго прохода."""
        if not hasattr(item, 'handbook_key'):
            return
        level = item.handbook_level
        title = item.getPlainText()
        self.canv.bookmarkPage(item.handbook_key)
        self.canv.addOutlineEntry(title, item.handbook_key, level=level, closed=False)
        self.notify('TOCEntry', (level, title, self.page, item.handbook_key))


def row_cells(line):
    """Разбирает таблицу Markdown, учитывая экранированный вертикальный разделитель."""
    return [cell.strip().replace('\\|', '|') for cell in re.split(r'(?<!\\)\|', line.strip().strip('|'))]


def grid(lines, sty):
    """Создаёт таблицу с повтором шапки; каждая ячейка сама переносит длинные пути."""
    parsed = [row_cells(line) for line in lines]
    rows = [parsed[0], *parsed[2:]]
    columns = len(rows[0])
    if any(len(row) != columns for row in rows):
        raise ValueError('Разное число столбцов Markdown-таблицы.')
    header = sty['small'].clone('table-header', fontName='Bold', textColor=colors.white, wordWrap='CJK')
    body = sty['small'].clone('table-body', leading=11.5, wordWrap='CJK')
    data = [[paragraph(cell, header if index == 0 else body) for cell in row]
            for index, row in enumerate(rows)]
    result = LongTable(data, colWidths=[WIDTH / columns] * columns, repeatRows=1,
                       hAlign='LEFT', splitInRow=1)
    result.setStyle(TableStyle([
        ('VALIGN', (0, 0), (-1, -1), 'TOP'), ('BACKGROUND', (0, 0), (-1, 0), GREEN),
        ('ROWBACKGROUNDS', (0, 1), (-1, -1), [colors.white, PALE]),
        ('LINEBELOW', (0, 0), (-1, -1), .3, colors.HexColor('#D7E3DC')),
        ('LEFTPADDING', (0, 0), (-1, -1), 7), ('RIGHTPADDING', (0, 0), (-1, -1), 7),
        ('TOPPADDING', (0, 0), (-1, -1), 6), ('BOTTOMPADDING', (0, 0), (-1, -1), 6)]))
    return result


def code_block(lines, sty):
    """Переносит только длинные строки кода для чтения; исходный файл остаётся в архиве без изменений."""
    wrapped = []
    for line in lines:
        wrapped.extend(textwrap.wrap(line, width=100, replace_whitespace=False,
                                     drop_whitespace=False) or [''])
    code_style = sty['code'].clone('source-block', fontSize=7.3, leading=10)
    return Preformatted('\n'.join(wrapped), code_style)


def markdown_story(path, sty):
    """Разбирает только нужные нашим справочникам заголовки, списки, таблицы, код и локальные картинки."""
    lines = path.read_text(encoding='utf-8').splitlines()
    out, index, number = [], 0, 0
    while index < len(lines):
        line = lines[index].strip()
        if not line or line.startswith('<!--'):
            index += 1
            continue
        if line.startswith('```'):
            end = index + 1
            while end < len(lines) and not lines[end].strip().startswith('```'):
                end += 1
            out += [code_block(lines[index + 1:end], sty), Spacer(1, 9)]
            index = end + 1
            continue
        if line.startswith('|') and index + 1 < len(lines) and re.match(r'^\s*\|[ :|-]+\|\s*$', lines[index + 1]):
            end = index + 2
            while end < len(lines) and lines[end].strip().startswith('|'):
                end += 1
            out += [grid(lines[index:end], sty), Spacer(1, 10)]
            index = end
            continue
        image = re.match(r'^!\[([^\]]*)\]\(([^)]+)\)$', line)
        if image:
            source = (path.parent / image[2]).resolve()
            item = Image(str(source))
            scale = min(WIDTH / item.imageWidth, 500 / item.imageHeight)
            item.drawWidth, item.drawHeight = item.imageWidth * scale, item.imageHeight * scale
            out += [item, paragraph(image[1], sty['small']), Spacer(1, 10)]
            index += 1
            continue
        heading = re.match(r'^(#{1,3})\s+(.+)$', line)
        if heading:
            level = min(len(heading[1]) - 1, 1)
            item = paragraph(heading[2], sty['h1'] if level == 0 else sty['h2'])
            key = hashlib.sha256(path.name.encode()).hexdigest()[:8]
            item.handbook_key, item.handbook_level = key + '-section-' + str(number), level
            number += 1
            out.append(item)
            index += 1
            continue
        group = [line]
        end = index + 1
        is_list = bool(re.match(r'^(?:[-*]|\d+\.)\s+', line))
        while end < len(lines) and lines[end].strip():
            nxt = lines[end].strip()
            if nxt.startswith(('#', '|', '```', '![')) or re.match(r'^(?:[-*]|\d+\.)\s+', nxt):
                break
            group.append(nxt)
            end += 1
        out.append(paragraph(' '.join(group), sty['list'] if is_list else sty['body']))
        index = end
    return out


def render(source, target, title, *, contents=False, appendices=(), illustrations=()):
    """Создаёт готовый PDF из одного публичного справочника; не читает окружение, конфиги или БД."""
    sty = styles()
    for name in ('body', 'small', 'list'):
        sty[name].allowWidows = 0
        sty[name].allowOrphans = 0
    sty['body'].wordWrap = 'CJK'
    sty['body'].leading = 12.6
    sty['body'].spaceAfter = 6
    sty['list'].wordWrap = 'CJK'
    sty['h1'].fontSize = 18
    sty['h1'].leading = 23
    sty['h2'].spaceBefore = 11
    sty['h2'].spaceAfter = 6
    story = []
    if contents:
        story += [paragraph(title, sty['title']), paragraph('10 декабря 2026 · ветка sdo', sty['small']),
                  paragraph('Содержание', sty['h2']), toc(sty), PageBreak()]
    story += markdown_story(source, sty)
    for appendix in appendices:
        story += [PageBreak(), *markdown_story(appendix, sty)]
    for illustration in illustrations:
        story += [NextPageTemplate('illustrations'), PageBreak(), paragraph(illustration['title'], sty['h1'])]
        picture = Image(str(illustration['file']))
        scale = min((landscape(A4)[0] - 94) / picture.imageWidth, 390 / picture.imageHeight)
        picture.drawWidth, picture.drawHeight = picture.imageWidth * scale, picture.imageHeight * scale
        story += [picture, Spacer(1, 12), paragraph(illustration['caption'], sty['small'])]
    target.parent.mkdir(parents=True, exist_ok=True)
    Handbook(target, title).multiBuild(story)
