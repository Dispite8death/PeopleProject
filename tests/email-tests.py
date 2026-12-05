#!/usr/bin/env python3
"""Проверки почтовой очереди без внешней сети. Очищает только БД *_test.

POKEMON_CONFIG=/absolute/test-config.json python3 tests/email-tests.py
Не запускайте одновременно с backend-http.py или max-tests.py на той же БД.
"""
import json
import os
from pathlib import Path
import subprocess
import tempfile


ROOT = Path(__file__).resolve().parent.parent
os.chdir(ROOT)
source = os.environ.get('POKEMON_CONFIG')
if not source:
    raise SystemExit('Укажите POKEMON_CONFIG на отдельную тестовую БД.')
config = json.loads(Path(source).read_text())
if not config['database']['name'].endswith('_test'):
    raise SystemExit('Только БД с суффиксом _test.')

# Реальные настройки не наследуются даже из тестового файла. PHP-тест использует
# только FakeMailTransport и дополнительно проверяет этот маркер конфигурации.
config['mail'] = {
    'enabled': True,
    'host': '127.0.0.1',
    'port': 1,
    'encryption': 'starttls',
    'username': 'fake-mail-user-never-send',
    'password': 'fake-mail-password-never-send',
    'fromAddress': 'notifications@example.test',
    'fromName': 'Тестовая платформа',
    'appUrl': 'https://example.test/',
}
config['max'] = {
    'enabled': True,
    'botToken': 'fake-test-token-never-send',
    'botUsername': 'test_only_bot',
}
php = ['bash', str(ROOT / 'scripts/php.sh')] if os.name != 'nt' else ['php']
with tempfile.TemporaryDirectory(prefix='email-tests-') as folder:
    path = Path(folder) / 'config.json'
    path.write_text(json.dumps(config))
    path.chmod(0o600)
    disabled = Path(folder) / 'disabled.json'
    config['mail']['enabled'] = False
    disabled.write_text(json.dumps(config))
    disabled.chmod(0o600)
    env = dict(os.environ, POKEMON_CONFIG=str(path))
    for args, selected_config in [
        (['scripts/migrate.php'], path),
        (['tests/backend-fixture.php', 'prepare'], path),
        (['tests/email-integration.php', '--disabled'], disabled),
        (['tests/email-integration.php'], path),
    ]:
        subprocess.run(php + args, env=dict(env, POKEMON_CONFIG=str(selected_config)), check=True)
