#!/usr/bin/env python3
"""Проверяет MVC-контроллеры на явно выделенной *_test БД, без сети и доставки."""
import json
import os
from pathlib import Path
import subprocess

ROOT = Path(__file__).resolve().parents[1]
path = os.environ.get('POKEMON_CONFIG')
if not path:
    raise SystemExit('Set POKEMON_CONFIG to an isolated *_test configuration.')
settings = json.loads(Path(path).read_text())
if not settings['database']['name'].endswith('_test'):
    raise SystemExit('Only a dedicated *_test database may be reset.')
if settings.get('mail', {}).get('enabled') or settings.get('max', {}).get('enabled'):
    raise SystemExit('External deliveries must be disabled.')
for args in [['scripts/migrate.php'], ['tests/backend-fixture.php', 'prepare'], ['tests/events-module.php']]:
    subprocess.run(['bash', str(ROOT / 'scripts/php.sh')] + args, cwd=ROOT, check=True)
