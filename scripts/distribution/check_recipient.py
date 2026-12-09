#!/usr/bin/env python3
"""Проверяет конечный recipient ZIP на русском пути: настоящий runtime reference/CLI и native MVC без реальной БД."""
import argparse
import json
import os
from pathlib import Path
import shutil
import sys
import tempfile
import zipfile
from common import BundleError
from private_verify import name
from recipient_projection import FIRST, SECOND, verify
from test_zip_install import ROOT, check, command, http_checks, private_fixture


def runtime_check(module, folder):
    """SchemaCatalog из финальной «Серверная часть» обязан прочитать свои18/148; закрытые конфиги/БД не открываются."""
    source = ("require $argv[1].'/app/integrations/portal/source-check/bootstrap.php';"
        "$tables=PeopleProject\\Portal\\SourceCheck\\SchemaCatalog::required('lk');"
        "if(count($tables)!==18||array_sum(array_map('count',$tables))!==148)exit(1);echo '18/148';")
    result = command(['bash', str(ROOT / 'scripts/php.sh'), '-r', source, str(module)])
    check(result.stdout == '18/148', 'Финальная серверная часть не прочитала runtime metadata.')
    config = json.loads((module / 'config/modules/svgu-runtime.example.json').read_text())
    config['database'] = {'host': '127.0.0.1', 'port': 9, 'name': 'never_opened_test', 'user': 'unused', 'password': ''}
    private = folder / 'only-current-native-config.json'
    private.write_text(json.dumps(config))
    private.chmod(0o600)
    env = dict(os.environ, POKEMON_CONFIG=str(private), PYTHONDONTWRITEBYTECODE='1')
    env.pop('EVENTS_PORTAL_CONFIG', None)
    source = ("require $argv[1].'/app/bootstrap.php';$v=app_config();"
        "if(function_exists('database')||$v['mail']['enabled']||$v['max']['enabled']||$v['integrations']['onec']['enabled'])exit(1);"
        "echo 'current JSON only; database function not loaded';")
    result = command(['bash', str(ROOT / 'scripts/php.sh'), '-r', source, str(module)], env=env)
    check('current JSON only' in result.stdout, 'Native runtime зависит от удалённого legacy PHP-конфига.')
    for filename in ['portal-db-check.php', 'source-groups.php']:
        command(['bash', str(ROOT / 'scripts/php.sh'), str(module / 'scripts/sdo' / filename), '--help'], env=env)


def test(archive):
    """Читает именно конечный ZIP, временно подставляет отдельный test-контекст только в извлечённой копии и удаляет её."""
    summary = verify(archive)
    with tempfile.TemporaryDirectory(prefix='recipient-runtime-') as temporary:
        folder = Path(temporary)
        extracted = folder / 'передача владельцу'
        extracted.mkdir()
        with zipfile.ZipFile(archive) as source:
            for item in source.infolist():
                target = extracted / name(item.filename)
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_bytes(source.read(item))
        module = extracted / FIRST / 'Серверная часть'
        runtime_check(module, folder)
        host = extracted / SECOND / 'ЛК'
        domain, shim = private_fixture(folder, host, extracted / FIRST, module)
        http_checks(folder, host, domain, shim)
    return summary | {'runtimeSchemaTables': 18, 'runtimeSchemaColumns': 148, 'currentNativeJsonOnly': True, 'operationalCliHelp': True,
        'nativeMvcGet': True, 'unauthenticatedServiceRejected': True, 'databaseAccessed': False}


def main():
    """Внешние службы и живая user E2E-БД не используются, reset/seed не выполняются."""
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('archive', type=Path)
    args = parser.parse_args()
    try:
        print(json.dumps(test(args.archive), ensure_ascii=False, indent=2))
        return 0
    except (BundleError, OSError, ValueError) as error:
        print('Recipient runtime check failed: ' + str(error), file=sys.stderr)
        return 1


if __name__ == '__main__':
    raise SystemExit(main())
