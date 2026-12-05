#!/usr/bin/env python3
"""Notification-budget policy checks. Only isolated *_test DB and in-memory transports."""
import json
import os
from pathlib import Path
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parent.parent
source = os.environ.get('POKEMON_CONFIG')
if not source:
    raise SystemExit('Set POKEMON_CONFIG to a dedicated *_test configuration.')
config = json.loads(Path(source).read_text())
if not config['database']['name'].endswith('_test'):
    raise SystemExit('Only a dedicated *_test database may be reset.')
config['mail'] = {
    'enabled': True, 'host': '127.0.0.1', 'port': 1, 'encryption': 'starttls',
    'username': 'fake-mail-user-never-send', 'password': 'fake-mail-password-never-send',
    'fromAddress': 'notifications@example.test', 'fromName': 'Policy test',
    'appUrl': 'https://example.test/', 'dailyLimit': 300,
}
config['max'] = {'enabled': True, 'botToken': 'fake-test-token-never-send', 'botUsername': 'test_only_bot'}
php = ['bash', str(ROOT / 'scripts/php.sh')] if os.name != 'nt' else ['php']
with tempfile.TemporaryDirectory(prefix='notification-policy-') as folder:
    path = Path(folder) / 'config.json'
    path.write_text(json.dumps(config))
    path.chmod(0o600)
    env = dict(os.environ, POKEMON_CONFIG=str(path))
    for args in [['scripts/migrate.php'], ['tests/backend-fixture.php', 'prepare'], ['tests/notification-policy.php']]:
        subprocess.run(php + args, cwd=ROOT, env=env, check=True)
