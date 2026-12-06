#!/usr/bin/env python3
"""Запускает только локальный SDO-сайт и его отдельную MariaDB.

Настройка: python3 scripts/sdo/setup.py. Остановка сайта — Ctrl+C.
Чужие процессы, main-БД 13307, старый сайт 18080 и VPS не изменяются.
"""
import os
import socket
import subprocess
import sys

from _runtime import BASE, CONFIG, ROOT, load_state, local_config, start_database, stop_database


def http_port() -> int:
    """Читает POKEMON_SDO_HTTP_PORT либо 18085; возвращает непривилегированный проверенный порт."""
    value = os.environ.get('POKEMON_SDO_HTTP_PORT', '18085')
    try:
        port = int(value)
    except ValueError as error:
        raise RuntimeError('POKEMON_SDO_HTTP_PORT должен быть числом.') from error
    if port < 1024 or port > 65535 or port in (13327, 13307, 18080):
        raise RuntimeError('Выберите незанятый HTTP-порт 1024..65535, отличный от main-портов и SDO MariaDB.')
    with socket.socket() as probe:
        if probe.connect_ex(('127.0.0.1', port)) == 0:
            raise RuntimeError('HTTP-порт уже занят; чужой процесс не остановлен.')
    return port


def main() -> None:
    """Проверяет свою конфигурацию, запускает сайт; останавливает только процессы, запущенные этим вызовом."""
    load_state()
    if not CONFIG.is_file():
        raise RuntimeError('Нет .local/sdo/config.php. Сначала выполните setup.py.')
    local_config()
    port = http_port()
    started_database = start_database()
    server = None
    try:
        env = dict(os.environ, POKEMON_CONFIG=str(CONFIG))
        args = ['bash', str(ROOT / 'scripts/php.sh'), '-S', f'127.0.0.1:{port}', '-t', 'public', 'scripts/serve.php']
        server = subprocess.Popen(args, cwd=ROOT, env=env)
        print(f'SDO: http://127.0.0.1:{port}/ — остановка Ctrl+C.', flush=True)
        print('Локальный вход: .local/sdo/admin-access.json (0600). Секреты не выводятся.', flush=True)
        server.wait()
        if server.returncode:
            raise RuntimeError('Локальный PHP-сервер завершился с ошибкой.')
    except KeyboardInterrupt:
        pass
    finally:
        if server is not None and server.poll() is None:
            server.terminate()
            server.wait(timeout=10)
        if started_database:
            stop_database()


if __name__ == '__main__':
    try:
        main()
    except (RuntimeError, OSError, ValueError) as error:
        print(str(error), file=sys.stderr)
        raise SystemExit(1)
