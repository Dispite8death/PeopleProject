#!/usr/bin/env python3
"""Проверяет готовые ZIP на известные локальные секреты/ключи, не печатая значения и не выполняя их код."""
import argparse
import json
from pathlib import Path
import re
import sys
import zipfile

ROOT = Path(__file__).resolve().parents[2]
PRIVATE_CONFIGS = ['.local/sdo/test-config.json', '.local/sdo/state.json',
    '.local/onec-e2e/runtime.json', '.local/onec-e2e/onec-server.json']


def collect(value, result):
    """Рекурсивно собирает только известные password/token/secret значения из явных своих JSON; stdout не использует."""
    if isinstance(value, dict):
        for key, item in value.items():
            if isinstance(item, str) and key.lower().endswith(('password', 'token', 'secret')) \
                and len(item) >= 8 and item not in {'REPLACE_LOCALLY', 'change-me'}:
                result.add(item.encode())
            collect(item, result)
    elif isinstance(value, list):
        for item in value:
            collect(item, result)


def private_values():
    """Не ищет чужие vault/env: читает только фиксированные закрытые конфиги собственного локального стенда."""
    values = set()
    for relative in PRIVATE_CONFIGS:
        file = ROOT / relative
        if file.is_file() and not file.is_symlink():
            collect(json.loads(file.read_text()), values)
    return values


def audit(archive, values):
    """Каждая ZIP entry проверяется после распаковки в память; имена/секретные фрагменты при отказе не выводятся."""
    markers = [rb'-----BEGIN (?:RSA |DSA |EC |OPENSSH |ENCRYPTED )?PRIVATE KEY-----',
        rb'#access=[a-f0-9]{32,}', rb'Bearer\s+[A-Za-z0-9_-]{32,}']
    files = 0
    with zipfile.ZipFile(archive) as source:
        for info in source.infolist():
            if info.is_dir():
                continue
            data = source.read(info)
            if any(value in data for value in values) or any(re.search(pattern, data, re.I) for pattern in markers):
                raise ValueError('В ZIP обнаружен известный секрет/ключ/одноразовая ссылка; значения не выведены.')
            files += 1
    return {'ok': True, 'filesScanned': files, 'knownPrivateValuesChecked': len(values), 'matches': 0}


def main():
    """Принимает один или несколько уже подготовленных ZIP; не отправляет файлы и не изменяет их."""
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('archives', nargs='+', type=Path)
    args = parser.parse_args()
    try:
        values = private_values()
        print(json.dumps([{'archiveName': path.name, **audit(path, values)} for path in args.archives], ensure_ascii=False, indent=2))
        return 0
    except (OSError, ValueError, zipfile.BadZipFile) as error:
        print('Secret audit failed: ' + str(error), file=sys.stderr)
        return 1


if __name__ == '__main__':
    raise SystemExit(main())
