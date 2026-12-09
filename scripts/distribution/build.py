#!/usr/bin/env python3
"""Собирает проверяемый handoff ZIP только из allowlist; исходники/движок/приватные данные не меняет."""
import argparse
from datetime import datetime, timezone
import json
from pathlib import Path
import subprocess
import sys
import zipfile
from common import BundleError, MANIFEST, audit_text, sha, stable_read
from epf_audit import audit as audit_epf
from policy import plan
from verify import verify_zip

ROOT = Path(__file__).resolve().parents[2]
OUTPUT = ROOT / 'output/distribution/pokemon-svgu-handoff.zip'


def read_sources(root, items):
    """Замораживает только allowlist-файлы; проверяет source-границу, секреты и текст PDF через установленный pdftotext."""
    payload, records, source_hashes = {}, [], {}
    for source, destination in items:
        path = root / source
        if not path.resolve().is_relative_to(root.resolve()):
            raise BundleError('Source allowlist вышел за проект.')
        data = stable_read(path)
        if destination in payload:
            raise BundleError('Повтор destination в явном allowlist.')
        audit_text(destination, data)
        if path.suffix.lower() == '.pdf':
            pdf_text = subprocess.run(['pdftotext', str(path), '-'], capture_output=True, check=True).stdout
            audit_text(destination + '.txt', pdf_text)
        payload[destination] = data
        digest = sha(data)
        if source in source_hashes and source_hashes[source] != digest:
            raise BundleError('Один исходник изменился между повторными включениями в поставку.')
        records.append({'path': destination, 'source': source, 'bytes': len(data), 'sha256': digest})
        source_hashes[source] = digest
    return payload, records, source_hashes


def source_revision(root):
    """Фиксирует текущий HEAD и dirty-факт, не включая git metadata/remote URL в ZIP."""
    head = subprocess.run(['git', 'rev-parse', 'HEAD'], cwd=root, capture_output=True, text=True, check=True).stdout.strip()
    branch = subprocess.run(['git', 'branch', '--show-current'], cwd=root, capture_output=True, text=True, check=True).stdout.strip()
    if branch != 'sdo':
        raise BundleError('Поставка модуля собирается только из целевой ветки sdo.')
    dirty = bool(subprocess.run(['git', 'status', '--porcelain'], cwd=root, capture_output=True, text=True, check=True).stdout.strip())
    return {'gitHead': head, 'gitBranch': branch, 'dirtyWorktree': dirty}


def write_zip(path, payload, manifest):
    """Пишет временный ZIP с предсказуемыми именами/правами; существующий target заменяет только явный --replace снаружи."""
    temporary = path.with_suffix('.building.zip')
    if temporary.exists():
        raise BundleError('Уже существует незавершённый архив; он не удалён автоматически.')
    try:
        with zipfile.ZipFile(temporary, 'x', compression=zipfile.ZIP_DEFLATED, compresslevel=8) as archive:
            all_files = payload | {MANIFEST: json.dumps(manifest, ensure_ascii=False, indent=2).encode() + b'\n'}
            for name, data in sorted(all_files.items()):
                info = zipfile.ZipInfo(name, (2026, 1, 1, 0, 0, 0))
                info.compress_type = zipfile.ZIP_DEFLATED
                info.external_attr = 0o100644 << 16
                archive.writestr(info, data)
        verify_zip(temporary)
        temporary.replace(path)
    finally:
        if temporary.exists():
            temporary.unlink()


def build(root, output, evidence=None, replace=False):
    """Создаёт ZIP + checksum без .local/original/dump/vendor; source SHA сверяет ещё раз перед публикацией."""
    if output.exists() and not replace:
        raise BundleError('Архив уже существует. Пересборка только с явным --replace.')
    epf = audit_epf(root, evidence)
    payload, records, hashes = read_sources(root, plan(root))
    audit_bytes = json.dumps(epf, ensure_ascii=False, indent=2).encode() + b'\n'
    payload['verification/epf-audit.json'] = audit_bytes
    records.append({'path': 'verification/epf-audit.json', 'source': 'generated/epf-audit.json', 'bytes': len(audit_bytes), 'sha256': sha(audit_bytes)})
    for source, digest in hashes.items():
        if sha(stable_read(root / source)) != digest:
            raise BundleError('Исходник изменился во время сборки; повторите после freeze.')
    manifest = {'schemaVersion': 1, 'product': 'ПОКЕМОН — модуль ЛК СВГУ',
        'builtAtUtc': datetime.now(timezone.utc).isoformat(), 'source': source_revision(root),
        'files': sorted(records, key=lambda record: record['path'])}
    output.parent.mkdir(parents=True, exist_ok=True)
    write_zip(output, payload, manifest)
    digest = sha(stable_read(output))
    output.with_suffix('.zip.sha256').write_text(digest + '  ' + output.name + '\n')
    letter = root / 'docs/sdo/SEND-TO-KOPCHENKO.txt'
    if letter.is_file():
        output.with_name('SEND-TO-KOPCHENKO.txt').write_bytes(stable_read(letter))
    return verify_zip(output) | {'archive': str(output.relative_to(root)), 'sha256': digest}


def main():
    """CLI принимает только явный native-evidence/replace, не секреты или файлы произвольного экспорта."""
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--evidence', type=Path, help='Приватный matching native round-trip audit; сам evidence в ZIP не включается')
    parser.add_argument('--replace', action='store_true')
    args = parser.parse_args()
    try:
        print(json.dumps(build(ROOT, OUTPUT, args.evidence, args.replace), ensure_ascii=False, indent=2))
        return 0
    except (BundleError, OSError, ValueError, subprocess.SubprocessError) as error:
        print('Сборка не выполнена: ' + str(error), file=sys.stderr)
        return 1


if __name__ == '__main__':
    raise SystemExit(main())
