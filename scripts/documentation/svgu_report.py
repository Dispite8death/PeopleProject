"""Собирает технический и отдельный понятный отчёт PDF по локальной интеграции ЛК."""
from argparse import ArgumentParser
import json
from pathlib import Path
from reportlab.lib.pagesizes import A4
from reportlab.platypus import BaseDocTemplate, Frame, PageTemplate, PageBreak, Spacer
from guide_render import WIDTH, GREEN, MUTED, heading, para, styles, toc
from svgu_report_content import overview_sections, technical_sections


ROOT = Path(__file__).resolve().parents[2]


class IntegrationReport(BaseDocTemplate):
    """Добавляет шапку, сквозную нумерацию, оглавление и закладки без внешних ресурсов."""

    def __init__(self, path, label, style):
        """Принимает путь PDF/название/стили; создаёт A4 с достаточными полями."""
        super().__init__(str(path), pagesize=A4, leftMargin=47, rightMargin=47,
                         topMargin=48, bottomMargin=46, title=label, author='Проект ПОКЕМОН')
        self.label = label
        self.style = style
        frame = Frame(47, 46, WIDTH, A4[1] - 94, id='body',
                      leftPadding=0, rightPadding=0, topPadding=0, bottomPadding=0)
        self.addPageTemplates(PageTemplate(id='report', frames=frame, onPage=self.chrome))

    def chrome(self, canvas, doc):
        """Рисует только короткую шапку/номер, вне области содержимого."""
        canvas.saveState()
        canvas.setFont('Body', 7)
        canvas.setFillColor(MUTED)
        canvas.drawString(47, A4[1] - 25, 'ПОКЕМОН / ЛК СВГУ / 9 ДЕКАБРЯ 2026')
        canvas.drawRightString(A4[0] - 47, 24, str(doc.page))
        canvas.restoreState()

    def afterFlowable(self, item):
        """Фиксирует действительные страницы заголовков во втором проходе сборки."""
        if not hasattr(item, 'toc_key'):
            return
        title = item.getPlainText()
        self.canv.bookmarkPage(item.toc_key)
        self.canv.addOutlineEntry(title, item.toc_key, level=0, closed=False)
        self.notify('TOCEntry', (0, title, self.page, item.toc_key))


def cover(sty, title, subtitle):
    """Создаёт отдельный титул с честной границей готовности без секретов или личных данных."""
    return [Spacer(1, 65), para('ПОКЕМОН', sty['label']), Spacer(1, 16),
            para(title, sty['title']), para(subtitle, sty['h2']), Spacer(1, 20),
            para('Локальная интеграция по полученным исходникам личного кабинета СВГУ', sty['body']),
            para('Состояние на 9 декабря 2026 года · ветка sdo', sty['small']), Spacer(1, 30),
            para('Движок не изменён. Настоящие подключения не выполнялись. '
                 'Неизвестные права и идентификаторы закрыты по умолчанию.', sty['body']), PageBreak()]


def build_report(path, title, subtitle, sections, technical):
    """Собирает один PDF; тексты экранируются, переносы/номера вычисляет ReportLab."""
    sty = styles()
    sty['h1'].fontSize = 16
    sty['h1'].leading = 21
    story = cover(sty, title, subtitle)
    if technical:
        story += [para('Содержание', sty['h1']), toc(sty), PageBreak()]
    for index, (section_title, paragraphs) in enumerate(sections):
        if index and index % 2 == 0:
            story.append(PageBreak())
        elif index:
            story.append(Spacer(1, 19))
        story.append(heading(section_title, ('t' if technical else 'o') + str(index), sty))
        story.extend(para(text, sty['body']) for text in paragraphs)
    path.parent.mkdir(parents=True, exist_ok=True)
    IntegrationReport(path, title, sty).multiBuild(story)


def main():
    """Читает только подготовленную сводку evidence и создаёт два разных финальных документа."""
    parser = ArgumentParser(description=__doc__)
    parser.add_argument('--evidence', type=Path, required=True)
    parser.add_argument('--output', type=Path, default=ROOT / 'output/pdf')
    args = parser.parse_args()
    evidence = json.loads(args.evidence.read_text())
    build_report(args.output / 'svgu-integration-technical.pdf', 'Интеграция ЛК: технический отчёт',
                 'Файлы, цепочки вызовов, конфиги, данные и проверки', technical_sections(evidence), True)
    build_report(args.output / 'svgu-integration-overview.pdf', 'Интеграция ЛК: понятный отчёт',
                 'Без программного кода: что выбрано, зачем и что получилось', overview_sections(evidence), False)
    print('Два отчёта PDF собраны.')


if __name__ == '__main__':
    main()
