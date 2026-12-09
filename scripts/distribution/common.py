"""Общие безопасные проверки прозрачной поставки: stdlib, без запуска движка/конфигов/БД."""
from pathlib import Path, PurePosixPath
import hashlib
import json
import re
import stat

MAX_FILES = 6000
MAX_FILE_BYTES = 32 * 1024 * 1024
MAX_TOTAL_BYTES = 100 * 1024 * 1024
BANNED_PARTS = {'.git', '.local', '.env', 'node_modules', 'vendor', 'learning', 'dumps', 'logs', '__pycache__'}
MANIFEST = 'MANIFEST.json'


class BundleError(RuntimeError):
    """Безопасное объяснение без содержимого приватных файлов."""


def safe_name(name):
    """name: имя внутри ZIP; результат PurePosixPath без обхода/абсолютных/Windows-путей."""
    if not isinstance(name, str) or not name or '\\' in name or ':' in name or re.search(r'[\x00-\x1f\x7f]', name):
        raise BundleError('Недопустимое имя файла поставки.')
    path = PurePosixPath(name)
    if path.is_absolute() or any(p in {'', '.', '..'} for p in name.split('/')):
        raise BundleError('Обход каталога в поставке запрещён.')
    if any(part.lower() in BANNED_PARTS for part in path.parts):
        raise BundleError('Приватный/посторонний каталог не входит в поставку.')
    return path


def sha(data):
    """data: bytes; возвращает SHA-256, не печатая содержимое."""
    return hashlib.sha256(data).hexdigest()


def assert_interactive_main(data):
    """BSL bytes: исключает строки/комментарии и запрещает настоящий auto-exit вызов в публичной Main-форме."""
    text = data.decode('utf-8-sig')
    code = re.sub(r'"(?:[^"]|"")*"|//[^\r\n]*', ' ', text)
    if re.search(r'(?<!\w)(?:ЗавершитьРаботуСистемы|Exit)\s*\(', code, re.I):
        raise BundleError('Публичная Main-форма не должна содержать самозавершающуюся smoke-проверку.')


def stable_read(path):
    """Читает обычный файл без symlink и отказывает, если он изменился во время сборки."""
    if path.is_symlink() or not path.is_file():
        raise BundleError('Нужен обычный существующий allowlist-файл: ' + path.name)
    before = path.stat()
    if before.st_size > MAX_FILE_BYTES:
        raise BundleError('Превышен предел размера одного файла.')
    data = path.read_bytes()
    after = path.stat()
    if (before.st_size, before.st_mtime_ns) != (after.st_size, after.st_mtime_ns):
        raise BundleError('Исходник изменился во время чтения, повторите сборку.')
    return data


def audit_text(name, data):
    """Ищет явные ключи/одноразовые ссылки; значения в сообщениях не раскрывает. Не заменяет native-аудит EPF."""
    if re.search(rb'-----BEGIN (?:RSA |DSA |EC |OPENSSH |ENCRYPTED )?PRIVATE KEY-----', data):
        raise BundleError('Обнаружен приватный ключ: ' + name)
    if name.lower().endswith(('.png', '.jpg')):
        expected = b'\x89PNG\r\n\x1a\n' if name.lower().endswith('.png') else b'\xff\xd8\xff'
        if not data.startswith(expected):
            raise BundleError('Неверная сигнатура иллюстрации: ' + name)
        return
    if name.lower().endswith(('.epf', '.pdf', '.pem')):
        return
    try:
        text = data.decode('utf-8-sig')
    except UnicodeError as error:
        raise BundleError('Неожиданный бинарный файл в текстовом allowlist: ' + name) from error
    if re.search(r'#access=[a-f0-9]{32,}|[?&](?:token|password)=[A-Za-z0-9_-]{12,}', text, re.I):
        raise BundleError('Обнаружена секретная ссылка: ' + name)
    if re.search(r'Bearer\s+[A-Za-z0-9_-]{32,}', text):
        raise BundleError('Обнаружен встроенный Bearer: ' + name)
    if name.endswith('.json') and ('/config/' in name or '/server/' in name):
        try:
            config = json.loads(text)
        except ValueError as error:
            raise BundleError('Повреждён публичный JSON-пример.') from error
        audit_config_values(config, name)


def audit_config_values(value, name):
    """Рекурсивно проверяет публичный JSON-конфиг: пароли/токены только пустые или явные placeholders."""
    if isinstance(value, dict):
        for key, item in value.items():
            if re.fullmatch(r'(?:password|token|botToken|webhookSecret)', key, re.I) and item not in (None, '', 'REPLACE_LOCALLY'):
                raise BundleError('Непустой секрет в публичном примере: ' + name)
            audit_config_values(item, name)
    elif isinstance(value, list):
        for item in value:
            audit_config_values(item, name)


def manifest_entries(manifest):
    """Проверяет строгий формат manifest v1 и возвращает именованный hash/size allowlist."""
    if not isinstance(manifest, dict) or type(manifest.get('schemaVersion')) is not int \
        or manifest['schemaVersion'] != 1 or not isinstance(manifest.get('files'), list):
        raise BundleError('Нужен MANIFEST schemaVersion=1.')
    entries = {}
    folded = set()
    total = 0
    for entry in manifest['files']:
        if not isinstance(entry, dict) or set(entry) != {'path', 'bytes', 'sha256', 'source'}:
            raise BundleError('Повреждена запись манифеста.')
        name = str(safe_name(entry['path']))
        if name == MANIFEST or name.casefold() in folded or not isinstance(entry['sha256'], str) \
            or not re.fullmatch('[a-f0-9]{64}', entry['sha256']):
            raise BundleError('Дубликат/неверный hash в манифесте.')
        if type(entry['bytes']) is not int or not 0 <= entry['bytes'] <= MAX_FILE_BYTES:
            raise BundleError('Недопустимый размер в манифесте.')
        safe_name(entry['source'])
        entries[name] = entry
        folded.add(name.casefold())
        total += entry['bytes']
    if len(entries) > MAX_FILES or total > MAX_TOTAL_BYTES:
        raise BundleError('Поставка превышает установленные пределы.')
    return entries
