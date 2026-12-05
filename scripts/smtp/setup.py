#!/usr/bin/env python3
"""Install an isolated, loopback-only Haraka runtime; never enable external delivery."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import platform
import secrets
import shutil
import subprocess
import tarfile
import urllib.request

ROOT = Path(__file__).resolve().parents[2]
SOURCE = Path(__file__).resolve().parent
RUNTIME = ROOT / '.local/smtp'
MANIFEST = json.loads((SOURCE / 'runtime.json').read_text())
NODE_HOME = ROOT / '.local/runtime' / ('node-' + MANIFEST['nodeVersion'] + '-linux-x64')


def write_private(path, content):
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(content)
    path.chmod(0o600)


def run(command, **kwargs):
    result = subprocess.run(command, cwd=RUNTIME, capture_output=True, text=True, **kwargs)
    if result.returncode:
        raise RuntimeError('LOCAL_SMTP_SETUP_COMMAND_FAILED: ' + Path(str(command[0])).name + '\n' + result.stderr[-1800:])
    return result


def install_node():
    if platform.system() != 'Linux' or platform.machine() not in ['x86_64', 'amd64']:
        raise RuntimeError('This pinned local runtime currently supports Linux x86-64 only.')
    if (NODE_HOME / 'bin/node').is_file():
        return
    archives = ROOT / '.local/runtime/downloads'
    archives.mkdir(parents=True, exist_ok=True)
    archive = archives / MANIFEST['nodeArchive']
    url = 'https://nodejs.org/dist/' + MANIFEST['nodeVersion'] + '/' + MANIFEST['nodeArchive']
    if not archive.exists() or hashlib.sha256(archive.read_bytes()).hexdigest() != MANIFEST['nodeSha256']:
        with urllib.request.urlopen(url, timeout=90) as source:
            temporary = archive.with_suffix('.download')
            with temporary.open('wb') as target:
                shutil.copyfileobj(source, target)
        if hashlib.sha256(temporary.read_bytes()).hexdigest() != MANIFEST['nodeSha256']:
            temporary.unlink()
            raise RuntimeError('NODE_SHA256_MISMATCH')
        temporary.replace(archive)
    with tarfile.open(archive) as bundle:
        bundle.extractall(path=NODE_HOME.parent, filter='data')
    print('Node ' + MANIFEST['nodeVersion'] + ' installed; official SHA-256 verified.')


def install_haraka():
    shutil.copyfile(SOURCE / 'package.json', RUNTIME / 'package.json')
    lock = SOURCE / 'package-lock.json'
    if lock.exists():
        shutil.copyfile(lock, RUNTIME / 'package-lock.json')
    environment = os.environ.copy()
    environment['PATH'] = str(NODE_HOME / 'bin') + os.pathsep + environment.get('PATH', '')
    environment['npm_config_cache'] = str(ROOT / '.local/npm-cache')
    npm = [str(NODE_HOME / 'bin/node'), str(NODE_HOME / 'lib/node_modules/npm/bin/npm-cli.js')]
    run(npm + ['ci' if lock.exists() else 'install', '--ignore-scripts', '--omit=dev', '--omit=optional', '--no-fund', '--no-audit'], env=environment, timeout=180)
    if not lock.exists():
        shutil.copyfile(RUNTIME / 'package-lock.json', lock)
    audit = subprocess.run(npm + ['audit', '--omit=dev', '--omit=optional', '--json'], cwd=RUNTIME, env=environment, capture_output=True, text=True, timeout=45)
    report = json.loads(audit.stdout)
    write_private(RUNTIME / 'npm-audit.json', json.dumps(report, indent=2) + '\n')
    vulnerabilities = report.get('metadata', {}).get('vulnerabilities', {})
    print('Haraka ' + MANIFEST['harakaVersion'] + ' installed; audit: ' + json.dumps(vulnerabilities))
    if vulnerabilities.get('high', 0) or vulnerabilities.get('critical', 0):
        raise RuntimeError('SMTP_DEPENDENCY_AUDIT_REQUIRES_REVIEW')


def certificates():
    tls = RUNTIME / 'tls'
    tls.mkdir(mode=0o700, exist_ok=True)
    if (tls / 'server.pem').exists() and (tls / 'ca.pem').exists():
        return
    run(['openssl', 'req', '-x509', '-newkey', 'rsa:3072', '-nodes', '-keyout', str(tls / 'ca.key'), '-out', str(tls / 'ca.pem'), '-days', '3650', '-subj', '/CN=PeopleProject Local SMTP CA', '-addext', 'basicConstraints=critical,CA:TRUE', '-addext', 'keyUsage=critical,keyCertSign,cRLSign'])
    run(['openssl', 'req', '-new', '-newkey', 'rsa:2048', '-nodes', '-keyout', str(tls / 'server.key'), '-out', str(tls / 'server.csr'), '-subj', '/CN=localhost'])
    extensions = tls / 'server.ext'
    write_private(extensions, 'subjectAltName=DNS:localhost,IP:127.0.0.1\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\n')
    run(['openssl', 'x509', '-req', '-in', str(tls / 'server.csr'), '-CA', str(tls / 'ca.pem'), '-CAkey', str(tls / 'ca.key'), '-CAcreateserial', '-out', str(tls / 'server.pem'), '-days', '365', '-sha256', '-extfile', str(extensions)])
    for path in tls.iterdir():
        path.chmod(0o600)


def configure(recipients_file):
    for name in ['config', 'plugins', 'queue', 'logs']:
        (RUNTIME / name).mkdir(mode=0o700, exist_ok=True)
    policy_file = RUNTIME / 'config/peopleproject.json'
    if policy_file.exists():
        policy = json.loads(policy_file.read_text())
    else:
        policy = {'username': 'peopleproject-' + secrets.token_hex(6), 'password': secrets.token_urlsafe(48), 'fromAddress': 'notifications@peopleproject.test', 'allowedRecipients': []}
    if recipients_file:
        recipients = json.loads(Path(recipients_file).read_text())
        if not isinstance(recipients, list) or not recipients or any(not isinstance(item, str) or '@' not in item or '\r' in item or '\n' in item for item in recipients):
            raise RuntimeError('RECIPIENTS_FILE_MUST_BE_A_JSON_ADDRESS_LIST')
        policy['allowedRecipients'] = recipients
    write_private(policy_file, json.dumps(policy, ensure_ascii=False, indent=2) + '\n')
    for template in (SOURCE / 'config').iterdir():
        content = template.read_text()
        if template.name == 'tls.ini':
            content = content.replace('../tls/server.key', str(RUNTIME / 'tls/server.key')).replace('../tls/server.pem', str(RUNTIME / 'tls/server.pem'))
        # Re-running setup never activates internet delivery or overwrites an existing queue.
        write_private(RUNTIME / 'config' / template.name, content)
    write_private(RUNTIME / 'config/me', 'smtp.peopleproject.test\n')
    shutil.copyfile(SOURCE / 'peopleproject.js', RUNTIME / 'plugins/peopleproject.js')
    (RUNTIME / 'plugins/peopleproject.js').chmod(0o600)
    settings = {'enabled': False, 'host': '127.0.0.1', 'port': 2525, 'encryption': 'starttls', 'username': policy['username'], 'password': policy['password'], 'fromAddress': policy['fromAddress'], 'fromName': 'ПОКЕМОН', 'appUrl': 'http://localhost:18080/', 'caFile': '.local/smtp/tls/ca.pem'}
    write_private(RUNTIME / 'client-mail.json', json.dumps(settings, ensure_ascii=False, indent=2) + '\n')
    print('TLS CA, application credentials and paused outbound config are ready in .local/smtp/. Secrets were not printed.')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--recipients-file', help='Private JSON list of addresses explicitly authorized for local testing.')
    arguments = parser.parse_args()
    os.umask(0o077)
    RUNTIME.mkdir(parents=True, mode=0o700, exist_ok=True)
    RUNTIME.chmod(0o700)
    pid_file = RUNTIME / 'haraka.pid'
    if pid_file.exists():
        try:
            os.kill(int(pid_file.read_text()), 0)
            raise RuntimeError('Stop the local SMTP runtime before changing its installation/configuration.')
        except ProcessLookupError:
            pass
    install_node()
    install_haraka()
    certificates()
    configure(arguments.recipients_file)
    print('Start with: python3 scripts/smtp/manage.py start')


if __name__ == '__main__':
    main()
