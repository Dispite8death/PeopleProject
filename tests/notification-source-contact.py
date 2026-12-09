#!/usr/bin/env python3
"""Проверяет NULL/source contact только в *_test, SMTP подменён; MAX выключен."""
import json
import os
from pathlib import Path
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parent.parent
source = os.environ.get('POKEMON_CONFIG')
if not source:
    raise SystemExit('Нужен POKEMON_CONFIG отдельной *_test БД.')
config = json.loads(Path(source).read_text())
if not config['database']['name'].endswith('_test'):
    raise SystemExit('Разрешена только *_test БД.')
config['mail'] = {
    'enabled': True, 'host': '127.0.0.1', 'port': 1, 'encryption': 'starttls',
    'username': 'fake-mail-user-never-send', 'password': 'fake-mail-password-never-send',
    'fromAddress': 'notifications@example.test', 'fromName': 'Тест',
    'appUrl': 'https://example.test/', 'dailyLimit': 300,
}
config['max'] = {'enabled': False, 'profileLinkingEnabled': False, 'botToken': '', 'botUsername': ''}
php = ['bash', str(ROOT / 'scripts/php.sh')] if os.name != 'nt' else ['php']
with tempfile.TemporaryDirectory(prefix='notification-source-contact-') as folder:
    path = Path(folder) / 'config.json'
    path.write_text(json.dumps(config))
    path.chmod(0o600)
    env = dict(os.environ, POKEMON_CONFIG=str(path))
    for args in [['scripts/migrate.php'], ['tests/backend-fixture.php', 'prepare'],
                 ['tests/notification-source-contact.php']]:
        subprocess.run(php + args, cwd=ROOT, env=env, check=True)
