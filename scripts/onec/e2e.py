#!/usr/bin/env python3
"""start/status/stop локального 1С→PHP→*_test→studentMVC стенда; в production ZIP не включается."""
import argparse
import json
import os
from pathlib import Path
import secrets
import signal
import subprocess
import sys
import time
from e2e_setup import BASE, ROOT, environment, free_port, launch, original_unchanged, php, prepare_files, private, seed
from e2e_checks import Run

sys.path.insert(0, str(ROOT / 'scripts/sdo'))
import _runtime


def process_identity(pid):
    """Читает только PID/starttime/command собственного PHP, чтобы stop не присвоил переиспользованный PID."""
    result = subprocess.run(['ps', '-p', str(pid), '-o', 'lstart=', '-o', 'args='], capture_output=True, text=True)
    if result.returncode or str(ROOT / 'scripts/onec/e2e_router.php') not in result.stdout or '127.0.0.1:' not in result.stdout:
        return None
    return result.stdout.strip()


def state():
    """Читает только свой закрытый state; отсутствие означает, что fixture не запускалась."""
    path = BASE / 'state.json'
    return json.loads(path.read_text()) if path.is_file() else None


def stop():
    """Останавливает исключительно PID с совпавшим start/command и свою MariaDB, только если fixture её стартовала."""
    saved = state()
    if saved is None:
        return {'ok': True, 'running': False}
    current = process_identity(saved['pid'])
    if current is not None:
        if current != saved['processIdentity'] or os.getpgid(saved['pid']) != saved['pid']:
            raise RuntimeError('Process ownership mismatch; no signal sent.')
        os.killpg(saved['pid'], signal.SIGTERM)
        for _ in range(100):
            if process_identity(saved['pid']) is None:
                break
            time.sleep(.05)
        else:
            raise RuntimeError('Own PHP is still stopping; no forced kill.')
    if saved.get('databaseStartedByFixture'):
        _runtime.load_state()
        _runtime.stop_database()
    unchanged = original_unchanged()
    saved['stopped'] = True
    private(BASE / 'state.json', saved)
    return {'ok': True, 'running': False, 'unchangedOriginalFiles': unchanged}


def start():
    """Поднимает только owned fixture, проверяет реальный PHP/MVC путь, очищает тестовую заявку и оставляет стенд живым."""
    saved = state()
    if saved and process_identity(saved['pid']) is not None:
        raise RuntimeError('Own E2E fixture already running; use status/stop, no implicit reset.')
    count = original_unchanged()
    _runtime.load_state()
    port = free_port()
    config = prepare_files(secrets.token_urlsafe(40), port)
    started, process = False, None
    try:
        started = _runtime.start_database()
        seed()
        process = launch(port)
        identity = process_identity(process.pid)
        if identity is None:
            raise RuntimeError('Own PHP process identity unavailable.')
        saved = {'version': 1, 'pid': process.pid, 'processIdentity': identity, 'port': port,
            'databaseStartedByFixture': started, 'stopped': False, 'baseUrl': 'http://127.0.0.1:' + str(port)}
        private(BASE / 'state.json', saved)
        report = Run(saved['baseUrl'], config).execute()
        report['unchangedOriginalFiles'] = original_unchanged()
        if report['unchangedOriginalFiles'] != count:
            raise RuntimeError('Original inventory changed during E2E run.')
        seed()
        report.update({'ok': True, 'manualOnecPending': True, 'resetForManualOnec': True,
            'baseUrl': saved['baseUrl'], 'privateOnecConfig': str(BASE / 'onec-server.json')})
        private(BASE / 'report.json', report)
        private(BASE / 'README.txt', instructions(saved['baseUrl']))
        return report
    except BaseException:
        if process is not None and process.poll() is None:
            os.killpg(process.pid, signal.SIGTERM)
            process.wait(timeout=10)
        if started:
            _runtime.stop_database()
        raise


def instructions(base):
    """Формирует только локальные synthetic ссылки/CLI; секрет из JSON никогда не печатается."""
    return '\n'.join(['ЛОКАЛЬНЫЙ ТЕСТ, НЕ РЕАЛЬНАЯ АВТОРИЗАЦИЯ УНИВЕРСИТЕТА.',
        'Почта/MAX выключены; только собственная *_test БД13327.', 'Начало: ' + base + '/__e2e/',
        'Приглашаемая группа в 1С: ТЕСТ-ГРУППА-1С.', 'Для резерва установите лимит1, затем отвечайте разными студентами.',
        *[base + '/__e2e/student/' + name for name in ['one', 'two', 'three', 'outsider']],
        'Выбор профиля меняет текущий браузер; для одновременного сравнения используйте отдельные browser profiles.',
        'Секретный config для приватной тестовой EPF: ' + str(BASE / 'onec-server.json'),
        'Не запускать другие *_test runner до stop: python3 scripts/onec/e2e.py stop.',
        'Сам сценарий1С пользователь заполняет в настоящей форме. Автопроверка выше использовала HTTP-клиент, а не runtime1С.'])


def status():
    """Возвращает состояние своего процесса и synthetic counts; никаких паролей/токенов в stdout."""
    saved = state()
    if saved is None or process_identity(saved['pid']) != saved['processIdentity']:
        return {'ok': True, 'running': False}
    snapshot = json.loads(php('scripts/onec/e2e_seed.php', 'status'))
    return {'ok': True, 'running': True, 'baseUrl': saved['baseUrl'], 'databasePort': 13327,
        'privateOnecConfig': str(BASE / 'onec-server.json'), 'syntheticState': snapshot}


def main():
    """CLI без токенов/произвольных host/database paths; работа только в фиксированном .local fixture."""
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['start', 'status', 'stop'])
    args = parser.parse_args()
    try:
        result = {'start': start, 'status': status, 'stop': stop}[args.action]()
        print(json.dumps(result, ensure_ascii=False, indent=2))
        return 0
    except (RuntimeError, OSError, ValueError, AssertionError, subprocess.SubprocessError) as error:
        print('E2E operation failed: ' + str(error), file=sys.stderr)
        return 1


if __name__ == '__main__':
    raise SystemExit(main())
