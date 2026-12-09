#!/usr/bin/env python3
"""Проверяет private-передачу исходному владельцу по SHA, не исполняя ЛК/конфиги и не подключаясь к БД."""
import argparse
import hashlib
import json
from pathlib import Path, PurePosixPath
import re
import stat
import sys
import zipfile

MANIFEST = 'СОСТАВ И SHA256.json'
MAX_BYTES = 200 * 1024 * 1024
MAX_FILES = 10000


def name(value):
    """Разрешает vendor исходного ЛК, но запрещает traversal, secrets-каталоги, Windows-пути и управляющие символы."""
    if not isinstance(value, str) or not value or '\\' in value or ':' in value or re.search(r'[\x00-\x1f\x7f]', value):
        raise ValueError('Небезопасное имя private-поставки.')
    path = PurePosixPath(value)
    if path.is_absolute() or any(part in {'', '.', '..'} for part in value.split('/')):
        raise ValueError('Обход каталогов private-поставки запрещён.')
    if any(part.lower() in {'.git', '.local', '.env', '__pycache__', 'dumps', 'logs'} for part in path.parts):
        raise ValueError('Приватные служебные каталоги в передаче запрещены.')
    return value


def verify_payload(payload):
    """Проверяет полный snapshot: каждый файл ровно один раз, тот же размер/SHA, никаких лишних данных."""
    if MANIFEST not in payload:
        raise ValueError('Нет private-манифеста.')
    manifest = json.loads(payload[MANIFEST])
    if not isinstance(manifest, dict) or manifest.get('schemaVersion') != 1 or not isinstance(manifest.get('files'), list):
        raise ValueError('Неверный private-манифест.')
    expected, folded = {}, set()
    for item in manifest['files']:
        if not isinstance(item, dict) or set(item) != {'path', 'bytes', 'sha256'}:
            raise ValueError('Неверная запись private-манифеста.')
        path = name(item['path'])
        if path == MANIFEST or path.casefold() in folded or not isinstance(item['sha256'], str) \
            or not re.fullmatch('[a-f0-9]{64}', item['sha256']) or type(item['bytes']) is not int or item['bytes'] < 0:
            raise ValueError('Дубликат или неверные типы private-манифеста.')
        expected[path] = item
        folded.add(path.casefold())
    if len(expected) > MAX_FILES or sum(item['bytes'] for item in expected.values()) > MAX_BYTES:
        raise ValueError('Превышены пределы private-поставки.')
    if set(payload) != set(expected) | {MANIFEST}:
        raise ValueError('Лишние или отсутствующие файлы private-поставки.')
    for path, item in expected.items():
        if len(payload[path]) != item['bytes'] or hashlib.sha256(payload[path]).hexdigest() != item['sha256']:
            raise ValueError('Не совпал SHA private-файла: ' + path)
    return {'ok': True, 'files': len(expected), 'bytes': sum(item['bytes'] for item in expected.values())}


def verify_zip(path):
    """Не распаковывает ZIP и не запускает PHP; отвергает symlink/шифрование/дубликаты и чрезмерное сжатие."""
    payload, folded = {}, set()
    with zipfile.ZipFile(path) as archive:
        items = archive.infolist()
        if len(items) > MAX_FILES + 1 or sum(item.file_size for item in items) > MAX_BYTES:
            raise ValueError('Превышены пределы private ZIP.')
        for item in items:
            path = name(item.filename)
            if item.is_dir() or stat.S_ISLNK(item.external_attr >> 16) or item.flag_bits & 1 or path.casefold() in folded:
                raise ValueError('Дубликат/symlink/каталог/шифрование private ZIP запрещены.')
            if item.file_size / max(item.compress_size, 1) > 200:
                raise ValueError('Подозрительное сжатие private ZIP.')
            payload[path] = archive.read(item)
            folded.add(path.casefold())
    return verify_payload(payload)


def verify_directory(root):
    """Сверяет распакованную частную передачу, ничего в ней не создавая и не меняя."""
    payload = {}
    for path in root.rglob('*'):
        if path.is_symlink():
            raise ValueError('Symlink private-поставки запрещён.')
        if path.is_file():
            payload[name(path.relative_to(root).as_posix())] = path.read_bytes()
    return verify_payload(payload)


def main():
    """Вход --zip либо --directory; инструменты/движок/БД никогда не исполняются."""
    parser = argparse.ArgumentParser(description=__doc__)
    group = parser.add_mutually_exclusive_group(required=True)
    group.add_argument('--zip', type=Path)
    group.add_argument('--directory', type=Path)
    args = parser.parse_args()
    try:
        result = verify_zip(args.zip) if args.zip else verify_directory(args.directory)
        print(json.dumps(result, ensure_ascii=False, indent=2))
        return 0
    except (OSError, ValueError, zipfile.BadZipFile) as error:
        print('Private-проверка не пройдена: ' + str(error), file=sys.stderr)
        return 1


if __name__ == '__main__':
    raise SystemExit(main())
