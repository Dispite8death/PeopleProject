#!/usr/bin/env python3
"""Собирает PRIVATE двойную передачу исходному владельцу ЛК; original/секреты не добавляются в Git/public ZIP."""
import argparse
import json
from pathlib import Path
import shutil
import sys
import tempfile
from common import BundleError, sha, stable_read
from private_bundle import assemble, write_archive

ROOT = Path(__file__).resolve().parents[2]
BASE = ROOT / '.local/handoff-kopchenko'
OUTPUT = BASE / 'ПОКЕМОН - два варианта установки.zip'


def build(replace=False):
    """Никаких произвольных input/output: только frozen public ZIP, оригинал с SHA и отдельный read-only audit."""
    if BASE.is_symlink():
        raise BundleError('Private-каталог не должен быть symlink.')
    BASE.mkdir(mode=0o700, parents=True, exist_ok=True)
    BASE.chmod(0o700)
    if OUTPUT.exists() and not replace:
        raise BundleError('Private ZIP уже существует; пересборка только с явным --replace.')
    with tempfile.TemporaryDirectory(prefix='private-return-', dir=BASE) as temporary:
        folder = Path(temporary) / 'content'
        folder.mkdir(mode=0o700)
        report = assemble(folder, ROOT / 'output/distribution/pokemon-svgu-handoff.zip',
            ROOT / '.local/svgu-host/original', ROOT / '.local/svgu-host/original-manifest.json', BASE / 'original-audit.json')
        tools = folder / 'tools'
        tools.mkdir()
        shutil.copy2(Path(__file__).with_name('private_verify.py'), tools / 'verify-private.py')
        result = write_archive(folder, OUTPUT, report)
    digest = sha(stable_read(OUTPUT))
    OUTPUT.with_suffix('.zip.sha256').write_text(digest + '  ' + OUTPUT.name + '\n')
    OUTPUT.with_suffix('.zip.sha256').chmod(0o600)
    return result | report | {'archive': str(OUTPUT), 'sha256': digest, 'privateOnly': True}


def main():
    """CLI имеет только --replace; документы/реальные настройки/БД/маршруты движка не исполняются."""
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--replace', action='store_true')
    args = parser.parse_args()
    try:
        print(json.dumps(build(args.replace), ensure_ascii=False, indent=2))
        return 0
    except (BundleError, OSError, ValueError) as error:
        print('Private-сборка не выполнена: ' + str(error), file=sys.stderr)
        return 1


if __name__ == '__main__':
    raise SystemExit(main())
