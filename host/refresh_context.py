#!/usr/bin/env python3
"""Явное переподключение из нового хода Codex; не ищет произвольные сокеты и не запускает desktop."""

import argparse
import json
import os
import stat
import tempfile
from pathlib import Path

from desktop_transport import DesktopError, NativeDesktop


def refresh(output, layout=None):
    """Только настоящий executor env → readonly list_projects → atomic private JSON0600."""
    output = Path(output)
    if not output.is_absolute():
        raise DesktopError("absolute_context_path_required")
    parent = output.parent
    validate_destination(parent, output)
    native = (NativeDesktop.from_environment(allow_mutations=False, layout=layout)
              if layout else NativeDesktop.from_environment(allow_mutations=False))
    native.verify()
    native.call("list_projects", {})
    atomic_write(output, native.context)
    return {"refreshed": True, "nativeWriteCalls": 0, "bridgeRestartRequired": True}


def validate_destination(parent, output):
    """POSIX проверяет UID/mode, Windows — настоящий owner/DACL и отсутствие reparse points."""
    if os.name == 'nt':
        from private_files import assert_private, ensure_private_directory
        try:
            if parent.exists():
                assert_private(parent, is_directory=True)
            else:
                ensure_private_directory(parent)
        except OSError:
            raise DesktopError('unsafe_context_directory') from None
        if output.exists() or output.is_symlink():
            try:
                assert_private(output)
            except OSError:
                raise DesktopError('unsafe_existing_context') from None
        return
    parent.mkdir(mode=0o700, parents=True, exist_ok=True)
    info = parent.lstat()
    if not stat.S_ISDIR(info.st_mode) or info.st_uid != os.getuid() or stat.S_IMODE(info.st_mode) != 0o700:
        raise DesktopError('unsafe_context_directory')
    if output.exists() or output.is_symlink():
        info = output.lstat()
        if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or stat.S_IMODE(info.st_mode) != 0o600:
            raise DesktopError('unsafe_existing_context')


def atomic_write(output, context):
    """Меняет только выбранный приватный descriptor; не трогает историю/настройки приложения."""
    if os.name == 'nt':
        from private_files import atomic_private_json
        atomic_private_json(output, context)
        return
    descriptor, temporary = tempfile.mkstemp(prefix=".context-", dir=output.parent)
    temporary = Path(temporary)
    try:
        os.fchmod(descriptor, 0o600)
        with os.fdopen(descriptor, "w") as stream:
            json.dump(context, stream, ensure_ascii=False, indent=2)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(temporary, output)
        directory = os.open(output.parent, os.O_RDONLY | os.O_DIRECTORY)
        try:
            os.fsync(directory)
        finally:
            os.close(directory)
    finally:
        temporary.unlink(missing_ok=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--output", required=True, help="Absolute private descriptor path; parent directory0700")
    for name in ('app-root', 'cli-path', 'plugin-path', 'app-path', 'app-asar-path'):
        parser.add_argument('--' + name)
    args = parser.parse_args()
    os.umask(0o077)
    try:
        names = {'app_root': 'appRoot', 'cli_path': 'cliPath', 'plugin_path': 'pluginPath',
                 'app_path': 'appPath', 'app_asar_path': 'appAsarPath'}
        layout = {name: getattr(args, key) for key, name in names.items() if getattr(args, key)}
        print(json.dumps(refresh(args.output, layout=layout or None)))
    except DesktopError as error:
        print(json.dumps({"error": error.code}))
        raise SystemExit(1)
    except Exception:
        print('{"error":"context_refresh_failed"}')
        raise SystemExit(1)


if __name__ == "__main__":
    main()
