#!/usr/bin/env python3
"""Воспроизводимая сборка собственной EPF из XML официальным Конфигуратором Linux/Windows."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import sys
import uuid
import xml.etree.ElementTree as ET
from settings import BuildError, load, filebase
from runner import run
from staging import test_copy


def xml_source(path):
    """Проверяет собственную XML-структуру без скачивания схем/выполнения BSL; окончательно её принимает 1С."""
    try:
        for file in path.parent.rglob('*.xml'):
            form_data_paths(ET.parse(file).getroot())
        for file in path.parent.rglob('Module.bsl'):
            if file.parent.name == 'Form':
                form_reserved_writes(file.read_text(encoding='utf-8-sig'))
        document = ET.parse(path)
    except (OSError, ET.ParseError) as error:
        raise BuildError('Ошибка локального XML обработки; проверка платформой ещё не выполнена.') from error
    namespace = '{http://v8.1c.ru/8.3/MDClasses}'
    if document.getroot().tag != namespace + 'MetaDataObject' or document.find(namespace + 'ExternalDataProcessor') is None:
        raise BuildError('Корневой XML должен описывать ExternalDataProcessor в формате выгрузки 1С.')


def form_reserved_writes(source):
    """Запрещает запись в readonly Parameters управляемой формы; комментарии и строковые литералы не являются кодом."""
    code = re.sub(r'"(?:[^"]|"")*"|//[^\r\n]*', ' ', source)
    pattern = r'^\s*(?:(?:ЭтотОбъект|ThisObject)\.)?(?:Параметры|Parameters)\s*='
    if re.search(pattern, code, re.I | re.M):
        raise BuildError('Параметры формы доступны только для чтения; используйте отдельное имя локальных данных.')


def form_data_paths(root):
    """Проверяет ссылки собственных таблиц формы: well-formed XML не доказывает наличие атрибутов/колонок."""
    ns = {'f': 'http://v8.1c.ru/8.3/xcf/logform'}
    if root.tag != '{' + ns['f'] + '}Form':
        return
    attributes = {item.get('name'): item for item in root.findall('f:Attributes/f:Attribute', ns)}
    for table in root.findall('.//f:Table', ns):
        path = table.findtext('f:DataPath', default='', namespaces=ns)
        attribute = attributes.get(path)
        if attribute is None:
            raise BuildError('Таблица формы ссылается на отсутствующий собственный атрибут: ' + path)
        columns = {item.get('name') for item in attribute.findall('f:Columns/f:Column', ns)}
        for field in table.findall('.//f:DataPath', ns):
            value = field.text or ''
            if value == path:
                continue
            if not value.startswith(path + '.') or value[len(path) + 1:] not in columns:
                raise BuildError('Колонка формы не объявлена в атрибуте таблицы: ' + value)


def build(config):
    """Создаёт только свою пустую базу, импортирует XML в новый EPF и делает нативную обратную выгрузку."""
    xml_source(config['source'])
    base = filebase(config)
    config['privateDirectory'].mkdir(parents=True, mode=0o700, exist_ok=True)
    records = []
    if not (base / '1Cv8.1CD').is_file():
        records.append(run(config, 'create', ['CREATEINFOBASE', 'File="' + str(base) + '";']))
        if not (base / '1Cv8.1CD').is_file():
            raise BuildError('Платформа не создала файл собственной тестовой базы.')
    config['output'].parent.mkdir(parents=True, exist_ok=True)
    temporary = config['output'].with_name('.build-' + uuid.uuid4().hex + '.epf')
    try:
        records.append(run(config, 'compile', ['DESIGNER', '/F', base, '/LoadExternalDataProcessorOrReportFromFiles', config['source'], temporary]))
        if not temporary.is_file() or temporary.stat().st_size < 100:
            raise BuildError('Платформа не создала непустой EPF; старый артефакт не заменён.')
        dump = config['privateDirectory'] / ('roundtrip-' + uuid.uuid4().hex)
        dump.mkdir(mode=0o700)
        records.append(run(config, 'roundtrip', ['DESIGNER', '/F', base, '/DumpExternalDataProcessorOrReportToFiles', dump, temporary]))
        if not list(dump.glob('*.xml')):
            raise BuildError('Нативная обратная выгрузка не создала корневой XML.')
        temporary.replace(config['output'])
    finally:
        if temporary.exists():
            temporary.unlink()
    result = {'ok': True, 'artifact': str(config['output']), 'bytes': config['output'].stat().st_size,
              'sha256': hashlib.sha256(config['output'].read_bytes()).hexdigest(), 'nativeXmlImport': True,
              'nativeRoundtrip': True, 'dumpDirectory': str(dump), 'runtimeVerified': False, 'profVerified': False, 'operations': records}
    if not config['testArtifact']:
        evidence = config['privateDirectory'] / ('public-build-evidence-' + result['sha256'] + '.json')
        evidence.write_text(json.dumps(result, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')
    (config['privateDirectory'] / 'build-last.json').write_text(json.dumps(result, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')
    return result


def main():
    """CLI принимает только путь build-конфига; реальные токены/пароли и выбор университетской базы отсутствуют."""
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--config-file', help='Закрытый JSON сервиса в .local: только копия source и тестовый EPF в .local')
    parser.add_argument('--config', help='JSON путей; по умолчанию scripts/onec/config.example.json')
    arguments = parser.parse_args()
    if os.name != 'nt':
        os.umask(0o077)
    try:
        config = load(arguments.config)
        if arguments.config_file:
            config = test_copy(config, arguments.config_file)
        result = build(config)
        public = {key: result[key] for key in ('ok', 'artifact', 'bytes', 'sha256', 'nativeXmlImport', 'nativeRoundtrip', 'runtimeVerified', 'profVerified')}
        print(json.dumps(public, ensure_ascii=False, indent=2))
        return 0
    except (BuildError, OSError) as error:
        print(json.dumps({'ok': False, 'message': str(error)}, ensure_ascii=False), file=sys.stderr)
        return 1


if __name__ == '__main__':
    raise SystemExit(main())
