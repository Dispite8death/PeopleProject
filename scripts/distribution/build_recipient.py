#!/usr/bin/env python3
"""Создаёт только частный конечный ZIP для владельца; developer/internal материалы в него не проецируются."""
import argparse
import json
from pathlib import Path
import sys
import tempfile
import zipfile
from build import build as build_internal
from common import BundleError, sha, stable_read
from recipient_projection import project, write_zip
from private_verify import name

ROOT = Path(__file__).resolve().parents[2]
BASE = ROOT / '.local/handoff-kopchenko'
OUTPUT = BASE / 'ПОКЕМОН - установка.zip'


def build(replace=False):
    """Verified internal snapshot нужен только сборщику; итоговая передача содержит одну ограниченную проекцию."""
    if BASE.is_symlink():
        raise BundleError('Recipient-каталог не должен быть symlink.')
    BASE.mkdir(mode=0o700, parents=True, exist_ok=True)
    if OUTPUT.exists() and not replace:
        raise BundleError('Recipient ZIP уже существует; повторная сборка требует --replace.')
    with tempfile.TemporaryDirectory(prefix='recipient-only-', dir=BASE) as temporary:
        temp = Path(temporary)
        snapshot = temp / 'internal-module.zip'
        build_internal(ROOT, snapshot)
        bundle, content = temp / 'module', temp / 'recipient'
        bundle.mkdir()
        content.mkdir()
        with zipfile.ZipFile(snapshot) as archive:
            for item in archive.infolist():
                path = bundle / name(item.filename)
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_bytes(archive.read(item))
        report = project(content, bundle, ROOT / '.local/svgu-host/original',
            ROOT / '.local/svgu-host/original-manifest.json', BASE / 'original-audit.json')
        result = write_zip(content, OUTPUT, report)
    digest = sha(stable_read(OUTPUT))
    checksum = OUTPUT.with_suffix('.zip.sha256')
    checksum.write_text(digest + '  ' + OUTPUT.name + '\n')
    checksum.chmod(0o600)
    return result | report | {'archive': str(OUTPUT), 'sha256': digest, 'privateOnly': True}


def main():
    """CLI --replace меняет только свой итоговый recipient ZIP; БД/движок/настройки не выполняются."""
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--replace', action='store_true')
    args = parser.parse_args()
    try:
        print(json.dumps(build(args.replace), ensure_ascii=False, indent=2))
        return 0
    except (BundleError, OSError, ValueError, zipfile.BadZipFile) as error:
        print('Recipient-сборка не выполнена: ' + str(error), file=sys.stderr)
        return 1


if __name__ == '__main__':
    raise SystemExit(main())
