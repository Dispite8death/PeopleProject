#!/usr/bin/env python3
"""Security checks against a disposable real Haraka instance with internet delivery paused."""
import importlib.util
import json
import os
from pathlib import Path
import shutil
import signal
import smtplib
import socket
import ssl
import subprocess
import tempfile
import time

ROOT = Path(__file__).resolve().parents[1]
RUNTIME = ROOT / '.local/smtp'
SOURCE = ROOT / 'scripts/smtp'
MANIFEST = json.loads((SOURCE / 'runtime.json').read_text())
NODE = ROOT / '.local/runtime' / ('node-' + MANIFEST['nodeVersion'] + '-linux-x64') / 'bin/node'
HARAKA = RUNTIME / 'node_modules/haraka/bin/haraka'
checks = 0


def verify(condition, label):
    global checks
    if not condition:
        raise AssertionError(label)
    checks += 1


def tls_session(port, context):
    client = smtplib.SMTP('127.0.0.1', port, timeout=5)
    client.ehlo('localhost')
    client.starttls(context=context)
    client.ehlo('localhost')
    return client


if not HARAKA.is_file() or not NODE.is_file():
    raise RuntimeError('Run scripts/smtp/setup.py first; no network installation is performed by this test.')

with tempfile.TemporaryDirectory(prefix='peopleproject-haraka-') as directory:
    instance = Path(directory)
    for name in ['config', 'plugins', 'queue']:
        (instance / name).mkdir(mode=0o700)
    for item in (RUNTIME / 'config').iterdir():
        if item.name != 'peopleproject.json':
            shutil.copyfile(item, instance / 'config' / item.name)
    shutil.copyfile(SOURCE / 'peopleproject.js', instance / 'plugins/peopleproject.js')
    with socket.socket() as probe:
        probe.bind(('127.0.0.1', 0))
        port = probe.getsockname()[1]
    smtp = instance / 'config/smtp.ini'
    smtp.write_text(smtp.read_text().replace('127.0.0.1:2525', '127.0.0.1:' + str(port)))
    # Fake identities never leave the frozen disk queue. The main instance and real address list are untouched.
    policy = {'username': 'fixture-app', 'password': 'fixture-only-local-password', 'fromAddress': 'notifications@peopleproject.test', 'allowedRecipients': ['fixture@peopleproject.test']}
    (instance / 'config/peopleproject.json').write_text(json.dumps(policy))
    (instance / 'config/outbound.ini').write_text('disabled=true\nconcurrency_max=1\nenable_tls=true\nalways_split=true\nlocal_mx_ok=false\n')
    context = ssl.create_default_context(cafile=str(RUNTIME / 'tls/ca.pem'))
    with (instance / 'server.log').open('wb') as log:
        process = subprocess.Popen([str(NODE), str(HARAKA), '-c', str(instance)], cwd=instance, stdin=subprocess.DEVNULL, stdout=log, stderr=subprocess.STDOUT, start_new_session=True)
    try:
        for _ in range(100):
            if process.poll() is not None:
                raise RuntimeError('Disposable Haraka startup failed.')
            try:
                with smtplib.SMTP('127.0.0.1', port, timeout=1) as client:
                    verify(client.noop()[0] == 250, 'real Haraka SMTP listener')
                break
            except (ConnectionRefusedError, TimeoutError):
                time.sleep(0.1)
        else:
            raise RuntimeError('Disposable Haraka listener timeout.')

        with smtplib.SMTP('127.0.0.1', port, timeout=5) as client:
            client.ehlo('localhost')
            verify(client.has_extn('starttls'), 'STARTTLS offered')
            verify(not client.has_extn('auth'), 'no AUTH capability before TLS even on loopback')
            verify(client.docmd('AUTH', 'PLAIN')[0] >= 500, 'plaintext AUTH rejected')
            verify(client.mail(policy['fromAddress'])[0] >= 500, 'plaintext MAIL rejected')
        with tls_session(port, context) as client:
            verify(client.has_extn('auth'), 'AUTH available after verified TLS')
            verify(client.mail(policy['fromAddress'])[0] >= 500, 'TLS without auth cannot submit')
        with tls_session(port, context) as client:
            try:
                client.login(policy['username'], 'incorrect-fixture-password')
                raise AssertionError('Expected authentication failure')
            except smtplib.SMTPAuthenticationError as error:
                verify(error.smtp_code == 535, 'wrong password rejected')
            verify(client.mail(policy['fromAddress'])[0] >= 500, 'failed auth never grants relay')
        with tls_session(port, context) as client:
            verify(client.login(policy['username'], policy['password'])[0] == 235, 'correct application auth')
            verify(client.mail('other@peopleproject.test')[0] >= 500, 'unknown envelope sender rejected')
            client.rset()
            verify(client.mail(policy['fromAddress'])[0] == 250, 'configured sender accepted')
            verify(client.rcpt('unknown@peopleproject.test')[0] >= 500, 'non-allowlisted recipient rejected')
            client.rset()
            verify(client.mail(policy['fromAddress'])[0] == 250, 'auth retained for next transaction')
            verify(client.rcpt(policy['allowedRecipients'][0])[0] == 250, 'allowlisted recipient accepted')
            response = client.data('From: ' + policy['fromAddress'] + '\r\nTo: fixture@peopleproject.test\r\nSubject: Frozen queue fixture\r\nMessage-ID: <local-fixture@peopleproject.test>\r\n\r\nSynthetic local queue test, no external delivery.\r\n')
            verify(response[0] == 250, 'real Haraka accepted to disk queue')
        queue = [item for item in (instance / 'queue').iterdir() if item.is_file() and not item.name.startswith('.')]
        verify(len(queue) == 1, 'one persistent disk queue item')
        time.sleep(0.3)
        verify(queue[0].exists(), 'paused queue item stays on disk')
        verify('disabled=true' in (instance / 'config/outbound.ini').read_text(), 'internet delivery remains explicitly disabled')
        verify(process.poll() is None, 'SMTP remains available after queue acceptance')
        try:
            with tls_session(port, ssl.create_default_context()):
                raise AssertionError('Untrusted project CA was unexpectedly accepted')
        except ssl.SSLCertVerificationError:
            verify(True, 'untrusted CA rejected')
        wrong_name = ssl.create_default_context(cafile=str(RUNTIME / 'tls/ca.pem'))
        try:
            with socket.create_connection(('127.0.0.1', port), timeout=5) as raw:
                raw_file = raw.makefile('rwb', buffering=0)
                raw_file.readline()
                raw_file.write(b'EHLO localhost\r\n')
                while True:
                    line = raw_file.readline()
                    if line[3:4] != b'-':
                        break
                raw_file.write(b'STARTTLS\r\n')
                verify(raw_file.readline().startswith(b'220'), 'TLS upgrade for hostname check')
                raw_file.close()
                wrong_name.wrap_socket(raw, server_hostname='wrong-host.peopleproject.test')
                raise AssertionError('Wrong hostname accepted')
        except ssl.SSLCertVerificationError:
            verify(True, 'certificate hostname mismatch rejected')
    finally:
        os.killpg(process.pid, signal.SIGTERM)
        try:
            process.wait(timeout=12)
        except subprocess.TimeoutExpired:
            os.killpg(process.pid, signal.SIGKILL)
            process.wait(timeout=5)

    # PID identity prevents this manager from stopping an unrelated process.
    spec = importlib.util.spec_from_file_location('local_smtp_manager', SOURCE / 'manage.py')
    manager = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(manager)
    manager.RUNTIME = instance
    manager.PID_FILE = instance / 'haraka.pid'
    manager.PID_FILE.write_text(str(os.getpid()))
    verify(manager.own_pid() is None, 'unrelated PID not treated as own server')
    outbound = instance / 'config/outbound.ini'
    original = outbound.read_text()
    verify(manager.outbound_paused(), 'one explicit pause setting accepted')
    outbound.write_text(original + '\ndisabled=false\n')
    verify(not manager.outbound_paused(), 'conflicting duplicate pause settings rejected')
    outbound.write_text(original)
    (instance / 'config/outbound.json').write_text('{"disabled":false}')
    verify(not manager.outbound_paused(), 'JSON override cannot bypass pause proof')
    (instance / 'config/outbound.json').unlink()
    try:
        manager.resume(True)
        raise AssertionError('External resume without readiness unexpectedly allowed')
    except RuntimeError:
        verify('disabled=true' in (instance / 'config/outbound.ini').read_text(), 'resume without domain/IP proof keeps outbound paused')

print(f'PASS: {checks} real Haraka local security/queue checks (external delivery disabled)')
