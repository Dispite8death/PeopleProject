"""Закрытая сборка двух вариантов только для возврата исходному владельцу; оригинал и public ZIP неизменны."""
import hashlib
import json
import os
from pathlib import Path
import shutil
import zipfile
from common import BundleError, sha, stable_read
from install import apply_new, installation_plan
from private_verify import MANIFEST, name, verify_zip as verify_private_zip
from verify import verify_zip

FIRST = '01 - Только модуль'
SECOND = '02 - ЛК с модулем'


def original_entries(original, manifest_path, audit_path):
    """Требует привязанный read-only аудит; непроверенные/неразрешённые данные fail-closed, значения секретов не читаются в отчёт."""
    raw = stable_read(manifest_path)
    manifest = json.loads(raw)
    audit = json.loads(stable_read(audit_path))
    entries = manifest.get('files', [])
    if audit.get('schemaVersion') != 1 or audit.get('originalManifestSha256') != sha(raw) \
        or audit.get('reviewedFileCount') != len(entries) or audit.get('safeForReturnToSourceOwner') is not True \
        or audit.get('unresolvedCandidates') != 0 or audit.get('credentialsClassification') != 'placeholders-only':
        raise BundleError('Исходный ЛК не прошёл обязательный read-only privacy/credential аудит.')
    excluded = audit.get('excludedFiles')
    if not isinstance(excluded, list) or any(not isinstance(path, str) for path in excluded):
        raise BundleError('Нужен явный список исключённых private-файлов.')
    paths = {name(item['path']) for item in entries}
    if not set(excluded) <= paths:
        raise BundleError('Аудит исключает неизвестный исходный файл.')
    verify_original(original, entries)
    return entries, set(excluded)


def verify_original(original, entries):
    """Сверяет весь исходный эталон, включая исключённые файлы; PHP/index/config/Model не запускает."""
    actual = {file.relative_to(original).as_posix() for file in original.rglob('*') if file.is_file()}
    if actual != {item['path'] for item in entries}:
        raise BundleError('Перечень original изменился после read-only аудита.')
    for item in entries:
        file = original / name(item['path'])
        if not file.resolve().is_relative_to(original.resolve()):
            raise BundleError('Исходный файл вышел за original.')
        data = stable_read(file)
        if len(data) != item['bytes'] or sha(data) != item['sha256']:
            raise BundleError('SHA original изменился; частная сборка остановлена.')


def copy_original(original, destination, entries, excluded):
    """Копирует только проверенные code/static/template файлы; исключённые generated/metadata/PII не переносятся."""
    for item in entries:
        if item['path'] in excluded:
            continue
        target = destination / name(item['path'])
        target.parent.mkdir(parents=True, exist_ok=True)
        descriptor = os.open(target, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o644)
        with os.fdopen(descriptor, 'wb') as output:
            output.write(stable_read(original / item['path']))
    return len(entries) - len(excluded)


def unpack_module(source, root, folder):
    """Замораживает уже проверенный public ZIP в private temp; source immutable, secret/local файлов не добавляет."""
    frozen = root / 'public-source.zip'
    frozen.write_bytes(stable_read(source))
    verify_zip(frozen)
    with zipfile.ZipFile(frozen) as archive:
        archive.extractall(folder)
    return sha(stable_read(frozen))


def assemble(root, public_zip, original, manifest_path, audit_path):
    """Два независимых дерева:01 точный public bundle;02 очищенный исходный ЛК+новые файлы, server/module вне webroot."""
    entries, excluded = original_entries(original, manifest_path, audit_path)
    first, second = root / FIRST, root / SECOND
    module_sha = unpack_module(public_zip, root.parent, first)
    host = second / 'lk'
    copied = copy_original(original, host, entries, excluded)
    apply_new(installation_plan(first, host))
    for part in ['server', 'onec', 'Инструкции']:
        shutil.copytree(first / part, second / part)
    shutil.copytree(first / 'Скриншоты', root / 'Скриншоты')
    for item in entries:
        if item['path'] not in excluded and sha(stable_read(host / item['path'])) != item['sha256']:
            raise BundleError('Overlay заменил исходный файл; частная передача не создана.')
    verify_original(original, entries)
    report = {'originalFilesUnchanged': len(entries), 'originalFilesCopied': copied,
        'excludedGeneratedOrMetadataFiles': len(excluded), 'publicModuleSha256': module_sha,
        'originalEngineExecuted': False, 'productionSettingsEnabled': False}
    write_notes(root, report)
    return report


def write_notes(root, report):
    """Три краткие нейтральные памятки без секретов/ФИО/списка generated документов; подробности — в операционных PDF."""
    common = ('ПОКЕМОН: два варианта одной поставки\nТекст подготовлен агентом Codex.\n\nСначала можно открыть папку «Скриншоты».\n'
        '01 — только наш модуль; файлы размещает владелец ЛК.\n02 — предоставленный очищенный ЛК с уже разложенными новыми файлами.\n\n'
        'Файлы размещены, но рабочие подключения, отдельную БД мероприятий, доверенную личность/callbacks и пункт меню задаёт владелец. '
        'Это не автоматическая рабочая установка. Прежние файлы движка не заменены.\n'
        'Почта, MAX и сервисные интеграции выключены до отдельной настройки. Тестовой авторизации в варианте02 нет.\n\n'
        'Исходник движка проверен по SHA; generated документы и техническая metadata исключены по аудиту. '
        'Ни index, ни модели, ни настройки исходного ЛК при упаковке не исполнялись.\n\n'
        'Поставку подготовил Codex по поручению владельца проекта. Передача предназначена исходному владельцу кода ЛК.\n')
    first = ('ВАРИАНТ01 — ТОЛЬКО МОДУЛЬ\n\nОткройте «01 - Только модуль/Инструкции/Установка модуля в ЛК.pdf».\n'
        'ОБЯЗАТЕЛЬНО обе части: host-additions → /srv/lk; server/module → /srv/pokemon-module вне HTTP-корня.\n'
        'Без второй части модуль не работает. projectRoot/documentRoot связываются закрытым конфигом.\n'
        'Внутри сохранён точный MANIFEST.json публичного модуля; tools/verify.py проверяет эту папку отдельно.\n'
        'verification содержит только обезличенные результаты проверок; комплектность и SHA проверяет tools/verify.py.\n')
    second = ('ВАРИАНТ02 — ЛК С РАЗЛОЖЕННЫМ МОДУЛЕМ\n\n02 - ЛК с модулем/lk — предоставленный очищенный движок и только новые host-additions.\n'
        'Это код очищенной копии: служебные файлы и прежние документы в копию не включены; отсутствующие бланки при необходимости берутся владельцем из собственного ЛК.\n'
        '02 - ЛК с модулем/server/module — наш runtime вне HTTP-корня; переносить его внутрь lk не нужно.\n'
        '02 - ЛК с модулем/onec — обработка1С и её исходники; Инструкции — пять операционных PDF и схема.\n'
        'Первая часть уже добавлена в lk; server/module нужно разместить вне HTTP-корня или указать его текущий путь как projectRoot.\n'
        'Не заменяйте этой учебной копией рабочий ЛК целиком: владелец сверяет и устанавливает только согласованные дополнения.\n'
        'Секретов и настоящей DB-конфигурации модуля здесь нет; config-location возвращает null, callbacks не подставлены.\n'
        f'Сверены {report["originalFilesUnchanged"]} исходных SHA, скопировано {report["originalFilesCopied"]} файлов; '
        f'исключено {report["excludedGeneratedOrMetadataFiles"]} generated/metadata файлов.\n')
    for filename, text in [('НАЧНИТЕ ЗДЕСЬ.txt', common), ('01 - О варианте только с модулем.txt', first), ('02 - О варианте с ЛК.txt', second)]:
        (root / filename).write_text(text)


def write_archive(folder, target, report):
    """Пишет private ZIP0600 и SHA-манифест без source-секретов/абсолютных путей; старый target меняет только caller --replace."""
    records = []
    for file in sorted(folder.rglob('*')):
        if file.is_symlink():
            raise BundleError('Symlink частной передачи запрещён.')
        if file.is_file():
            data = stable_read(file)
            records.append({'path': name(file.relative_to(folder).as_posix()), 'bytes': len(data), 'sha256': sha(data)})
    manifest = {'schemaVersion': 1, 'privateReturnToSourceOwner': True, 'review': report, 'files': records}
    (folder / MANIFEST).write_text(json.dumps(manifest, ensure_ascii=False, indent=2) + '\n')
    temporary = target.with_suffix('.building.zip')
    if temporary.exists():
        raise BundleError('Уже есть незавершённая private-сборка; файл не удалён автоматически.')
    try:
        with zipfile.ZipFile(temporary, 'x', compression=zipfile.ZIP_DEFLATED, compresslevel=8) as output:
            for file in sorted(folder.rglob('*')):
                if file.is_file():
                    output.write(file, file.relative_to(folder).as_posix())
        verify_private_zip(temporary)
        temporary.chmod(0o600)
        temporary.replace(target)
    finally:
        if temporary.exists():
            temporary.unlink()
    return verify_private_zip(target)
