#!/usr/bin/env python3
"""Явное переподключение из нового хода Codex; не ищет произвольные сокеты и не запускает desktop."""

import argparse
import json
import os
import stat
import tempfile
from pathlib import Path

from desktop_transport import DesktopError, NativeDesktop


def refresh(output):
    """Только настоящий executor env → readonly list_projects → atomic private JSON0600."""
    output = Path(output)
    if not output.is_absolute():
        raise DesktopError("absolute_context_path_required")
    parent = output.parent
    parent.mkdir(mode=0o700, parents=True, exist_ok=True)
    info = parent.lstat()
    if not stat.S_ISDIR(info.st_mode) or info.st_uid != os.getuid() or stat.S_IMODE(info.st_mode) != 0o700:
        raise DesktopError("unsafe_context_directory")
    if output.exists() or output.is_symlink():
        info = output.lstat()
        if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or stat.S_IMODE(info.st_mode) != 0o600:
            raise DesktopError("unsafe_existing_context")
    native = NativeDesktop.from_environment(allow_mutations=False)
    native.verify()
    native.call("list_projects", {})
    atomic_write(output, native.context)
    return {"refreshed": True, "nativeWriteCalls": 0, "bridgeRestartRequired": True}


def atomic_write(output, context):
    """Меняет только выбранный приватный descriptor; не трогает историю/настройки приложения."""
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
    args = parser.parse_args()
    os.umask(0o077)
    try:
        print(json.dumps(refresh(args.output)))
    except DesktopError as error:
        print(json.dumps({"error": error.code}))
        raise SystemExit(1)
    except Exception:
        print('{"error":"context_refresh_failed"}')
        raise SystemExit(1)


if __name__ == "__main__":
    main()
