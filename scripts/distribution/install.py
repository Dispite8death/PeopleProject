#!/usr/bin/env python3
"""Накладывает только НОВЫЕ host-additions. По умолчанию dry-run; существующие файлы не заменяются."""
import argparse
import json
import os
from pathlib import Path
import shutil
import sys
sys.dont_write_bytecode = True
from common import BundleError, safe_name, stable_read
from verify import verify_directory


def installation_plan(bundle, host):
    """Возвращает проверенный source→target план; любая коллизия/symlink запрещает ВСЮ установку до копирования."""
    if host.is_symlink() or not host.is_dir() or not (host / 'index.php').is_file():
        raise BundleError('Укажите существующий HTTP-корень ЛК с index.php; source-движок не выбирается автоматически.')
    additions = bundle / 'host-additions'
    plan = []
    for source in sorted(additions.rglob('*')):
        if not source.is_file():
            continue
        relative = source.relative_to(additions)
        safe_name(relative.as_posix())
        target = host / relative
        if target.exists() or target.is_symlink():
            raise BundleError('Существующий файл не будет заменён: ' + relative.as_posix())
        for parent in target.parents:
            if parent == host:
                break
            if parent.is_symlink() or parent.exists() and not parent.is_dir():
                raise BundleError('Небезопасный каталог назначения: ' + relative.as_posix())
        plan.append((source, target))
    return plan


def apply_new(plan):
    """Создаёт только ранее отсутствовавшие файлы с O_EXCL; при гонке/ошибке удаляет лишь свои созданные файлы."""
    created = []
    try:
        for source, target in plan:
            target.parent.mkdir(parents=True, exist_ok=True)
            descriptor = os.open(target, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o644)
            created.append(target)
            with os.fdopen(descriptor, 'wb') as stream:
                stream.write(stable_read(source))
    except BaseException:
        for target in reversed(created):
            target.unlink(missing_ok=True)
        raise


def main():
    """Проверяет SHA всего комплекта, затем показывает/применяет план; source module/БД/меню автоматически не трогает."""
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--bundle-root', required=True, type=Path)
    parser.add_argument('--host-root', required=True, type=Path)
    parser.add_argument('--apply', action='store_true', help='Создать только отсутствующие файлы; коллизии всегда ошибка')
    args = parser.parse_args()
    try:
        bundle = args.bundle_root.resolve()
        host = args.host_root.absolute()
        verify_directory(bundle)
        plan = installation_plan(bundle, host)
        if args.apply:
            apply_new(plan)
        print(json.dumps({'ok': True, 'applied': args.apply, 'files': len(plan),
            'paths': [target.relative_to(host).as_posix() for _, target in plan]}, ensure_ascii=False, indent=2))
        return 0
    except (BundleError, OSError, ValueError) as error:
        print('Установка не выполнена: ' + str(error), file=sys.stderr)
        return 1


if __name__ == '__main__':
    raise SystemExit(main())
