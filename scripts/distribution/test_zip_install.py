#!/usr/bin/env python3
"""Проверяет установку именно из ZIP на приватной копии ЛК; только Router/View и loopback, без БД/индекса."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import shutil
import signal
import socket
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request
import zipfile
from common import BundleError, safe_name
from verify import verify_zip

ROOT = Path(__file__).resolve().parents[2]


def check(condition, reason):
    """condition: факт проверки, reason: безопасный текст; приватное содержимое никогда не печатает."""
    if not condition:
        raise BundleError(reason)


def verify_original(root, manifest):
    """Проверяет оригинальные SHA из внешнего приватного manifest, не исполняя ни одного оригинального файла."""
    entries = json.loads(manifest.read_text())['files']
    for entry in entries:
        path = root / entry['path']
        check(path.is_file() and hashlib.sha256(path.read_bytes()).hexdigest() == entry['sha256'], 'Исходный SHA движка изменился.')
    return len(entries)


def unpack(archive_path, destination):
    """Распаковывает только уже проверенный ZIP в новый временный каталог с закрытыми правами."""
    verify_zip(archive_path)
    destination.mkdir(mode=0o700)
    with zipfile.ZipFile(archive_path) as archive:
        for item in archive.infolist():
            relative = safe_name(item.filename)
            path = destination.joinpath(*relative.parts)
            path.parent.mkdir(parents=True, exist_ok=True)
            with path.open('xb') as stream:
                stream.write(archive.read(item))
            path.chmod(0o600)


def command(args, success=True, env=None):
    """Запускает инструмент ИЗ распакованной поставки; не выводит stderr с возможными приватными путями."""
    result = subprocess.run(args, capture_output=True, text=True, timeout=60,
        env=dict(os.environ, PYTHONDONTWRITEBYTECODE='1') if env is None else env)
    check((result.returncode == 0) is success, 'Инструмент поставки вернул неожиданный результат.')
    return result


def php_string(value):
    """Экранирует только созданный тестом серверный путь; не используется для shell/HTTP или секретов."""
    return "'" + str(value).replace('\\', '\\\\').replace("'", "\\'") + "'"


def private_fixture(folder, host, bundle, module_root=None):
    """Модуль берётся из ZIP; собственные fake-конфиг/shim создаются только в приватной test-копии, в recipient ZIP их нет."""
    domain = folder / 'domain.json'
    settings = {'mode': 'http', 'apiBase': '/api/v1', 'timezone': 'Asia/Magadan', 'portal': {'mode': 'sdo'},
        'database': {'host': '127.0.0.1', 'port': 9, 'name': 'never_opened_test', 'user': 'unused', 'password': ''},
        'mail': {'enabled': False}, 'max': {'enabled': False}, 'integrations': {'onec': {'enabled': True,
            'source': 'distribution-fixture', 'groupProvider': 'distribution-fixture', 'provisionPolicy': 'admitted-platform-users',
            'token': 'synthetic-only-' + 'x' * 48, 'allowLoopbackHttp': True}}}
    domain.write_text(json.dumps(settings))
    domain.chmod(0o600)
    config = folder / 'module.php'
    module_root = bundle / 'server/module' if module_root is None else module_root
    config.write_text("<?php return ['enabled'=>true,'projectRoot'=>" + php_string(module_root)
        + ",'documentRoot'=>" + php_string(host) + ",'appConfigFile'=>" + php_string(domain)
        + ",'trustedIdentityResolver'=>static fn():array=>['id'=>'fixture-student','roles'=>['student'],'active'=>true],"
        + "'permissionResolver'=>static fn(string $permission,array $viewer):bool=>$permission==='events.view',"
        + "'layoutReadyResolver'=>static fn():bool=>true,'onecService'=>['enabled'=>true],"
        + "'assets'=>['style'=>'/assets/css/portal-events.css','script'=>'/modules/peopleproject-events/public/mount.js']];")
    config.chmod(0o600)
    location = host / 'modules/peopleproject-events/config-location.php'
    location.write_text('<?php return ' + php_string(config) + ';')
    shim = host / 'distribution-test-router.php'
    check(not shim.exists(), 'Имя нового test shim уже занято.')
    shutil.copyfile(ROOT / 'scripts/distribution/fixture-native.php', shim)
    return domain, shim


def http_checks(folder, host, domain, shim):
    """Настоящий Router/View выполняет GET, API без Bearer отклоняет до PDO; внешней сети нет."""
    with socket.socket() as probe:
        probe.bind(('127.0.0.1', 0))
        port = probe.getsockname()[1]
    base = f'http://127.0.0.1:{port}'
    env = dict(os.environ, POKEMON_CONFIG=str(domain), POKEMON_DISTRIBUTION_TEST='synthetic-only', POKEMON_DISTRIBUTION_HOST=str(host))
    with tempfile.TemporaryFile() as log:
        process = subprocess.Popen(['bash', str(ROOT / 'scripts/php.sh'), '-d', 'session.save_path=' + str(folder),
            '-S', f'127.0.0.1:{port}', '-t', str(host), str(shim)], cwd=ROOT, env=env, stdout=log, stderr=log, start_new_session=True)
        try:
            body = wait_get(base + '/events', process)
            check('<!DOCTYPE html>' in body and 'data-events-module' in body and 'fixture@example.invalid' in body,
                'ZIP-модуль не отобразился в настоящем layout.')
            request = urllib.request.Request(base + '/events/service/onec/v1/requests/query', method='POST',
                data=json.dumps({'schemaVersion': 1, 'instructorExternalId': '11111111-1111-1111-1111-111111111111',
                    'instructorName': 'Synthetic fixture'}).encode(), headers={'Content-Type': 'application/json'})
            try:
                urllib.request.urlopen(request, timeout=15)
            except urllib.error.HTTPError as error:
                check(error.code == 403 and json.load(error).get('ok') is False, 'API без Bearer не отклонён до БД.')
            else:
                raise BundleError('Неавторизованный API получил доступ.')
        finally:
            os.killpg(process.pid, signal.SIGTERM)
            process.wait(timeout=10)


def runtime_metadata_check(bundle):
    """Загружает настоящий SchemaCatalog из установленного server/module; reference18/148 читается по его реальному пути, без БД."""
    source = ("require $argv[1].'/app/integrations/portal/source-check/bootstrap.php';"
        "$tables=PeopleProject\\Portal\\SourceCheck\\SchemaCatalog::required('lk');"
        "if(count($tables)!==18||array_sum(array_map('count',$tables))!==148)exit(1);"
        "echo 'PASS runtime schema reference18/148';")
    result = command(['bash', str(ROOT / 'scripts/php.sh'), '-r', source, str(bundle / 'server/module')])
    check('PASS runtime schema reference18/148' in result.stdout, 'Установленный SchemaCatalog не прочитал свой runtime reference.')


def wait_get(url, process):
    """Ждёт только свой loopback PHP и возвращает успешный HTML; тела ошибок не печатает."""
    for _ in range(100):
        check(process.poll() is None, 'Тестовый PHP завершился раньше готовности.')
        try:
            with urllib.request.urlopen(url, timeout=3) as response:
                return response.read().decode()
        except urllib.error.HTTPError as error:
            raise BundleError('Нативный GET вернул HTTP ' + str(error.code)) from error
        except OSError:
            time.sleep(.05)
    raise BundleError('Тайм-аут собственного PHP.')


def test(archive, original, manifest):
    """Проверяет payload, dry-run/apply/refusal, runtime из ZIP и неизменность 1256 исходников без БД."""
    count = verify_original(original, manifest)
    with tempfile.TemporaryDirectory(prefix='pokemon-distribution-') as temporary:
        folder = Path(temporary)
        bundle, host = folder / 'bundle', folder / 'host'
        unpack(archive, bundle)
        shutil.copytree(original, host)
        for directory in [host, *(p for p in host.rglob('*') if p.is_dir())]:
            directory.chmod(0o700)
        tool = [sys.executable, str(bundle / 'tools/install.py'), '--bundle-root', str(bundle), '--host-root', str(host)]
        command([sys.executable, str(bundle / 'tools/verify.py'), '--bundle-root', str(bundle)])
        for script in ['portal-db-check.php', 'source-groups.php']:
            command(['bash', str(ROOT / 'scripts/php.sh'), str(bundle / 'server/module/scripts/sdo' / script), '--help'])
        runtime_metadata_check(bundle)
        command([sys.executable, str(bundle / 'onec/scripts/onec/build.py'), '--help'])
        command(tool)
        check(not (host / 'application/controllers/EventsController.php').exists(), 'Dry-run изменил копию движка.')
        command(tool + ['--apply'])
        command(tool + ['--apply'], success=False)
        check(verify_original(host, manifest) == count, 'Overlay изменил существующие файлы.')
        domain, shim = private_fixture(folder, host, bundle)
        http_checks(folder, host, domain, shim)
        check(verify_original(host, manifest) == count and verify_original(original, manifest) == count, 'Runtime изменил оригинал движка.')
        command([sys.executable, str(bundle / 'tools/verify.py'), '--bundle-root', str(bundle)])
    return {'ok': True, 'originalFilesUnchanged': count, 'getWithNativeLayout': True,
        'unauthenticatedApiRejected': True, 'overwriteRefused': True, 'runtimeSchemaTables': 18,
        'runtimeSchemaColumns': 148, 'universityDatabaseAccessed': False}


def main():
    """CLI требует приватный original+manifest и уже собранный ZIP, не скачивает и не подменяет движок."""
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--zip', type=Path, default=ROOT / 'output/distribution/pokemon-svgu-handoff.zip')
    parser.add_argument('--original', type=Path, default=ROOT / '.local/svgu-host/original')
    parser.add_argument('--manifest', type=Path, default=ROOT / '.local/svgu-host/original-manifest.json')
    args = parser.parse_args()
    try:
        print(json.dumps(test(args.zip, args.original, args.manifest), ensure_ascii=False, indent=2))
        return 0
    except (BundleError, OSError, ValueError, subprocess.SubprocessError) as error:
        print('Проверка установки не пройдена: ' + str(error), file=sys.stderr)
        return 1


if __name__ == '__main__':
    raise SystemExit(main())
