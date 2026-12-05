#!/usr/bin/env python3
"""Read-only profile checks in a dedicated loopback *_test database; no deliveries."""
import json
import os
from pathlib import Path
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parent.parent
source = os.environ.get('POKEMON_CONFIG')
if not source:
    raise SystemExit('Set POKEMON_CONFIG to a dedicated *_test database.')
config = json.loads(Path(source).read_text())
if not config['database']['name'].endswith('_test') or config['database']['host'] not in ['127.0.0.1', 'localhost', '::1']:
    raise SystemExit('Only a dedicated loopback *_test database is supported.')
config['mail'] = {'enabled': False}
config['max'] = {'enabled': False}
php = ['bash', str(ROOT / 'scripts/php.sh')]
with tempfile.TemporaryDirectory(prefix='participation-profile-tests-') as folder:
    path = Path(folder) / 'config.json'
    path.write_text(json.dumps(config))
    path.chmod(0o600)
    env = dict(os.environ, POKEMON_CONFIG=str(path))
    for step in [['scripts/migrate.php'], ['tests/backend-fixture.php', 'prepare'], ['tests/participation-profiles.php']]:
        subprocess.run(php + step, cwd=ROOT, env=env, check=True)
