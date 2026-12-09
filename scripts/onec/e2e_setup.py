"""Собственная локальная E2E-сборка: закрытые настройки/overlay, без настоящих университетских подключений."""
import hashlib
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import time
import urllib.error
import urllib.request

ROOT = Path(__file__).resolve().parents[2]
BASE = ROOT / '.local/onec-e2e'
ORIGINAL = ROOT / '.local/svgu-host/original'
PHP = ['bash', str(ROOT / 'scripts/php.sh')]
OWNER = {'purpose': 'peopleproject-onec-e2e', 'version': 1}
TEACHER = '11111111-1111-1111-1111-111111111111'
TEACHER_NAME = 'Тестовый преподаватель · 1С'


def private(path, value):
    """Пишет только свой файл0600 в закрытом .local; value — JSON-данные либо текст, никогда stdout."""
    path.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
    content = value if isinstance(value, str) else json.dumps(value, ensure_ascii=False, indent=2)
    descriptor = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(descriptor, 'w') as output:
        output.write(content)
    path.chmod(0o600)


def original_unchanged():
    """Сверяет все SHA приватного эталона без выполнения index/config/Model/Db и без вывода содержимого."""
    entries = json.loads((ORIGINAL.parent / 'original-manifest.json').read_text())['files']
    for item in entries:
        if hashlib.sha256((ORIGINAL / item['path']).read_bytes()).hexdigest() != item['sha256']:
            raise RuntimeError('Original host SHA mismatch; no setup performed.')
    return len(entries)


def prepare_files(token, port):
    """Создаёт только owned fixture-конфиги и наш overlay; исходный движок не изменяется и не копируется в поставку."""
    marker = BASE / 'owner.json'
    if BASE.exists() and (not marker.is_file() or json.loads(marker.read_text()) != OWNER):
        raise RuntimeError('E2E directory is not owned by this fixture.')
    BASE.mkdir(mode=0o700, parents=True, exist_ok=True)
    private(marker, OWNER)
    config = json.loads((ROOT / '.local/sdo/test-config.json').read_text())
    db = config.get('database', {})
    if db.get('host') != '127.0.0.1' or db.get('port') != 13327 or not db.get('name', '').endswith('_test'):
        raise RuntimeError('Only own loopback13327 *_test configuration is allowed.')
    config.update(mode='http', portal={'mode': 'sdo'}, mail={'enabled': False}, max={'enabled': False, 'profileLinkingEnabled': False})
    config['integrations'] = {'onec': {'enabled': True, 'source': 'onec-e2e-source', 'groupProvider': 'onec-e2e-directory',
        'authorProvider': 'onec-e2e-directory', 'provisionPolicy': 'admitted-platform-users', 'token': token, 'allowLoopbackHttp': True}}
    private(BASE / 'runtime.json', config)
    build_overlay()
    options = {'enabled': True, 'projectRoot': str(ROOT), 'documentRoot': str(BASE / 'host'),
        'appConfigFile': str(BASE / 'runtime.json'), 'original': str(ORIGINAL), 'onecService': {'enabled': True},
        'assets': {'style': '/assets/css/portal-events.css', 'script': '/modules/peopleproject-events/public/mount.js'}}
    private(BASE / 'portal-options.json', options)
    private(BASE / 'portal.php', '<?php return peopleproject_e2e_configuration(__DIR__);')
    server = {'enabled': True, 'testMode': True, 'identityAdapter': 'synthetic', 'host': '127.0.0.1', 'port': port,
        'protocol': 'http', 'basePath': '/events/service/onec/v1', 'token': token, 'allowPlainHttpFixture': True,
        'timezoneOffsetMinutes': 660, 'syntheticInstructorExternalId': TEACHER, 'syntheticInstructorName': TEACHER_NAME}
    private(BASE / 'onec-server.json', server)
    (BASE / 'sessions').mkdir(mode=0o700, exist_ok=True)
    return config


def build_overlay():
    """Размещает новые контроллеры/bridge и неизменённый layout в собственном host; исходные файлы read-only."""
    host, source = BASE / 'host', ROOT / 'integrations/portal/svgu'
    if host.exists():
        shutil.rmtree(host)
    shutil.copytree(source / 'application', host / 'application')
    module = host / 'modules/peopleproject-events'
    shutil.copytree(source / 'bridge', module / 'bridge')
    shutil.copytree(source / 'public', module / 'public')
    for name in ['autoload.php', 'bootstrap.php']:
        shutil.copy2(source / name, module / name)
    literal = str(BASE / 'portal.php').replace('\\', '\\\\').replace("'", "\\'")
    private(module / 'config-location.php', "<?php return '" + literal + "';")
    layout = host / 'application/views/layouts'
    layout.mkdir(parents=True, exist_ok=True)
    shutil.copy2(ORIGINAL / 'application/views/layouts/default.php', layout / 'default.php')
    private(host / 'index.php', '<?php // Owned fixture marker; never executed.')


def environment():
    """Даёт только server-selected приватный путь; HTTP не меняет окружение и не выбирает конфиг."""
    return dict(os.environ, POKEMON_CONFIG=str(BASE / 'runtime.json'), POKEMON_ONEC_E2E='synthetic-only', POKEMON_ONEC_E2E_FOLDER=str(BASE))


def php(script, *args):
    """Запускает собственный CLI; при сбое пишет закрытый лог, не выводит секреты или SQL в чат."""
    result = subprocess.run(PHP + [str(ROOT / script), *args], cwd=ROOT, env=environment(), capture_output=True, text=True, timeout=60)
    if result.returncode:
        private(BASE / 'last-error.log', result.stderr + '\n' + result.stdout)
        raise RuntimeError('E2E PHP operation failed; inspect private last-error.log.')
    return result.stdout


def seed():
    """Сбрасывает только явно проверенную *_test БД; server-config delivery выключен, workers не запускаются."""
    php('scripts/migrate.php')
    php('tests/backend-fixture.php', 'prepare')
    php('scripts/onec/e2e_seed.php', 'seed')


def free_port():
    """Выбирает свободный loopback порт собственного PHP; внешняя сеть не проверяется."""
    with socket.socket() as connection:
        connection.bind(('127.0.0.1', 0))
        return connection.getsockname()[1]


def launch(port):
    """Запускает свой PHP в отдельной process group без CLI-токена и ждёт только локальный health."""
    log = open(BASE / 'http.log', 'ab')
    os.chmod(BASE / 'http.log', 0o600)
    command = PHP + ['-d', 'display_errors=0', '-d', 'log_errors=1', '-S', '127.0.0.1:' + str(port),
        '-t', str(BASE / 'host'), str(ROOT / 'scripts/onec/e2e_router.php')]
    process = subprocess.Popen(command, cwd=ROOT, env=environment(), stdin=subprocess.DEVNULL, stdout=log, stderr=log, start_new_session=True)
    log.close()
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
    for _ in range(100):
        if process.poll() is not None:
            raise RuntimeError('Own E2E PHP exited; inspect private http.log.')
        try:
            with opener.open('http://127.0.0.1:' + str(port) + '/__e2e/health', timeout=.3) as response:
                if json.load(response).get('syntheticOnly') is True:
                    return process
        except (OSError, ValueError):
            time.sleep(.05)
    process.terminate()
    raise RuntimeError('Own loopback E2E PHP readiness timeout.')
