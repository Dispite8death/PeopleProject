"""Оформление руководства: ReportLab, шрифты с кириллицей, оглавление и проверяемые ссылки."""
from pathlib import Path
from html import escape
import hashlib
from reportlab.lib import colors
from reportlab.lib.enums import TA_LEFT
from reportlab.lib.pagesizes import A4
from reportlab.lib.styles import ParagraphStyle, getSampleStyleSheet
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.platypus import BaseDocTemplate, Frame, PageTemplate, Paragraph, Spacer, PageBreak, Table, TableStyle
from reportlab.platypus.tableofcontents import TableOfContents

INK = colors.HexColor('#203B34')
GREEN = colors.HexColor('#235D4B')
PALE = colors.HexColor('#EDF4EF')
MUTED = colors.HexColor('#61756D')
WIDTH = A4[0] - 94


def register_fonts():
    """Регистрирует локальные DejaVu; отсутствие кириллицы останавливает сборку."""
    base = Path('/usr/share/fonts/truetype/dejavu')
    for name, filename in [('Body', 'DejaVuSans.ttf'), ('Bold', 'DejaVuSans-Bold.ttf'), ('Mono', 'DejaVuSansMono.ttf')]:
        pdfmetrics.registerFont(TTFont(name, str(base / filename)))
    pdfmetrics.registerFontFamily('Body', normal='Body', bold='Bold', italic='Body', boldItalic='Bold')


def styles():
    """Возвращает единые стили титула, связного текста, таблиц и справочника."""
    register_fonts()
    base = dict(fontName='Body', textColor=INK, leading=13.5, fontSize=9.3, spaceAfter=7)
    out = {'body': ParagraphStyle('body', **base)}
    out['small'] = ParagraphStyle('small', parent=out['body'], fontSize=8, leading=11, spaceAfter=4)
    out['code'] = ParagraphStyle('code', parent=out['small'], fontName='Mono', fontSize=7.7, leading=11, backColor=PALE, borderPadding=6)
    out['title'] = ParagraphStyle('title', fontName='Bold', fontSize=30, leading=36, textColor=GREEN, spaceAfter=20)
    out['h1'] = ParagraphStyle('h1', parent=out['body'], fontName='Bold', fontSize=20, leading=25, textColor=GREEN, spaceAfter=16, keepWithNext=True)
    out['h2'] = ParagraphStyle('h2', parent=out['body'], fontName='Bold', fontSize=12, leading=16, textColor=GREEN, spaceBefore=14, spaceAfter=8, keepWithNext=True)
    out['h3'] = ParagraphStyle('h3', parent=out['small'], fontName='Bold', fontSize=9.7, leading=13, spaceBefore=10, spaceAfter=5, keepWithNext=True)
    out['list'] = ParagraphStyle('list', parent=out['body'], fontSize=9, leading=12.5, spaceAfter=3)
    out['label'] = ParagraphStyle('label', parent=out['small'], fontName='Bold', textColor=GREEN)
    return out


def clean(text):
    """Нормализует только типографские тире, не изменяя смысл/идентификаторы контракта."""
    return str(text).replace('\u2011', '-').replace('—', '-').replace('–', '-').replace('\x00', '')


def para(text, style, markup=False):
    """Экранирует исходные комментарии и сигнатуры перед передачей PDF-разметчику."""
    value = clean(text)
    if not markup:
        value = escape(value).replace('\n', '<br/>')
    return Paragraph(value, style)


def anchor(symbol):
    """Создаёт устойчивую безопасную внутреннюю ссылку по файлу и имени символа."""
    key = symbol['file'] + ':' + symbol.get('symbol', symbol.get('name', ''))
    return 's' + hashlib.sha256(key.encode()).hexdigest()[:20]


def table(rows, widths, sty, header=True):
    """Строит переносимую таблицу с повторяемой шапкой и текстом без обрезки."""
    data = [[para(cell, sty['small']) if isinstance(cell, str) else cell for cell in row] for row in rows]
    result = Table(data, colWidths=widths, repeatRows=1 if header else 0, hAlign='LEFT')
    commands = [('VALIGN', (0, 0), (-1, -1), 'TOP'), ('LEFTPADDING', (0, 0), (-1, -1), 7),
                ('RIGHTPADDING', (0, 0), (-1, -1), 7), ('TOPPADDING', (0, 0), (-1, -1), 6),
                ('BOTTOMPADDING', (0, 0), (-1, -1), 6), ('LINEBELOW', (0, 0), (-1, -1), .3, colors.HexColor('#D9E3DC'))]
    if header:
        commands += [('BACKGROUND', (0, 0), (-1, 0), PALE)]
    result.setStyle(TableStyle(commands))
    return result


class GuideDocument(BaseDocTemplate):
    """Добавляет закладки, содержательное оглавление и сквозные номера страниц."""
    def __init__(self, path, sty):
        super().__init__(str(path), pagesize=A4, leftMargin=47, rightMargin=47, topMargin=47, bottomMargin=43,
                         title='ПОКЕМОН - руководство разработчика, ветка sdo', author='Агент Codex')
        self.sty = sty
        frame = Frame(self.leftMargin, self.bottomMargin, WIDTH, self.height, id='main', leftPadding=0, rightPadding=0, topPadding=0, bottomPadding=0)
        self.addPageTemplates(PageTemplate(id='pages', frames=frame, onPage=self.page_chrome))

    def page_chrome(self, canvas, doc):
        """Рисует верхний ориентир и номер страницы, не пересекающиеся с текстом."""
        canvas.saveState()
        canvas.setFillColor(MUTED); canvas.setFont('Body', 7.3)
        canvas.drawString(47, A4[1] - 26, 'ПОКЕМОН / SDO / РУКОВОДСТВО РАЗРАБОТЧИКА')
        canvas.drawString(47, 23, 'Текст подготовлен агентом Codex')
        canvas.drawRightString(A4[0] - 47, 23, str(doc.page))
        canvas.restoreState()

    def afterFlowable(self, flowable):
        """Привязывает заголовок к оглавлению и PDF-outline после фактической вёрстки."""
        if isinstance(flowable, Paragraph) and hasattr(flowable, 'toc_key'):
            key = flowable.toc_key; title = flowable.getPlainText(); level = flowable.toc_level
            self.canv.bookmarkPage(key)
            self.canv.addOutlineEntry(title, key, level=level, closed=False)
            self.notify('TOCEntry', (level, title, self.page, key))


def heading(text, key, sty, level=0):
    """Возвращает заголовок с устойчивой закладкой для оглавления."""
    result = para(text, sty['h1'] if level == 0 else sty['h2'])
    result.toc_key = key; result.toc_level = level
    return result


def toc(sty):
    """Создаёт автоматическое двухпроходное оглавление с номерами итоговой вёрстки."""
    result = TableOfContents()
    result.tableStyle.add('TOPPADDING', (0, 0), (-1, -1), 0)
    result.tableStyle.add('BOTTOMPADDING', (0, 0), (-1, -1), 0)
    result.levelStyles = [ParagraphStyle('toc0', fontName='Body', fontSize=9, leading=14, textColor=INK,
                                         leftIndent=0, firstLineIndent=0, spaceBefore=5),
                          ParagraphStyle('toc1', fontName='Body', fontSize=8, leading=11, textColor=MUTED, leftIndent=12, firstLineIndent=0, spaceBefore=1)]
    return result
