#!/usr/bin/env python3
"""Настоящий teacherAPI HTTP/PDO + нативный MVC. Только свой _test/loopback; внешние рассылки выключены."""
from datetime import datetime, timedelta
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import shutil
import signal
import socket
import subprocess
import sys
import tempfile
from zoneinfo import ZoneInfo

from institutional.harness import Harness, PHP, ROOT

HELPERS = ROOT / 'tests/onec-teacher/helpers.py'
spec = importlib.util.spec_from_file_location('teacher_api_cases', HELPERS)
cases = importlib.util.module_from_spec(spec)
spec.loader.exec_module(cases)
filter_spec = importlib.util.spec_from_file_location('teacher_only_free', ROOT / 'tests/onec-teacher/only_free.py')
only_free = importlib.util.module_from_spec(filter_spec)
filter_spec.loader.exec_module(only_free)
closed_spec = importlib.util.spec_from_file_location('teacher_closed_states', ROOT / 'tests/onec-teacher/closed_states.py')
closed_states = importlib.util.module_from_spec(closed_spec)
closed_spec.loader.exec_module(closed_states)
sys.path.insert(0, str(ROOT / 'scripts/sdo'))
import _runtime


def port():
    """Выбирает только loopback-порт собственного процесса."""
    with socket.socket() as probe:
        probe.bind(('127.0.0.1', 0))
        return probe.getsockname()[1]


def wait_server(base, process):
    """Ждёт только собственный PHP по loopback, без внешних проверок."""
    import time
    import urllib.request
    for _ in range(100):
        if process.poll() is not None:
            raise RuntimeError('Own PHP test server exited')
        try:
            urllib.request.urlopen(base + '/events/service/onec/v1/groups/query', timeout=.3)
        except urllib.error.HTTPError:
            return
        except OSError:
            time.sleep(.05)
    raise RuntimeError('Own PHP test server readiness timeout')


def start_server(h, log, router, document_root, extra=None):
    """Запускает свой PHP с закрытым конфигом; токен не передаётся аргументом процесса."""
    number = port()
    h.base = f'http://127.0.0.1:{number}'
    env = dict(os.environ, POKEMON_CONFIG=str(h.path), PHP_CLI_SERVER_WORKERS='4')
    env.update(extra or {})
    process = subprocess.Popen(PHP + ['-d', 'session.save_path=' + str(h.path.parent), '-S', f'127.0.0.1:{number}',
        '-t', str(document_root), str(router)], cwd=ROOT, env=env, stdout=log, stderr=log, start_new_session=True)
    wait_server(h.base, process)
    return process


def stop_server(process):
    """Останавливает только process group созданного тестом PHP."""
    if process is not None and process.poll() is None:
        os.killpg(process.pid, signal.SIGTERM)
        process.wait(timeout=10)


def assert_original(original, manifest):
    """Сверяет оригинал по SHA без исполнения index/config и без вывода их содержимого."""
    entries = json.loads(manifest.read_text())['files']
    if any(hashlib.sha256((original / item['path']).read_bytes()).hexdigest() != item['sha256'] for item in entries):
        raise AssertionError('Original host source changed')
    return len(entries)


def native_cases(h, folder, log):
    """Настоящий Router/Controller, собственный приватный bootstrap, без оригинальных Model/Db/индекса."""
    original = ROOT / '.local/svgu-host/original'
    manifest = original.parent / 'original-manifest.json'
    if not original.is_dir() or not manifest.is_file():
        print('SKIP: optional private native reference unavailable; teacher API tests still ran')
        return
    count = assert_original(original, manifest)
    source = ROOT / 'integrations/portal/svgu'
    overlay = folder / 'native-host'
    shutil.copytree(source / 'application', overlay / 'application')
    module = overlay / 'modules/peopleproject-events'
    shutil.copytree(source / 'bridge', module / 'bridge')
    for name in ['autoload.php', 'bootstrap.php', 'config-location.php']:
        shutil.copy2(source / name, module / name)
    config = {'enabled': False, 'projectRoot': str(ROOT), 'documentRoot': str(overlay), 'appConfigFile': str(h.path),
        'onecService': {'enabled': True}}
    private_options = folder / 'native-options.json'
    private_options.write_text(json.dumps(config))
    private_options.chmod(0o600)
    private_config = folder / 'native-config.php'
    private_config.write_text("<?php return json_decode(file_get_contents(__DIR__.'/native-options.json'),true,32,JSON_THROW_ON_ERROR);")
    private_config.chmod(0o600)
    location = str(private_config).replace('\\', '\\\\').replace("'", "\\'")
    (module / 'config-location.php').write_text("<?php return '" + location + "';")
    process = start_server(h, log, ROOT / 'tests/onec-teacher/native-server.php', overlay,
        {'POKEMON_ONEC_NATIVE_TEST': 'synthetic-only', 'POKEMON_ONEC_NATIVE_REFERENCE': str(original), 'POKEMON_ONEC_NATIVE_OVERLAY': str(overlay)})
    try:
        a = cases.ServiceClient(h)
        data, _ = a.call('/requests/detail', {'externalId': 'teacher-event-a'})
        h.check(data['summary']['students']['reserved'] == 1, 'Native service uses same real PDO summary without host identity/layout')
        a.call('/groups/query', expected=403, token=False)
        a.call('/groups/query', expected=403, headers={'Cookie': 'synthetic=host'})
        config['onecService']['enabled'] = False
        private_options.write_text(json.dumps(config))
        a.call('/groups/query', expected=503)
        h.check(assert_original(original, manifest) == count, 'Native teacher API leaves all original host SHA unchanged')
    finally:
        stop_server(process)


def main():
    """Выполняет проверки последовательно, останавливая только свой запуск БД/серверов."""
    path = os.environ.get('POKEMON_CONFIG')
    if not path:
        raise SystemExit('POKEMON_CONFIG for isolated *_test JSON is required')
    settings = json.loads(Path(path).read_text())
    db = settings.get('database', {})
    if db.get('host') != '127.0.0.1' or db.get('port') != 13327 or not db.get('name', '').endswith('_test'):
        raise SystemExit('Only own loopback:13327 *_test database is allowed')
    settings.update(mode='http', portal={'mode': 'sdo'}, mail={'enabled': False}, max={'enabled': False})
    settings['integrations'] = {'onec': {'enabled': True, 'source': 'teacher-test-source', 'authorProvider': 'teacher-test-directory', 'groupProvider': 'teacher-test-directory',
        'provisionPolicy': 'admitted-platform-users', 'token': 'synthetic-test-only-' + 'x' * 48, 'allowLoopbackHttp': True}}
    _runtime.load_state()
    started = False
    process = None
    with tempfile.TemporaryDirectory(prefix='onec-teacher-http-') as temporary, tempfile.TemporaryFile() as log:
        folder = Path(temporary)
        h = Harness('', settings, folder / 'config.json')
        h.save()
        try:
            started = _runtime.start_database()
            h.php('scripts/migrate.php')
            h.php('tests/backend-fixture.php', 'prepare')
            cases.seed(h)
            process = start_server(h, log, ROOT / 'scripts/serve.php', ROOT / 'public')
            start = (datetime.now(ZoneInfo('Asia/Magadan')) + timedelta(days=7)).replace(hour=10, minute=10, second=0, microsecond=0)
            end = start + timedelta(minutes=20)
            cases.workflow(h, start, end)
            only_free.cases(h, cases.ServiceClient(h), start, end)
            closed_states.cases(h, cases.ServiceClient(h))
            cases.provisioning(h)
            settings['integrations']['onec']['allowLoopbackHttp'] = False
            h.save()
            cases.ServiceClient(h).call('/groups/query', expected=403)
            settings['integrations']['onec']['allowLoopbackHttp'] = True
            settings['integrations']['onec']['enabled'] = False
            h.save()
            cases.ServiceClient(h).call('/groups/query', expected=503)
            settings['integrations']['onec']['enabled'] = True
            h.save()
            stop_server(process)
            process = None
            native_cases(h, folder, log)
            h.check(h.count('email_outbox') == 0 and h.count('max_outbox') == 0, 'No real delivery jobs with disabled mail/MAX')
            print(f'PASS: {h.checks} teacher API HTTP/PDO checks (own _test, loopback, no external delivery)')
        except BaseException:
            log.seek(0)
            _runtime.private_write(ROOT / '.local/sdo/logs/onec-teacher-http-error.log', log.read().decode(errors='replace'))
            raise
        finally:
            stop_server(process)
            if started:
                _runtime.stop_database()


if __name__ == '__main__':
    main()
