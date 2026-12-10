"""Локальная настройка переносимого моста; секреты остаются вне репозитория."""

import os
from pathlib import Path

from private_files import assert_private, atomic_private_json, ensure_private_directory
from relay_client import RelayClient, private_json


def default_config():
    """Windows: LocalAppData; Linux: XDG config. Не поддерживает другие ОС."""
    if os.name == 'nt':
        base = os.environ.get('LOCALAPPDATA')
        if not base:
            raise OSError('local_app_data_missing')
        return Path(base) / 'CodexRemote' / 'host-agent.private.json'
    if os.name != 'posix' or not __import__('sys').platform.startswith('linux'):
        raise OSError('unsupported_operator_platform')
    base = Path(os.environ.get('XDG_CONFIG_HOME', str(Path.home() / '.config')))
    return base / 'codex-remote' / 'host-agent.private.json'


def config_path(value=None):
    """Разрешает только абсолютный локальный путь, не путь из удалённого запроса."""
    path = Path(value) if value else default_config()
    if not path.is_absolute():
        raise OSError('absolute_config_path_required')
    return path


def prepare(path):
    """Создаёт закрытую папку ДО импорта секретного файла; учётки/службы не меняет."""
    ensure_private_directory(path.parent)
    return {'privateDirectory': str(path.parent), 'configExists': path.exists()}


def load(path):
    """Проверяет закрытый JSON и сетевую конфигурацию без сетевого запроса."""
    value = private_json(path)
    RelayClient(value)
    for key in ('contextFile', 'stateDirectory', 'baseDirectory'):
        if not isinstance(value.get(key), str) or not Path(value[key]).is_absolute():
            raise OSError('absolute_local_paths_required')
    return value


def setup(path, source, projects, allow_writes=False):
    """Импортирует отдельный host token без перезаписи существующей настройки.

    source — закрытый файл от VPS, projects — существующая реальная папка проектов.
    Создаёт только свои закрытые папки/JSON, не меняет настройки Codex и Git.
    """
    prepare(path)
    if path.exists() or path.is_symlink():
        raise OSError('config_already_exists')
    source = Path(source)
    if not source.is_absolute():
        raise OSError('absolute_import_path_required')
    incoming = private_json(source)
    RelayClient(incoming)
    base = Path(projects)
    if (not base.is_absolute() or not base.is_dir() or base.is_symlink()
            or getattr(base, 'is_junction', lambda: False)()):
        raise OSError('real_project_directory_required')
    name = incoming.get('hostName', 'Мой компьютер')
    if not isinstance(name, str) or not 0 < len(name) <= 100:
        raise OSError('invalid_host_name')
    state = path.parent / 'state'
    ensure_private_directory(state)
    value = {key: incoming[key] for key in ('relayOrigin', 'hostId', 'token')}
    value.update(hostName=name, testMode=False, allowWrites=allow_writes,
                 allowProjectRegistration=False, contextFile=str(path.parent / 'desktop-context.private.json'),
                 stateDirectory=str(state), baseDirectory=str(base.resolve()))
    RelayClient(value)
    atomic_private_json(path, value)
    assert_private(path)
    return {'configured': True, 'configFile': str(path), 'allowWrites': allow_writes,
            'initialDesktopBootstrapRequired': True}
