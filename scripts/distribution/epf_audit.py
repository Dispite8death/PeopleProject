"""Публичная EPF проверяется по свежей НАТИВНОЙ обратной выгрузке, а не grep сжатых байтов."""
import json
import re
from pathlib import Path
from common import BundleError, assert_interactive_main, sha, stable_read


def normalized_bsl(data):
    """Нормализует только BOM/переводы строк/концевые пробелы, не изменяя смысл исходника."""
    text = data.decode('utf-8-sig').replace('\r\n', '\n')
    return '\n'.join(line.rstrip() for line in text.splitlines()).strip().encode()


def audit(root, evidence_path=None):
    """Связывает public SHA с platformResult=0, сканирует весь native XML/BSL и сравнивает каждый BSL с исходниками."""
    artifact = root / 'output/onec/PeopleProject.epf'
    digest = sha(stable_read(artifact))
    evidence_path = Path(evidence_path) if evidence_path else root / '.local/onec-training' / ('public-build-evidence-' + digest + '.json')
    if not evidence_path.is_file():
        raise BundleError('Не найден native round-trip audit текущей публичной EPF; запустите scripts/onec/verify_artifact.py.')
    evidence = json.loads(evidence_path.read_text())
    if evidence.get('ok') is not True or evidence.get('nativeRoundtrip') is not True or evidence.get('sha256') != digest:
        raise BundleError('Нативное доказательство относится к другой EPF или не подтверждает round-trip.')
    operation = evidence.get('operation')
    if operation is None:
        operations = evidence.get('operations', [])
        operation = next((item for item in operations if item.get('phase') in {'roundtrip', 'audit-public'}), {})
    if operation.get('processExit') != 0 or operation.get('platformResult') != 0 or operation.get('timedOut'):
        raise BundleError('Нативная обратная выгрузка не завершилась подтверждённым успехом.')
    folder = Path(evidence.get('dumpDirectory', evidence.get('roundtripDirectory', '')))
    if not folder.is_dir() or not list(folder.glob('*.xml')):
        raise BundleError('Нативная XML-выгрузка недоступна.')
    files, modules = inspect_dump(root, folder)
    return {'schemaVersion': 1, 'artifactSha256': digest, 'nativeRoundtrip': True,
        'nativeFiles': files, 'modules': modules, 'serverConfigDefault': 'conf/peopleproject-onec.json',
        'privatePathsAbsent': True, 'interactiveMainHasNoAutoExit': True, 'runtimeVerified': False, 'profVerified': False}


def inspect_dump(root, folder):
    """Не исполняет BSL/XML: запрещает приватные пути/секреты и требует совпадения исходных BSL."""
    files, modules = [], []
    for file in sorted(folder.rglob('*')):
        if not file.is_file():
            continue
        if file.suffix.lower() not in {'.xml', '.bsl'}:
            raise BundleError('В native-dump обнаружен неожиданный файл.')
        data = stable_read(file)
        text = data.decode('utf-8-sig')
        if re.search(r'(?:\.local[/\\]|/home/|/Users/|[A-Z]:[/\\]+Users[/\\]|Bearer\s+[A-Za-z0-9_-]{32,})', text, re.I):
            raise BundleError('В публичной EPF обнаружены приватные пути/секреты.')
        relative = file.relative_to(folder).as_posix()
        files.append({'path': relative, 'sha256': sha(data)})
        if file.suffix.lower() == '.bsl':
            source = root / 'integrations/onec/plugin/src' / relative
            normalized = normalized_bsl(data)
            if not source.is_file() or normalized_bsl(stable_read(source)) != normalized:
                raise BundleError('Публичная EPF не соответствует текущему BSL-исходнику: ' + relative)
            if relative == 'PeopleProject/Forms/Main/Ext/Form/Module.bsl':
                assert_interactive_main(data)
                assert_interactive_main(stable_read(source))
            modules.append({'path': relative, 'normalizedSha256': sha(normalized)})
    source_root = root / 'integrations/onec/plugin/src'
    expected = {file.relative_to(source_root).as_posix() for file in source_root.rglob('*')
        if file.is_file() and file.suffix.lower() in {'.bsl', '.xml'}}
    if {file['path'] for file in files} != expected:
        raise BundleError('Native XML/BSL не покрывает точный актуальный комплект исходников обработки.')
    object_module = folder / 'PeopleProject/Ext/ObjectModule.bsl'
    object_text = object_module.read_text(encoding='utf-8-sig')
    if 'КаталогПрограммы()' not in object_text or 'conf/peopleproject-onec.json' not in object_text or len(modules) < 2:
        raise BundleError('Не подтверждён переносимый default config path или ObjectModule с управляемыми формами.')
    return files, modules
