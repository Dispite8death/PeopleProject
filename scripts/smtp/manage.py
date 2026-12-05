#!/usr/bin/env python3
"""Manage only this checkout's loopback SMTP process; internet delivery stays paused by default."""
import argparse
import json
import os
from pathlib import Path
import re
import signal
import socket
import subprocess
import sys
import time

ROOT = Path(__file__).resolve().parents[2]
SOURCE = Path(__file__).resolve().parent
RUNTIME = ROOT / '.local/smtp'
MANIFEST = json.loads((SOURCE / 'runtime.json').read_text())
NODE = ROOT / '.local/runtime' / ('node-' + MANIFEST['nodeVersion'] + '-linux-x64') / 'bin/node'
HARAKA = RUNTIME / 'node_modules/haraka/bin/haraka'
PID_FILE = RUNTIME / 'haraka.pid'


def own_pid():
    if not PID_FILE.exists():
        return None
    try:
        pid = int(PID_FILE.read_text())
        proc = Path('/proc') / str(pid)
        if proc.stat().st_uid != os.getuid():
            return None
        arguments = (proc / 'cmdline').read_bytes().split(b'\0')
        expected = [os.fsencode(NODE), os.fsencode(HARAKA), b'-c', os.fsencode(RUNTIME)]
        return pid if arguments[:4] == expected else None
    except (FileNotFoundError, ProcessLookupError, ValueError, PermissionError):
        return None


def queue_count():
    folder = RUNTIME / 'queue'
    return len([p for p in folder.iterdir() if p.is_file() and not p.name.startswith('.')]) if folder.exists() else 0


def outbound_paused():
    config = RUNTIME / 'config/outbound.ini'
    if not config.exists() or any((RUNTIME / 'config' / ('outbound.' + extension)).exists() for extension in ['json', 'yaml', 'yml']):
        return False
    assignments = re.findall(r'^\s*disabled\s*=\s*([^;\r\n]*)', config.read_text(), re.M | re.I)
    return [value.strip().lower() for value in assignments] == ['true']


def status():
    result = {'running': own_pid() is not None, 'listen': '127.0.0.1:2525', 'outboundPaused': outbound_paused(), 'queueFiles': queue_count(), 'queueDirectory': str(RUNTIME / 'queue'), 'logFile': str(RUNTIME / 'logs/haraka.log'), 'caFile': str(RUNTIME / 'tls/ca.pem')}
    print(json.dumps(result, indent=2))


def check_listener():
    config = (RUNTIME / 'config/smtp.ini').read_text()
    listeners = re.findall(r'^\s*listen\s*=\s*(.+?)\s*$', config, re.M)
    if listeners != ['127.0.0.1:2525'] or re.search(r'^\s*(listen_host|port|smtps_port)\s*=', config, re.M):
        raise RuntimeError('Only the isolated 127.0.0.1:2525 listener is supported by this manager.')


def start():
    if own_pid():
        status()
        return
    if not NODE.is_file() or not HARAKA.is_file():
        raise RuntimeError('Run python3 scripts/smtp/setup.py first.')
    check_listener()
    if not outbound_paused():
        raise RuntimeError('External delivery is not paused. Explicit readiness review is required; restore disabled=true for local startup.')
    try:
        with socket.create_connection(('127.0.0.1', 2525), timeout=1):
            raise RuntimeError('Port2525 is already occupied; no existing process was stopped.')
    except ConnectionRefusedError:
        pass
    os.umask(0o077)
    (RUNTIME / 'logs').mkdir(mode=0o700, exist_ok=True)
    with (RUNTIME / 'logs/haraka.log').open('ab') as output:
        child = subprocess.Popen([str(NODE), str(HARAKA), '-c', str(RUNTIME)], cwd=RUNTIME, stdin=subprocess.DEVNULL, stdout=output, stderr=subprocess.STDOUT, start_new_session=True)
    PID_FILE.write_text(str(child.pid) + '\n')
    PID_FILE.chmod(0o600)
    for _ in range(80):
        if child.poll() is not None:
            PID_FILE.unlink(missing_ok=True)
            raise RuntimeError('Local SMTP startup failed; inspect .local/smtp/logs/haraka.log.')
        try:
            with socket.create_connection(('127.0.0.1', 2525), timeout=1) as connection:
                if connection.recv(1024).startswith(b'220'):
                    status()
                    return
        except (ConnectionRefusedError, TimeoutError):
            pass
        time.sleep(0.1)
    stop()
    raise RuntimeError('Local SMTP did not become ready; inspect .local/smtp/logs/haraka.log.')


def stop():
    pid = own_pid()
    if pid is None:
        print('This checkout has no running SMTP process; other processes were untouched.')
        return
    os.killpg(pid, signal.SIGTERM)
    for _ in range(100):
        if own_pid() is None:
            break
        time.sleep(0.1)
    else:
        # PID identity is checked again before acting on this own process group.
        if own_pid() == pid:
            os.killpg(pid, signal.SIGKILL)
    PID_FILE.unlink(missing_ok=True)
    print('Stopped this checkout\'s local SMTP process.')


def resume(confirmed):
    if own_pid():
        raise RuntimeError('Stop this checkout\'s SMTP listener before any external-delivery configuration review.')
    # This local-only profile intentionally has no automatic production-enable path.
    # A handwritten readiness JSON must not bypass domain, DNS, DKIM signer or queued-message review.
    raise RuntimeError('External delivery remains paused. A separate production setup is required: owned sender domain, publicIP/PTR, outbound25, SPF/DKIM/DMARC and review of queued messages. This local profile cannot enable internet delivery.')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['start', 'status', 'stop', 'resume'])
    parser.add_argument('--confirm-external-delivery', action='store_true')
    arguments = parser.parse_args()
    try:
        {'start': start, 'status': status, 'stop': stop, 'resume': lambda: resume(arguments.confirm_external_delivery)}[arguments.action]()
    except (OSError, ValueError, RuntimeError) as error:
        print(str(error), file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
