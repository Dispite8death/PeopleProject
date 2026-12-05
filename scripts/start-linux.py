#!/usr/bin/env python3
"""Запуск уже настроенной Linux-копии. Ctrl+C останавливает запущенные нами процессы.
Чужой процесс на порту БД не останавливается. Windows: scripts/start.ps1.
"""
from pathlib import Path
import json
import os
import signal
import socket
import subprocess
import sys
import time

root = Path(__file__).resolve().parent.parent
os.chdir(root)
local = root / '.local'
config = root / 'config/local.json'
if not config.exists():
    sys.exit('Нет config/local.json. Настройка описана в docs/backend-start.md.')
settings = json.loads(config.read_text())
db = settings['database']
if db['host'] != '127.0.0.1':
    sys.exit('Этот скрипт запускает только локальную БД 127.0.0.1.')
for folder in ['logs', 'run', 'sessions']:
    (local / folder).mkdir(parents=True, exist_ok=True)
php = ['bash', str(root / 'scripts/php.sh')]
children = []
logs = []

def stop(*_):
    for process in reversed(children):
        if process.poll() is None:
            process.terminate()
            try:
                process.wait(timeout=10)
            except subprocess.TimeoutExpired:
                print('Процесс ещё останавливается; проверьте .local/logs.', file=sys.stderr)
    for log in logs:
        log.close()

try:
    # Успешное соединение означает, что настроенная БД уже запущена.
    check = subprocess.run(php + ['scripts/check-db.php'], capture_output=True)
    if check.returncode:
        with socket.socket() as probe:
            if probe.connect_ex((db['host'], db['port'])) == 0:
                sys.exit('Порт БД занят, но подключиться с настройками проекта нельзя. Процесс не изменён.')
        runtime = local / 'runtime/linux/usr'
        binary = runtime / 'sbin/mariadbd'
        data = local / 'data/mariadb'
        if not binary.exists() or not (data / 'mysql').exists():
            sys.exit('Локальная MariaDB не подготовлена. См. docs/backend-start.md; существующие данные не изменены.')
        log = open(local / 'logs/mariadb-linux.log', 'ab'); logs.append(log)
        import hashlib
        socket_name = '/tmp/pokemon-' + hashlib.sha256(str(root).encode()).hexdigest()[:12] + '.sock'
        command = [str(binary), '--no-defaults', f'--basedir={runtime}', f'--datadir={data}', f'--lc-messages-dir={runtime}/share/mysql', '--bind-address=127.0.0.1', f"--port={db['port']}", f'--socket={socket_name}', f'--pid-file={local}/run/mariadb-linux.pid', '--innodb-buffer-pool-size=64M', '--skip-name-resolve']
        children.append(subprocess.Popen(command, stdout=log, stderr=log))
        for _ in range(100):
            if subprocess.run(php + ['scripts/check-db.php'], capture_output=True).returncode == 0:
                break
            if children[-1].poll() is not None:
                raise RuntimeError('MariaDB завершилась: см. .local/logs/mariadb-linux.log')
            time.sleep(.1)
        else:
            raise RuntimeError('MariaDB не стала доступна.')
    port = int(os.environ.get('POKEMON_HTTP_PORT', '18080'))
    server = subprocess.Popen(php + ['-S', f'127.0.0.1:{port}', '-t', 'public', 'scripts/serve.php'])
    children.append(server)
    print(f'ПОКЕМОН: http://127.0.0.1:{port} — остановка Ctrl+C', flush=True)
    server.wait()
except KeyboardInterrupt:
    pass
finally:
    stop()
