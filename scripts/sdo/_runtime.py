"""Общие процессы локального SDO. Работает только со своим datadir/портом/socket."""
from pathlib import Path
import hashlib
import json
import os
import signal
import socket
import subprocess
import time

from _mariadb import resolve_programs, runtime_environment
from _process import owns_database_process, process_exists

ROOT = Path(__file__).resolve().parents[2]
BASE = ROOT / '.local/sdo'
DATA = BASE / 'data'
STATE = BASE / 'state.json'
CONFIG = BASE / 'config.php'
ROOT_CLIENT = BASE / 'root-client.cnf'
PID = BASE / 'run/mariadb.pid'
SOCKET = '/tmp/peopleproject-sdo-' + hashlib.sha256(str(ROOT).encode()).hexdigest()[:12] + '.sock'
PORT = 13327


def private_write(path: Path, content: str) -> None:
    """Записывает закрытый файл; path — свой путь, content — секретные данные; выход void."""
    path.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
    temporary = path.with_name(path.name + '.tmp')
    descriptor = os.open(temporary, os.O_CREAT | os.O_TRUNC | os.O_WRONLY, 0o600)
    with os.fdopen(descriptor, 'w') as output:
        output.write(content)
    os.chmod(temporary, 0o600)
    os.replace(temporary, path)
    os.chmod(path, 0o600)


def environment() -> dict:
    """Возвращает окружение выбранной MariaDB; macOS не получает Linux LD_LIBRARY_PATH."""
    return runtime_environment(resolve_programs(ROOT))


def command(args: list, *, input_text=None, check=True, timeout=60, env=None) -> subprocess.CompletedProcess:
    """Выполняет args без shell; вход/stdout приватны, при ошибке пишет закрытый лог и безопасную метку."""
    result = subprocess.run(args, cwd=ROOT, input=input_text, capture_output=True, text=True, timeout=timeout, env=env or environment())
    if check and result.returncode:
        private_write(BASE / 'logs/last-error.log', result.stderr + '\n' + result.stdout)
        raise RuntimeError('Операция не выполнена. Диагностика: .local/sdo/logs/last-error.log; секреты в чат не копировать.')
    return result


def sql(query: str, *, bootstrap=False, check=True) -> subprocess.CompletedProcess:
    """Выполняет query через свой Unix socket; bootstrap допускает начальный вход без пароля только при provisioning."""
    args = [str(resolve_programs(ROOT).client)]
    if bootstrap:
        args += ['--no-defaults', '--user=root', '--protocol=socket', '--socket=' + SOCKET]
    else:
        args += ['--defaults-file=' + str(ROOT_CLIENT)]
    args += ['--connect-timeout=2', '--batch', '--raw', '--skip-column-names', '--default-character-set=utf8mb4']
    return command(args, input_text=query, check=check, timeout=20)


def load_state() -> dict:
    """Читает приватный manifest существующей установки; возвращает state либо требует setup."""
    if not STATE.is_file() or STATE.is_symlink():
        raise RuntimeError('Сначала выполните python3 scripts/sdo/setup.py.')
    state = json.loads(STATE.read_text())
    if state.get('port') != PORT or state.get('socket') != SOCKET or state.get('datadir') != str(DATA):
        raise RuntimeError('Manifest относится к другой установке; данные не изменены.')
    return state


def owns_pid() -> int | None:
    """Возвращает PID только своего mariadbd; чужие процессы и занятые порты не присваиваются."""
    if not PID.is_file():
        return None
    pid = int(PID.read_text().strip())
    if not process_exists(pid):
        return None
    if not owns_database_process(pid, DATA, SOCKET, PORT):
        raise RuntimeError('PID не принадлежит этой БД; процесс не остановлен.')
    return pid


def verify_database() -> bool:
    """Подтверждает свой datadir/socket/порт через root socket; возвращает false, если БД не доступна."""
    if not ROOT_CLIENT.is_file():
        return False
    result = sql('SELECT @@datadir, @@socket, @@port;', check=False)
    if result.returncode:
        return False
    values = result.stdout.strip().split('\t')
    if len(values) != 3 or Path(values[0]).resolve() != DATA.resolve() or values[1] != SOCKET or int(values[2]) != PORT:
        raise RuntimeError('Ответила другая MariaDB; работа остановлена без изменений.')
    return True


def start_database(*, bootstrap=False) -> bool:
    """Запускает только свою БД; возвращает true при новом старте, false если она уже работает."""
    if not bootstrap and verify_database():
        return False
    if owns_pid() is not None:
        raise RuntimeError('Своя БД запущена, но не прошла проверку доступа; пароль не сбрасывается.')
    with socket.socket() as probe:
        if probe.connect_ex(('127.0.0.1', PORT)) == 0:
            raise RuntimeError('Порт 13327 занят чужим процессом; он не изменён.')
    programs = resolve_programs(ROOT)
    args = [str(programs.server), '--no-defaults', '--basedir=' + str(programs.prefix),
            '--datadir=' + str(DATA), '--socket=' + SOCKET, '--port=' + str(PORT),
            '--bind-address=127.0.0.1', '--pid-file=' + str(PID),
            '--lc-messages-dir=' + str(programs.messages), '--innodb-buffer-pool-size=64M',
            '--skip-name-resolve', '--skip-log-bin']
    if bootstrap:
        args.append('--skip-networking')
    log = open(BASE / 'logs/mariadb.log', 'ab')
    process = subprocess.Popen(args, cwd=ROOT, stdin=subprocess.DEVNULL, stdout=log, stderr=log, env=environment(), start_new_session=True)
    log.close()
    for _ in range(150):
        if process.poll() is not None:
            raise RuntimeError('Локальная MariaDB завершилась; см. .local/sdo/logs/mariadb.log.')
        ready = (sql('SELECT 1;', bootstrap=True, check=False).returncode == 0 or sql('SELECT 1;', check=False).returncode == 0) if bootstrap else verify_database()
        if ready:
            return True
        time.sleep(.1)
    stop_database()
    raise RuntimeError('Тайм-аут запуска своей MariaDB.')


def stop_database() -> None:
    """Останавливает только проверенный PID своего datadir; выход void, main/VPS не затрагивает."""
    pid = owns_pid()
    if pid is None:
        return
    os.kill(pid, signal.SIGTERM)
    for _ in range(100):
        if not process_exists(pid) or not PID.exists():
            return
        time.sleep(.1)
    raise RuntimeError('Своя БД ещё останавливается; принудительное убийство не выполнялось.')


def php(args: list, *, config=CONFIG, input_text=None, check=True) -> subprocess.CompletedProcess:
    """Запускает PHP 8.5 с явным config; аргументы не содержат паролей, секреты идут через stdin/файл."""
    env = dict(os.environ, POKEMON_CONFIG=str(config))
    return command(['bash', str(ROOT / 'scripts/php.sh')] + args, input_text=input_text, check=check, timeout=90, env=env)


def local_config() -> dict:
    """Читает свой PHP-конфиг и подтверждает отдельную SDO-БД; возвращает приватный массив без вывода."""
    code = "require 'app/bootstrap.php';echo json_encode(app_config(),JSON_THROW_ON_ERROR);"
    config = json.loads(php(['-r', code]).stdout)
    db = config.get('database', {})
    expected = {'host': '127.0.0.1', 'port': PORT, 'name': 'peopleproject_sdo', 'user': 'peopleproject_sdo'}
    if any(db.get(key) != value for key, value in expected.items()):
        raise RuntimeError('Скрипт SDO работает только со своей БД 127.0.0.1:13327/peopleproject_sdo; другой конфиг не изменён.')
    return config
