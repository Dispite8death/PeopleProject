#!/usr/bin/env python3
"""Проверяет независимый флаг привязки MAX без БД и реальных токенов."""
import json
import os
from pathlib import Path
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]
base = json.loads((ROOT / 'config/example.json').read_text())
base['mail'] = {'enabled': False}
for enabled, flag, expected in [(False, True, False), (True, None, False),
                                (True, False, False), (True, 'true', False), (True, True, True)]:
    value = dict(base)
    value['max'] = {'enabled': enabled, 'botToken': 'fake-test-token-never-send', 'botUsername': 'test_only_bot'}
    if flag is not None:
        value['max']['profileLinkingEnabled'] = flag
    with tempfile.TemporaryDirectory(prefix='max-linking-policy-') as folder:
        path = Path(folder) / 'config.json'
        path.write_text(json.dumps(value), encoding='utf-8')
        path.chmod(0o600)
        env = dict(os.environ, POKEMON_CONFIG=str(path))
        subprocess.run(['bash', 'scripts/php.sh', 'tests/max-linking-policy.php',
                        'enabled' if expected else 'disabled'], cwd=ROOT, env=env, check=True)
