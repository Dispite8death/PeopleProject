#!/usr/bin/env python3
"""Локальные MAX-тесты без сетевых обращений. Очищает только БД *_test."""
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile

root = Path(__file__).resolve().parent.parent
os.chdir(root)
source = os.environ.get('POKEMON_CONFIG')
if not source:
    raise SystemExit('Укажите POKEMON_CONFIG на отдельную тестовую БД.')
config = json.loads(Path(source).read_text())
if not config['database']['name'].endswith('_test'):
    raise SystemExit('Только БД с суффиксом _test.')
# Никогда не используем настоящий токен, даже если исходный test config его содержит.
config['max'] = {'enabled': True, 'profileLinkingEnabled': True, 'botToken': 'fake-test-token-never-send', 'botUsername': 'test_only_bot'}
# External mail must never be inherited from a developer's config either.
config['mail'] = {'enabled': False}
php = ['bash', str(root / 'scripts/php.sh')] if os.name != 'nt' else ['php']
with tempfile.TemporaryDirectory(prefix='max-tests-') as folder:
    path = Path(folder) / 'config.json'
    path.write_text(json.dumps(config))
    path.chmod(0o600)
    env = dict(os.environ, POKEMON_CONFIG=str(path))
    arguments = sys.argv[1:]
    terminal_only = arguments == ['--terminal-only']
    reserve_only = arguments == ['--reserve-only']
    start_only = arguments == ['--start-only']
    actions_only = terminal_only or reserve_only or start_only or arguments == ['--actions-only']
    steps = [['scripts/migrate.php'], ['tests/backend-fixture.php', 'prepare']]
    if not actions_only:
        steps.append(['tests/max-integration.php', *arguments])
    if '--linkage-only' not in arguments:
        if not actions_only:
            # Existing linkage/delivery scenarios and callback scenarios start
            # from independent fixtures. No production database is accepted.
            steps.append(['tests/backend-fixture.php', 'prepare'])
        steps.append(['tests/max-actions.php', *(['--terminal-only'] if terminal_only else ['--reserve-only'] if reserve_only else ['--start-only'] if start_only else [])])
    for args in steps:
        subprocess.run(php + args, env=env, check=True)
