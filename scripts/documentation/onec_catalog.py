"""Статические контракты собственных модулей 1С: читает BSL, не запускает платформу и конфиги."""
from pathlib import Path
import re


DECLARATION = re.compile(r'^\s*(Функция|Процедура)\s+([\wЁё]+)\s*\(', re.I)
ENDING = re.compile(r'^\s*Конец(?:Функции|Процедуры)\s*$', re.I)


def preceding_comments(lines, index):
    """Возвращает русский комментарий объявления; директивы контекста не считаются документацией."""
    found = []
    for line in reversed(lines[:index]):
        value = line.strip()
        if value.startswith('&') or value.startswith('#') or (not value and not found):
            continue
        if not value.startswith('//'):
            break
        found.append(value.removeprefix('//').strip())
    return '\n'.join(reversed(found))


def bsl_symbols(root):
    """Извлекает реальные границы именованных BSL-функций и процедур из исходников плагина."""
    result = []
    for path in sorted((root / 'integrations/onec/plugin').rglob('*.bsl')):
        lines = path.read_text(encoding='utf-8-sig').splitlines()
        for index, line in enumerate(lines):
            match = DECLARATION.match(line)
            if not match:
                continue
            end = next((n for n in range(index + 1, len(lines)) if ENDING.match(lines[n])), None)
            if end is None:
                raise ValueError('Незакрытая процедура собственного модуля 1С: ' + str(path))
            result.append({'language': 'bsl', 'file': str(path.relative_to(root)), 'line': index + 1,
                           'endLine': end + 1, 'lines': end - index + 1, 'symbol': match.group(2),
                           'signature': line.strip(), 'kind': match.group(1),
                           'exported': bool(re.search(r'\bЭкспорт\b', line, re.I)),
                           'summary': preceding_comments(lines, index)})
    return result


def onec_metadata(root):
    """Собирает безопасную карту источников; значения серверного JSON и бинарный EPF не читает."""
    symbols = bsl_symbols(root)
    files = sorted({item['file'] for item in symbols})
    return {'schemaVersion': 1, 'metadataOnly': True, 'containsSecrets': False,
            'sourceRoot': 'integrations/onec/plugin', 'format': 'external managed EPF',
            'target': 'Windows / 1С:Университет ПРОФ; релиз уточняется на месте',
            'servicePrefix': '/events/service/onec/v1', 'symbolCount': len(symbols),
            'files': [{'file': name, 'lines': len((root / name).read_text(encoding='utf-8-sig').splitlines())}
                      for name in files], 'symbols': symbols,
            'audit': {'functionsOver54': [item['symbol'] for item in symbols if item['lines'] > 54],
                      'filesOver300': [name for name in files if len((root / name).read_text(encoding='utf-8-sig').splitlines()) > 300],
                      'withoutDescription': [item['symbol'] for item in symbols if not item['summary']]}}
