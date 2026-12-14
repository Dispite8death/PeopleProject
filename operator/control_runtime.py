"""Операторское управление своим мостом через закрытые файлы, без kill чужих PID."""

import json
import os
from pathlib import Path
import re
import signal
import time

from agent import configured_agent
from desktop_transport import DesktopError
from private_files import assert_private, atomic_private_json, ensure_private_directory
from relay_client import RelayError, private_json


def directory(config):
    """Только локальная stateDirectory; не принимает путь из веб-запроса."""
    root = Path(config['stateDirectory']) / 'operator'
    ensure_private_directory(root)
    return root


def read_control(config):
    """Читает только свою защищённую карточку процесса; чужие PID не исследует."""
    path = directory(config) / 'control.private.json'
    if not path.exists():
        return None
    value = private_json(path)
    if not isinstance(value.get('runId'), str) or not re.fullmatch(r'[a-f0-9]{32}', value['runId']):
        raise OSError('invalid_operator_control')
    return value


def status(config):
    """Недавний heartbeat — признак работы, не доказательство связи с моделью."""
    value = read_control(config)
    if value is None:
        return {'state': 'not_started', 'running': False}
    stamp = value.get('updated')
    recent = type(stamp) in (int, float) and 0 <= time.time() - stamp < 20
    phase = value.get('state') if value.get('state') in ('running', 'stopped') else 'unknown'
    running = phase == 'running' and recent
    error = value.get('error')
    error = error if isinstance(error, str) and re.fullmatch(r'[a-z0-9_]{1,80}', error) else None
    pid = value.get('pid')
    pid = pid if type(pid) is int and 0 < pid <= 0xFFFFFFFF else None
    return {'state': 'running' if running else phase if recent else 'stale',
            'running': running, 'lastError': error, 'pid': pid}


def request_stop(config):
    """Просит завершиться только собственный экземпляр с текущим nonce; PID не убивает."""
    value = read_control(config)
    if value is None or value.get('state') != 'running':
        return {'stopRequested': False, 'state': 'not_running'}
    marker = directory(config) / ('stop-' + value['runId'] + '.private.json')
    atomic_private_json(marker, {'runId': value['runId']})
    return {'stopRequested': True, 'state': 'stopping'}


def run(config, run_id):
    """Single-instance Agent берёт блокировку ДО записи карточки; остановка кооперативная."""
    agent = configured_agent(config)
    root = directory(config)
    marker = root / ('stop-' + run_id + '.private.json')
    stopping = [False]
    for name in ('SIGINT', 'SIGTERM'):
        signal.signal(getattr(signal, name), lambda *_: stopping.__setitem__(0, True))
    failures, error = 0, None
    try:
        while not stopping[0] and not stop_requested(marker, run_id):
            heartbeat(root, run_id, 'running', error)
            try:
                count = agent.cycle()
                failures, error = 0, None
            except (DesktopError, RelayError, OSError) as failure:
                failures += 1
                code = getattr(failure, 'code', 'connection_failed')
                error = code if re.fullmatch(r'[a-z0-9_]{1,80}', code) else 'connection_failed'
            delay = min(30, 2 ** min(failures, 5)) if failures else 2
            if not failures and os.name == 'nt' and config.get('windowsBackend') == 'web-panel':
                delay = 0.15 if count else 0.7
            if not failures and getattr(agent, 'fast_poll', False):
                delay = agent.poll_delay(count)
            idle(root, marker, run_id, stopping, delay, error)
    finally:
        agent.close()
        heartbeat(root, run_id, 'stopped', error)
        if marker.exists():
            assert_private(marker)
            marker.unlink()


def stop_requested(marker, run_id):
    """Принимает только закрытый marker своего запуска, не исполняет его содержимое."""
    return marker.exists() and private_json(marker).get('runId') == run_id


def heartbeat(root, run_id, state, error):
    """Не пишет токены, prompts, context IDs или ответы модели."""
    atomic_private_json(root / 'control.private.json',
                        {'runId': run_id, 'pid': os.getpid(), 'updated': time.time(),
                         'state': state, 'error': error})


def idle(root, marker, run_id, stopping, delay, error):
    """Даже при недоступной сети операторская остановка проверяется каждые 0,2 секунды."""
    deadline, beat = time.monotonic() + delay, 0
    while not stopping[0] and time.monotonic() < deadline:
        if stop_requested(marker, run_id):
            stopping[0] = True
            return
        if time.monotonic() >= beat:
            heartbeat(root, run_id, 'running', error)
            beat = time.monotonic() + 5
        time.sleep(.2)
