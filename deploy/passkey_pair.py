"""Локальное разрешение на первую привязку. Не печатает код при перенаправлении вывода."""
import hashlib
import secrets
import shlex
import subprocess
import sys

REMOTE = """
import sqlite3,sys,time
with sqlite3.connect('file:/var/lib/codex-remote/service.sqlite3?mode=rw',uri=True) as db:
    db.execute('BEGIN IMMEDIATE')
    if db.execute('SELECT 1 FROM passkeys').fetchone():
        sys.exit('Passkey already registered')
    db.execute('INSERT OR REPLACE INTO pairing VALUES(1,?,?)',(sys.stdin.read(),time.time()+600))
"""


def main():
    """Передаёт хеш по доверенному SSH и показывает код только в локальном терминале."""
    if not sys.stdout.isatty():
        sys.exit('Interactive console required')
    code = secrets.token_hex(10).upper()
    subprocess.run(['ssh', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes',
                    '-o', 'ConnectTimeout=18', 'root@89.125.117.87',
                    'runuser -u codexremote -- python3 -c ' + shlex.quote(REMOTE)],
                   input=hashlib.sha256(code.encode()).hexdigest().encode(), check=True, timeout=45)
    print('Код первой привязки на 10 минут для https://codex.delodrug.ru/')
    print(code)
    print('Введите его после пароля и кода аутентификатора. Никому не сообщайте код.')


if __name__ == '__main__':
    main()
