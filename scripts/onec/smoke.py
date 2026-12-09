#!/usr/bin/env python3
"""Нативный runtime smoke ObjectModule 1С против одной общей Python loopback-fixture."""
import argparse
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import time
import uuid
from build import build
from runner import run, stop
from settings import ROOT, BuildError, load
from staging import test_copy


def mock(config):
    """Запускает только свой loopback mock на случайном порту, ждёт готовность без открытия внешней сети."""
    directory = config['privateDirectory'] / ('mock-' + uuid.uuid4().hex)
    logs = config['privateDirectory'] / 'logs'
    logs.mkdir(parents=True, mode=0o700, exist_ok=True)
    console = (logs / ('fixture-' + directory.name + '.log')).open('wb')
    command = [sys.executable, str(ROOT / 'tests/onec/mock_server.py'), '--config-dir', str(directory), '--port', '0']
    process = subprocess.Popen(command, stdout=console, stderr=console, start_new_session=os.name != 'nt')
    for _ in range(80):
        if (directory / 'ready.json').is_file():
            console.close()
            return process, directory
        if process.poll() is not None:
            break
        time.sleep(0.1)
    stop(process)
    console.close()
    raise BuildError('Loopback fixture не запустилась; закрытый console.log сохранён.')


def prepare(config, directory):
    """Собирает приватную копию с smoke-формой; production source и output не меняет."""
    staged = test_copy(config, directory / 'peopleproject-onec.json')
    # Самопроверка завершает свой клиент; её файл никогда не заменяет интерактивную обработку.
    staged['output'] = config['privateDirectory'] / 'PeopleProject.smoke.epf'
    form = staged['source'].parent / staged['source'].stem / 'Forms/Main/Ext'
    shutil.copyfile(Path(__file__).with_name('templates') / 'SmokeForm.xml', form / 'Form.xml')
    report = directory / 'native-runtime.json'
    module = (Path(__file__).with_name('templates') / 'SmokeFormModule.bsl').read_text(encoding='utf-8')
    module = module.replace('__SMOKE_REPORT_FILE__', str(report).replace('"', '""'))
    (form / 'Form/Module.bsl').write_text(module, encoding='utf-8')
    compiled = build(staged)
    (directory / 'native-build.json').write_text(json.dumps(compiled, ensure_ascii=False, indent=2) + '\n')
    return staged, report


def smoke(config, manual_confirmation=False, prepare_only=False):
    """Проверяет реальный BSL JSON/HTTP/create/replay/report/cancel; готовность ПРОФ этим не утверждается."""
    process, directory = mock(config)
    try:
        staged, report = prepare(config, directory)
        if prepare_only:
            return {'ok': True, 'preparedOnly': True, 'nativeRuntime': False, 'artifact': str(staged['output']), 'mockStoppedAfterPreparation': True}
        runtime_config = staged.copy()
        if manual_confirmation:
            if os.name != 'nt' and not os.environ.get('DISPLAY'):
                raise BuildError('Нет пользовательского DISPLAY для ручного подтверждения. Headless-защита не обходится.')
            runtime_config.update(headless=False, timeoutSeconds=300)
            print('В открывшейся 1С вручную подтвердите открытие НАШЕЙ тестовой EPF; программа не нажимает кнопки.', flush=True)
        run(runtime_config, 'runtime', ['ENTERPRISE', '/F', staged['filebase'], '/RunModeManagedApplication', '/Execute', staged['output'], '/DisableStartupMessages'], expect_result=False)
        if not report.is_file():
            raise BuildError('1С не записала runtime-доказательство; компиляция не приравнена к выполнению.')
        native = json.loads(report.read_text(encoding='utf-8-sig'))
        traffic = json.loads((directory / 'report.json').read_text(encoding='utf-8'))
        if native.get('ok') is not True or native.get('checks') != 23:
            raise BuildError('Нативный smoke не прошёл; закрытое доказательство: ' + str(report))
        if traffic['requestsCreated'] != 1 or traffic['idempotentReplays'] != 1 or traffic['mailOrMaxSent']:
            raise BuildError('Не совпали доказательства loopback-сценария; проверьте закрытый report.json.')
        result = {'ok': True, 'nativeRuntime': True, 'checks': native['checks'], 'fixtureCalls': traffic['acceptedCalls'],
                  'requestsCreated': 1, 'idempotentReplays': 1, 'realUniversitySystemsUsed': False, 'profVerified': False,
                  'evidenceDirectory': str(directory),
                  'artifactSha256': json.loads((directory / 'native-build.json').read_text())['sha256']}
        (config['privateDirectory'] / 'smoke-last.json').write_text(json.dumps(result, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')
        return result
    finally:
        stop(process)


def main():
    """CLI принимает только build JSON, создаёт собственные временные test-артефакты и завершает mock."""
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--config')
    parser.add_argument('--prepare-only', action='store_true', help='Нативно собрать private smoke EPF, не запускать клиент; mock будет остановлен')
    parser.add_argument('--manual-confirmation', action='store_true', help='Показать обычный клиент для ручного подтверждения открытия нашей EPF; ввод не автоматизируется')
    args = parser.parse_args()
    if os.name != 'nt':
        os.umask(0o077)
    try:
        print(json.dumps(smoke(load(args.config), args.manual_confirmation, args.prepare_only), ensure_ascii=False, indent=2))
        return 0
    except (BuildError, OSError, ValueError) as error:
        print(json.dumps({'ok': False, 'message': str(error)}, ensure_ascii=False), file=sys.stderr)
        return 1


if __name__ == '__main__':
    raise SystemExit(main())
