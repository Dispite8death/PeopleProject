"""Справочник контрактов исходников; не придумывает отсутствующие параметры."""
from collections import defaultdict
from html import escape
from reportlab.platypus import Spacer, PageBreak
from guide_render import WIDTH, anchor, heading, para, table


def php_entry(symbol, sty):
    """Формирует описание ровно одного извлечённого PHP-символа."""
    name = escape(symbol['symbol'])
    result = [para('<a name="' + anchor(symbol) + '"/>' + name, sty['h3'], True)]
    result.append(para(symbol['signature'], sty['code']))
    result.append(para(symbol['summary'] or 'PHPDoc в исходнике пока отсутствует; сигнатура приведена дословно.', sty['small']))
    if symbol['params']:
        result.append(para('Вход: ' + '\n'.join(symbol['params']), sty['small']))
    else:
        result.append(para('Вход: в сигнатуре нет параметров.' if '()' in symbol['signature'] else 'Вход: см. точную сигнатуру; PHPDoc @param отсутствует.', sty['small']))
    result.append(para('Выход: ' + (symbol['returns'] or 'В исходном PHPDoc не указан; см. тип сигнатуры.'), sty['small']))
    if symbol['throws']:
        result.append(para('Ошибки: ' + '\n'.join(symbol['throws']), sty['small']))
    if symbol['tables']:
        result.append(para('Таблицы прямых SQL: ' + ', '.join(symbol['tables']), sty['small']))
    result.append(para('Исходник: ' + symbol['file'] + ':' + str(symbol['line']) + '; тело ' + str(symbol['lines']) + ' строк.', sty['small']))
    result.append(Spacer(1, 4))
    return result


def php_reference(symbols, sty):
    """Группирует полный PHP-каталог по исходному файлу без искусственного уплотнения функций."""
    result = [PageBreak(), heading('Справочник PHP: все именованные функции и методы', 'php-reference', sty)]
    result.append(para('Точные сигнатуры и PHPDoc извлечены без выполнения приложения. Таблицы перечислены только для прямого SQL в теле; вызванные помощники могут иметь дополнительные эффекты. Функции traits указаны по имени trait, который включён в WorkspaceService.', sty['body']))
    grouped = defaultdict(list)
    for symbol in symbols:
        grouped[symbol['file']].append(symbol)
    for file, items in sorted(grouped.items()):
        result.append(para(file, sty['h2']))
        for symbol in items:
            result.extend(php_entry(symbol, sty))
    return result


def js_entry(symbol, sty):
    """Показывает JSDoc и реальную сигнатуру JS; неизвестный return честно помечает."""
    title = symbol.get('qualifiedSymbol', symbol.get('symbol', symbol.get('name', '')))
    result = [para(title, sty['h3'])]
    signature = symbol.get('signature', '')
    if isinstance(signature, list):
        signature = title + '(' + ', '.join(signature) + ')'
    if signature:
        result.append(para(signature, sty['code']))
    result.append(para(symbol.get('purpose', symbol.get('summary', '')) or 'Описание отсутствует в исходном JSDoc.', sty['small']))
    params = symbol.get('parameters', symbol.get('params', []))
    if params:
        values = [p if isinstance(p, str) else p['name'] + ': ' + p.get('type', '') + ' - ' + p.get('description', '') for p in params]
        result.append(para('Вход: ' + '\n'.join(values), sty['small']))
    returns = symbol.get('returns', '')
    result.append(para('Выход: ' + (returns if returns and returns != 'unknown' else 'Тип не указан в исходном JSDoc; не подменён догадкой генератора.'), sty['small']))
    if symbol.get('effects'):
        result.append(para('Эффекты: ' + ' '.join(symbol['effects']), sty['small']))
    result.append(para('Исходник: ' + symbol['file'] + (':' + str(symbol['line']) if symbol.get('line') else ''), sty['small']))
    return result


def js_reference(symbols, sty):
    """Сохраняет все именованные JS-функции/методы из проверенного frontend-каталога."""
    result = [PageBreak(), heading('Справочник JavaScript: интерфейс и провайдеры', 'js-reference', sty)]
    result.append(para('Каталог подготовлен из JSDoc и исходных объявлений. UI не является границей безопасности: PHP повторяет проверки независимо от доступности кнопки. Демонстрационные модули сохранены для legacy, но не подключают реальные данные в sdo.', sty['body']))
    grouped = defaultdict(list)
    for symbol in symbols:
        grouped[symbol['file']].append(symbol)
    for file, items in sorted(grouped.items()):
        result.append(para(file, sty['h2']))
        for symbol in items:
            result.extend(js_entry(symbol, sty))
    return result
