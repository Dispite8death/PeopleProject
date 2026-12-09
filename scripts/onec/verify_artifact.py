#!/usr/bin/env python3
"""Нативная обратная выгрузка конкретной публичной EPF для аудита распространяемого пакета."""
import argparse
import hashlib
import json
import os
import sys
import uuid
from settings import BuildError, load, filebase
from runner import run


def verify(config):
    """Связывает hash именно существующей public EPF со свежей нативной XML/BSL выгрузкой, без runtime-запуска."""
    if config['testArtifact'] or not config['output'].is_file():
        raise BuildError('Нужен существующий публичный EPF, не приватная smoke-копия.')
    base = filebase(config)
    if not (base / '1Cv8.1CD').is_file():
        raise BuildError('Сначала создайте свою пустую test-базу обычным build.py.')
    digest = hashlib.sha256(config['output'].read_bytes()).hexdigest()
    dump = config['privateDirectory'] / ('audit-roundtrip-' + uuid.uuid4().hex)
    dump.mkdir(mode=0o700)
    operation = run(config, 'audit-public', ['DESIGNER', '/F', base, '/DumpExternalDataProcessorOrReportToFiles', dump, config['output']])
    if hashlib.sha256(config['output'].read_bytes()).hexdigest() != digest or not list(dump.glob('*.xml')):
        raise BuildError('Артефакт изменился во время проверки или нативная выгрузка пуста.')
    result = {'ok': True, 'artifact': str(config['output']), 'sha256': digest, 'dumpDirectory': str(dump),
              'nativeRoundtrip': True, 'runtimeVerified': False, 'profVerified': False, 'operation': operation}
    evidence = config['privateDirectory'] / ('public-build-evidence-' + digest + '.json')
    evidence.write_text(json.dumps(result, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')
    return result | {'evidenceFile': str(evidence)}


def main():
    """CLI выбирает только build JSON с уже ограниченными путями; конфиги/сеть университета не читает."""
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--config')
    args = parser.parse_args()
    if os.name != 'nt':
        os.umask(0o077)
    try:
        print(json.dumps(verify(load(args.config)), ensure_ascii=False, indent=2))
        return 0
    except (BuildError, OSError) as error:
        print(json.dumps({'ok': False, 'message': str(error)}, ensure_ascii=False), file=sys.stderr)
        return 1


if __name__ == '__main__':
    raise SystemExit(main())
