"""Находит один установленный комплект MariaDB; не устанавливает пакеты и не запускает службы.

POKEMON_MARIADB_PREFIX — необязательный корень установки (не каталог данных).
Поддержаны bundled Linux и типовые Homebrew prefixes Apple Silicon/Intel.
Каждый процесс SDO всё равно получает собственные datadir/socket/порт и --no-defaults.
"""
from dataclasses import dataclass
from functools import lru_cache
from pathlib import Path
import os
import shutil
import subprocess
import sys


@dataclass(frozen=True)
class MariaDBPrograms:
    """Неизменяемые пути одного комплекта: prefix/client/server/installer/messages; секретов нет."""
    prefix: Path
    client: Path
    server: Path
    installer: Path
    messages: Path


def executable(prefix: Path, candidates: tuple[str, ...]) -> Path | None:
    """Ищет исполняемый файл относительно prefix; возвращает путь либо None без запуска файла."""
    for relative in candidates:
        candidate = prefix / relative
        if candidate.is_file() and os.access(candidate, os.X_OK):
            return candidate
    return None


def programs_at(prefix: Path) -> MariaDBPrograms | None:
    """Проверяет полный комплект в prefix; возвращает пути либо None, системные файлы не меняет."""
    prefix = prefix.expanduser().resolve()
    client = executable(prefix, ('bin/mariadb',))
    server = executable(prefix, ('sbin/mariadbd', 'bin/mariadbd', 'libexec/mariadbd'))
    installer = executable(prefix, ('bin/mariadb-install-db', 'scripts/mariadb-install-db'))
    messages = next((prefix / name for name in ('share/mysql', 'share/mariadb') if (prefix / name).is_dir()), None)
    if not all((client, server, installer, messages)):
        return None
    # Не смешиваем клиент и сервер из разных keg/установок через внешние symlink.
    if any(not item.resolve().is_relative_to(prefix) for item in (client, server, installer)):
        return None
    return MariaDBPrograms(prefix, client, server, installer, messages)


def candidate_prefixes(project: Path) -> list[Path]:
    """Возвращает кандидатов: bundled только Linux, затем PATH и типовые Homebrew opt-каталоги."""
    result = []
    if sys.platform.startswith('linux'):
        result.append(project / '.local/runtime/linux/usr')
    for name in ('mariadbd', 'mariadb', 'mariadb-install-db'):
        found = shutil.which(name)
        if found:
            result.append(Path(found).resolve().parent.parent)
    if sys.platform == 'darwin':
        for base in ('/opt/homebrew/opt', '/usr/local/opt'):
            result += [Path(base) / name for name in ('mariadb@11.4', 'mariadb@11.8', 'mariadb@10.11', 'mariadb')]
    return list(dict.fromkeys(result))


@lru_cache(maxsize=1)
def resolve_programs(project: Path) -> MariaDBPrograms:
    """Находит MariaDB без сети; явный неверный prefix вызывает ошибку вместо скрытого отката."""
    explicit = os.environ.get('POKEMON_MARIADB_PREFIX')
    prefixes = [Path(explicit)] if explicit else candidate_prefixes(project)
    for prefix in prefixes:
        programs = programs_at(prefix)
        if programs:
            return programs
    raise RuntimeError('Не найден полный комплект MariaDB. Укажите POKEMON_MARIADB_PREFIX '
                       '(например /opt/homebrew/opt/mariadb@11.4 на Mac). '
                       'Нужны mariadb, mariadbd, mariadb-install-db и share/mysql. '
                       'Установка пакетов и системная БД автоматически не используются.')


def runtime_environment(programs: MariaDBPrograms) -> dict:
    """Возвращает копию env; локальные Linux-библиотеки добавляет только для bundled комплекта."""
    env = dict(os.environ)
    library = programs.prefix / 'lib/x86_64-linux-gnu'
    if sys.platform.startswith('linux') and library.is_dir():
        env['LD_LIBRARY_PATH'] = str(library) + (':' + env['LD_LIBRARY_PATH'] if env.get('LD_LIBRARY_PATH') else '')
    return env


def verify_programs(programs: MariaDBPrograms) -> None:
    """Проверяет бренд сервера через --version без запуска БД; иной бинарник вызывает ошибку."""
    result = subprocess.run([str(programs.server), '--no-defaults', '--version'], capture_output=True,
                            text=True, env=runtime_environment(programs), timeout=10)
    if result.returncode or 'mariadb' not in (result.stdout + result.stderr).lower():
        raise RuntimeError('Выбранный mariadbd не прошёл проверку MariaDB --version; БД не изменена.')
