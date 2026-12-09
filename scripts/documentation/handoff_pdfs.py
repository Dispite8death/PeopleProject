"""Пересоздаёт шесть публичных справочников передачи из собственных Markdown, без сети и конфигов."""
from pathlib import Path
from handbook_render import render

ROOT = Path(__file__).resolve().parents[2]
DOCUMENTS = [
    ('KOPCHENKO-BRIEF.md', 'Краткое описание модуля.pdf', 'Краткая передача модуля'),
    ('KOPCHENKO-TECHNICAL.md', 'Техническое описание модуля.pdf', 'Техническая передача модуля'),
    ('EXTERNAL-DATA-REFERENCE.md', 'Подключения и персональные данные.pdf', 'Подключения и персональные данные'),
    ('DEPLOY-LK.md', 'Установка модуля в ЛК.pdf', 'Установка в ЛК СВГУ'),
    ('ONEC-PLUGIN-GUIDE.md', 'Обработка 1С - установка и работа.pdf', 'Обработка 1С: установка и работа'),
    ('NOTIFICATIONS-REFERENCE.md', 'Уведомления и настройки.pdf', 'Уведомления и переключатели'),
]


def main():
    """Проверяет все источники до начала генерации; затем обновляет только output/pdf публичными PDF."""
    for source, _, _ in DOCUMENTS:
        if not (ROOT / 'docs/sdo' / source).is_file():
            raise FileNotFoundError(source)
    for source, target, title in DOCUMENTS:
        appendices = [ROOT / 'docs/sdo/ONEC-REGISTRATION.md'] if source == 'ONEC-PLUGIN-GUIDE.md' else []
        pictures = onec_illustrations() if source == 'ONEC-PLUGIN-GUIDE.md' else []
        render(ROOT / 'docs/sdo' / source, ROOT / 'output/pdf' / target, title,
               appendices=appendices, illustrations=pictures)
        print(target)


def onec_illustrations():
    """Возвращает реальные изображения ручного синтетического прогона, без макетов и настоящих профилей."""
    folder = ROOT / 'docs/sdo/images'
    return [
        {'file': folder / 'onec-request-card.png', 'title': 'Карточка заявки в настоящей учебной 1С',
         'caption': 'Снимок предоставлен пользователем 10 декабря. Из формы 1С создана заявка в локальном PHP; после ответа Веры карточка показывает одного участника и два ожидаемых ответа. Это учебная Linux-платформа, не университетская Windows ПРОФ.'},
        {'file': folder / 'student-request-card.jpg', 'title': 'Та же заявка в студенческом разделе',
         'caption': 'Снимок браузера локального стенда 10 декабря. Использованы настоящий Router/View ЛК и собственный модуль, вымышленная личность и отдельная тестовая БД. Показаны ФИО организатора и ответ студента; технический UUID 1С студенту не выдаётся. Рассылка выключена.'},
    ]


if __name__ == '__main__':
    main()
