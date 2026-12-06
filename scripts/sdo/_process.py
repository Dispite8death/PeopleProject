"""Проверка своего MariaDB-процесса для Linux и macOS; системные службы не используются."""
from pathlib import Path
import os
import subprocess
import sys


def process_exists(pid: int) -> bool:
    """Проверяет существование положительного pid без сигнала остановки; возвращает bool."""
    if pid <= 0:
        return False
    try:
        os.kill(pid, 0)
        return True
    except ProcessLookupError:
        return False
    except PermissionError:
        return True


def owns_database_process(pid: int, datadir: Path, socket_path: str, port: int) -> bool:
    """Проверяет исполняемый файл и точные свои параметры; чужой/исчезнувший процесс даёт False."""
    if pid <= 0:
        return False
    expected = ['--datadir=' + str(datadir), '--socket=' + socket_path, '--port=' + str(port)]
    if sys.platform.startswith('linux'):
        try:
            args = Path(f'/proc/{pid}/cmdline').read_bytes().split(b'\0')
        except FileNotFoundError:
            return False
        return bool(args and Path(os.fsdecode(args[0])).name == 'mariadbd'
                    and all(item.encode() in args for item in expected))
    if sys.platform == 'darwin':
        executable = subprocess.run(['/bin/ps', '-p', str(pid), '-o', 'comm='], capture_output=True, text=True, timeout=5)
        command = subprocess.run(['/bin/ps', '-ww', '-p', str(pid), '-o', 'command='], capture_output=True, text=True, timeout=5)
        if executable.returncode or command.returncode or Path(executable.stdout.strip()).name != 'mariadbd':
            return False
        # BSD ps не возвращает argv[]: проверяем непрерывную цепочку трёх наших флагов.
        # Порядок совпадает с start_database; пробелы в datadir сохраняются как часть цепочки.
        marker = ' '.join(expected)
        return (' ' + marker + ' ') in (' ' + command.stdout.strip() + ' ')
    raise RuntimeError('Локальный SDO runtime поддерживает только Linux/macOS; процесс не остановлен.')
