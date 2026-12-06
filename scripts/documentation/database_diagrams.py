"""Читаемые ER-панели: одна FK-связь на строку, без пересечений и мелкого общего листа."""
from reportlab.lib import colors
from reportlab.platypus import Flowable

GREEN = colors.HexColor('#245b4b')
INK = colors.HexColor('#243d36')
PALE = colors.HexColor('#edf5f0')
GOLD = colors.HexColor('#a87924')


class RelationPanel(Flowable):
    """Рисует точные ссылки child.columns -> parent.columns по экспортированной metadata."""
    def __init__(self, relations: list, tables: dict, width: float):
        """Создаёт панель без данных пользовательских строк.
        Аргументы: relations - связи, tables - metadata таблиц, width - pt.
        Результат: новый Flowable. Меняет только объект; ошибки metadata передаются."""
        super().__init__()
        self.relations = relations
        self.tables = tables
        self.width = width
        self.height = len(relations) * 52 + 2

    def _box(self, x: float, y: float, table: str, columns: list, logical: bool) -> None:
        """Рисует один блок таблицы и её полей.
        Аргументы: x/y - pt, table - имя, columns - поля, logical - пунктир.
        Результат: None; меняет холст. Ошибки геометрии передаются."""
        canvas = self.canv
        width = (self.width - 106) / 2
        canvas.setFillColor(colors.HexColor('#fff8e8') if logical else PALE)
        canvas.setStrokeColor(GOLD if logical else colors.HexColor('#b8d2c3'))
        canvas.roundRect(x, y, width, 43, 5, fill=1, stroke=1)
        canvas.setFillColor(INK)
        canvas.setFont('DejaVu-Bold', 9)
        canvas.drawString(x + 10, y + 27, table)
        canvas.setFont('DejaVuMono', 8)
        canvas.drawString(x + 10, y + 11, ', '.join(columns))

    def _arrow(self, y: float, relation: dict) -> None:
        """Соединяет два блока и указывает допустимую кратность.
        Аргументы: y - pt, relation - metadata связи. Результат: None.
        Меняет холст; ошибка неизвестной таблицы останавливает генерацию."""
        canvas = self.canv
        left = (self.width - 106) / 2
        right = left + 106
        logical = relation.get('logical', False)
        canvas.setStrokeColor(GOLD if logical else GREEN)
        canvas.setFillColor(GOLD if logical else GREEN)
        if logical:
            canvas.setDash(3, 2)
        canvas.line(left + 3, y + 21, right - 5, y + 21)
        canvas.setDash()
        path = canvas.beginPath()
        path.moveTo(right - 5, y + 21)
        path.lineTo(right - 12, y + 25)
        path.lineTo(right - 12, y + 17)
        path.close()
        canvas.drawPath(path, stroke=0, fill=1)
        canvas.setFont('DejaVu-Bold', 7)
        canvas.drawCentredString((left + right) / 2, y + 30, 'логическая' if logical else 'FK')
        nullable = any(c['nullable'] for c in self.tables[relation['table']]['columns'] if c['name'] in relation['columns'])
        canvas.setFont('DejaVu', 6.7)
        canvas.drawCentredString((left + right) / 2, y + 7, 'без ограничения' if logical else ('NULL допустим' if nullable else 'NOT NULL'))
        if not logical:
            columns = set(relation['columns'])
            unique = any(index['unique'] and {c['name'] for c in index['columns']}.issubset(columns) for index in self.tables[relation['table']]['indexes'])
            canvas.setFont('DejaVu', 6.5)
            canvas.drawString(left + 5, y + 24, '0..1' if unique else '0..N')
            canvas.drawRightString(right - 5, y + 24, '0..1' if nullable else '1')

    def draw(self) -> None:
        """Отрисовывает все связи отдельными строками.
        Аргументы: нет; использует metadata объекта. Результат: None.
        Меняет холст; ошибки metadata/рисования передаются ReportLab."""
        right = (self.width + 106) / 2
        for number, relation in enumerate(self.relations):
            y = self.height - (number + 1) * 52 + 5
            logical = relation.get('logical', False)
            self._box(0, y, relation['table'], relation['columns'], logical)
            self._box(right, y, relation['targetTable'], relation['targetColumns'], logical)
            self._arrow(y, relation)
