#!/usr/bin/env python3
"""Обновляет публичный code-map и PDF по исходникам ветки sdo; секреты и БД не читает."""
import ast
import json
from pathlib import Path
import subprocess
import sys
from guide_render import GuideDocument, styles
from guide_content import guide_story

ROOT = Path(__file__).resolve().parents[2]


def python_symbols():
    """Извлекает точные сигнатуры и docstrings локальных SDO-утилит без исполнения модулей."""
    out = []
    for path in sorted((ROOT / 'scripts/sdo').glob('*.py')):
        source = path.read_text(); tree = ast.parse(source)
        for node in ast.walk(tree):
            if not isinstance(node, (ast.FunctionDef, ast.AsyncFunctionDef)):
                continue
            doc = ast.get_docstring(node) or ''
            out.append({'language': 'python', 'symbol': node.name, 'file': str(path.relative_to(ROOT)),
                        'line': node.lineno, 'endLine': node.end_lineno, 'signature': node.name + '(' + ast.unparse(node.args) + ')',
                        'summary': doc, 'params': [], 'returns': ast.unparse(node.returns) if node.returns else '',
                        'lines': node.end_lineno - node.lineno + 1})
    return out


def load_catalog():
    """Собирает только статические публичные контракты; runtime app_config не вызывается."""
    result = subprocess.run(['bash', 'scripts/php.sh', 'scripts/documentation/guide_catalog.php'], cwd=ROOT,
                            check=True, text=True, stdout=subprocess.PIPE)
    php = json.loads(result.stdout)['php']
    schema = json.loads((ROOT / 'docs/sdo/database-schema.json').read_text())
    known_tables = {t['name'] for t in schema['tables']}
    for symbol in php:
        symbol['tables'] = sorted(set(symbol['tables']) & known_tables)
    frontend = json.loads((ROOT / 'docs/sdo/frontend-map.json').read_text())
    for symbol in frontend['symbols']:
        symbol['language'] = 'javascript'
    manifest = json.loads((ROOT / 'docs/sdo/backend-map.json').read_text())
    return {'version': 1, 'profile': 'sdo', 'metadataOnly': True, 'containsSecrets': False, 'scope': 'PHP приложения/API/worker/SDO CLI, все JS-модули frontend, Python scripts/sdo. Без tests/private/legacy deployment tooling.',
            'php': php, 'javascript': frontend['symbols'], 'python': python_symbols(), 'backend': manifest,
            'frontendChains': frontend['chains'], 'frontendDirectories': frontend['directories'],
            'dependencyEvidence': dependencies(), 'institutionalStatus': institutional_status(), 'branch': 'sdo'}


def institutional_status():
    """Фиксирует источник подтверждения технологий отдельно от ещё неизвестных настроек."""
    return {'asOf': '2026-12-06', 'sourceKind': 'user_report',
            'source': 'Пользователь сообщил подтверждение Копченко Вадима Константиновича; подключения к вузу не выполнялись.',
            'confirmed': {'ssoTechnology': 'CAS', 'requestSystem': '1С:Университет ПРОФ'},
            'unknown': ['Версия CAS', 'CAS server URL', 'Зарегистрированный service URL',
                        'Формат principal и атрибутов', 'Продукт центрального каталога и API выгрузки',
                        'Релиз и метаданные 1С', 'Связь внешних ID преподавателя, каталога и CAS principal'],
            'adapterDefaults': {'casEnabled': False, 'onecEnabled': False, 'directoryEnabled': False},
            'casImplementation': {'validationEndpoint': '/serviceValidate', 'identityElement': 'cas:user',
                                  'notImplemented': ['/p3/serviceValidate', 'Атрибуты', 'JIT', 'Single Logout', 'Proxy tickets']},
            'boundaries': ['Наличие CAS не определяет место хранения учёток и не предоставляет само по себе API полного каталога.',
                           'Новые импортированные профили active=0; политика активации и канал итогов преподавателю ещё согласуются.']}


def dependencies():
    """Проверяет отсутствие сторонних runtime-пакетов по публичным манифестам."""
    composer = json.loads((ROOT / 'composer.lock').read_text())
    package = json.loads((ROOT / 'package.json').read_text())
    return {'composerPackages': len(composer.get('packages', [])), 'composerDevPackages': len(composer.get('packages-dev', [])),
            'npmRuntimeDependencies': len(package.get('dependencies', {})), 'phpConstraint': composer['platform']['php']}


def main():
    """Создаёт JSON-каталог и PDF; ошибки отсутствующих контрактов не маскируются."""
    catalog = load_catalog()
    (ROOT / 'docs/sdo/code-map.json').write_text(json.dumps(catalog, ensure_ascii=False, indent=2) + '\n')
    if '--catalog-only' in sys.argv:
        return
    sty = styles(); target = ROOT / 'output/pdf/sdo-developer-guide.pdf'; target.parent.mkdir(parents=True, exist_ok=True)
    document = GuideDocument(target, sty)
    document.multiBuild(guide_story(catalog, sty))
    print(json.dumps({'pdf': str(target), 'php': len(catalog['php']), 'javascript': len(catalog['javascript']),
                      'python': len(catalog['python'])}, ensure_ascii=False))


if __name__ == '__main__':
    main()
