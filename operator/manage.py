#!/usr/bin/env python3
"""Ручные запуск/остановка/диагностика моста на Windows и Linux; без управления Codex/VPN."""

import argparse
import json
import os
from pathlib import Path
import subprocess
import sys
import time
import uuid

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE.parent / 'host'))
from control_runtime import directory, read_control, request_stop, status
from desktop_transport import DesktopError, NativeDesktop
from local_config import config_path, load, prepare, setup
from private_files import atomic_private_json, ensure_private_directory, open_private_new
from relay_client import RelayClient, RelayError, private_json


def doctor(config):
    """Только проверка настроек и native list_projects; никаких model prompts или poll очереди."""
    if sys.platform == 'win32' and config.get('windowsBackend') == 'web-panel':
        from windows_panel import WindowsPanel
        backend = WindowsPanel(config)
        caps = backend.panel_capabilities()
        check_relay(config)
        return {'windowsBackend': 'web-panel', 'relayHttpsConnected': True, 'capabilities': caps,
                'projectCount': len(backend.workspaces.projects()), 'liveMessageTransport': backend.send_enabled,
                'codexInput': 'shared-server' if backend.proxy else 'native-queue' if backend.use_queue else 'off',
                'desktopEventsObserved': bool(backend.events.updates('codex'))}
    if sys.platform == 'win32':
        try:
            Path(config['contextFile']).lstat()
        except FileNotFoundError:
            raise OSError('desktop_bootstrap_required') from None
    native = NativeDesktop(private_json(config['contextFile']), allow_mutations=False)
    native.verify()
    value = native.call('list_projects', {})
    check_relay(config)
    extra = {}
    if sys.platform == "linux" and native.version == NativeDesktop.LINUX_VERSION:
        from linux_panel import Choices
        from linux_proxy import LinuxProxy
        shared = config.get("sharedDesktopProxy", True) is True and LinuxProxy(native).check()
        extra = {"desktopCli": native.version, "sharedServerVerified": shared,
                 "availableModels": len(Choices(native).read()), "codexInput": "off"}
        if config.get("allowWrites") is True:
            extra["codexInput"] = "shared-or-desktop" if shared else "desktop"
    return {**extra, 'desktopConnected': True, 'relayHttpsConnected': True, 'nativeWriteCalls': 0,
            'projectCount': len(value.get('projects', [])),
            'allowWrites': config.get('allowWrites') is True}


def check_relay(config):
    """Проверяет только публичный HTTPS endpoint панели, без входа от имени владельца."""
    client = RelayClient(config)
    request = __import__('urllib.request', fromlist=['Request']).Request(
        client.origin + '/api/session', headers={'Accept': 'application/json'})
    with client.opener.open(request, timeout=15) as response:
        session = json.loads(response.read(4096))
    if session != {'authenticated': False}:
        raise OSError('unexpected_relay_probe')


def start(path, config):
    """Запускает наш runner под текущим пользователем. Повторный экземпляр запрещает Agent lock."""
    if status(config)['running']:
        return {'started': False, 'alreadyRunning': True}
    doctor(config)
    run_id = uuid.uuid4().hex
    logs = directory(config) / 'logs'
    ensure_private_directory(logs)
    descriptor = open_private_new(logs / ('run-' + run_id + '.log'))
    kwargs = {'stdin': subprocess.DEVNULL, 'close_fds': True, 'cwd': str(HERE.parent)}
    if os.name == 'nt':
        kwargs['creationflags'] = subprocess.DETACHED_PROCESS | subprocess.CREATE_NEW_PROCESS_GROUP
    else:
        kwargs['start_new_session'] = True
    command = [sys.executable, str(HERE / 'runner.py'), '--config', str(path), '--run-id', run_id]
    with os.fdopen(descriptor, 'wb') as log:
        process = subprocess.Popen(command, stdout=log, stderr=log, **kwargs)
    deadline = time.monotonic() + 6
    while time.monotonic() < deadline:
        if process.poll() is not None:
            raise OSError('operator_start_failed')
        control = read_control(config)
        if control and control.get('runId') == run_id:
            return {'started': True, 'pid': control.get('pid'), 'nativeWriteCalls': 0}
        time.sleep(.2)
    return {'started': False, 'state': 'starting', 'pid': process.pid,
            'message': 'Процесс запущен; проверьте состояние через несколько секунд.'}


def bootstrap(path, config, args):
    """Только настоящий основной executor Codex; caller/pipe не берёт из пользовательских флагов."""
    from refresh_context import refresh
    keys = ('app_root', 'cli_path', 'plugin_path', 'app_path', 'app_asar_path')
    names = ('appRoot', 'cliPath', 'pluginPath', 'appPath', 'appAsarPath')
    layout = {name: getattr(args, key) for key, name in zip(keys, names) if getattr(args, key)}
    if sys.platform == 'win32':
        from desktop_paths import resolve_layout
        from windows_package import require_cli_version
        public_files = resolve_layout(layout or None)
        require_cli_version(public_files['cliPath'], NativeDesktop.VERSION)
    result = refresh(config['contextFile'], layout=layout or None)
    result['configFile'] = str(path)
    return result


def parser():
    """Не принимает пароли/token/pipe/thread ID из аргументов или удалённых запросов."""
    result = argparse.ArgumentParser(description=__doc__)
    commands = result.add_subparsers(dest='command', required=True)
    for name in ('prepare', 'setup', 'start', 'stop', 'status', 'doctor', 'bootstrap', 'enable-writes'):
        command = commands.add_parser(name)
        command.add_argument('--config', help='Абсолютный путь к закрытому host-agent.private.json')
        command.add_argument('--json', action='store_true', help='Машинный отчёт без секретных значений')
        if sys.platform == 'win32' and name == 'doctor':
            command.add_argument('--app-server-cli', help='Проверить общий сервер через установленный codex.exe')
        if name == 'setup':
            command.add_argument('--import-config', required=True)
            command.add_argument('--projects', required=True)
            command.add_argument('--allow-writes', action='store_true')
        if name == 'bootstrap':
            for key in ('app-root', 'cli-path', 'plugin-path', 'app-path', 'app-asar-path'):
                command.add_argument('--' + key)
        if name == 'enable-writes':
            command.add_argument('--confirm-human-input', required=True, action='store_true')
    return result


def dispatch(args):
    """Разделяет локальную установку, чтение, запуск и явное разрешение ввода владельца."""
    if sys.platform == 'win32' and args.command == 'doctor' and args.app_server_cli:
        from app_server_check import check_proxy
        return check_proxy(args.app_server_cli)
    path = config_path(args.config)
    if args.command == 'prepare':
        return prepare(path)
    if args.command == 'setup':
        return setup(path, args.import_config, args.projects, args.allow_writes)
    config = load(path)
    if args.command == 'status':
        return status(config)
    if args.command == 'stop':
        return request_stop(config)
    if args.command == 'doctor':
        return doctor(config)
    if args.command == 'bootstrap':
        return bootstrap(path, config, args)
    if args.command == 'enable-writes':
        if (config.get('windowsBackend') == 'web-panel' and config.get('sharedDesktopProxy') is not True
                and config.get('nativeCodexQueue') is not True):
            raise OSError('windows_live_operation_unavailable')
        result = doctor(config)
        atomic_private_json(path, {**config, 'allowWrites': True})
        return {**result, 'allowWrites': True, 'bridgeRestartRequired': True}
    return start(path, config)


def report(command, value, raw=False):
    """Показывает только состояние и операторские пути, не конфиги целиком."""
    if raw:
        print(json.dumps(value, ensure_ascii=False))
        return
    labels = {'start': 'Запуск моста', 'stop': 'Остановка моста', 'status': 'Состояние моста',
              'doctor': 'Проверка подключения', 'setup': 'Подготовка настройки',
              'prepare': 'Закрытая папка настройки', 'bootstrap': 'Подключение к Codex',
              'enable-writes': 'Разрешение отправки'}
    print(labels[command])
    print(json.dumps(value, ensure_ascii=False, indent=2))


def main():
    args = parser().parse_args()
    report(args.command, dispatch(args), args.json)


if __name__ == '__main__':
    try:
        main()
    except (DesktopError, RelayError, OSError) as failure:
        import re
        code = getattr(failure, 'code', str(failure))
        code = code if re.fullmatch(r'[a-z0-9_]{1,80}', code) else 'operator_check_failed'
        print('Не удалось выполнить действие: ' + code)
        print('Проверьте инструкцию и запустите Doctor. Не меняйте caller ID или защитные проверки.')
        raise SystemExit(1)
    except Exception:
        print('Не удалось выполнить действие: operator_check_failed')
        raise SystemExit(1)
