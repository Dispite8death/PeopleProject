"""Явное подключение выбора модели из основного Windows-чата. Пробные сообщения не отправляет."""

import argparse
import json
import os
import subprocess
from uuid import UUID

import manage
from desktop_transport import DesktopError
from private_files import atomic_private_json
from refresh_context import validate_destination
from windows_models import ModelDesktop, catalog, checked_layout, descriptor


def connect(config, save):
    """Проверяет текущий реальный процесс Desktop, версию и список моделей до записи локальной привязки."""
    files = checked_layout(config)
    caller = os.environ.get("CODEX_THREAD_ID")
    if not caller or str(UUID(caller)) != caller or os.environ.get("CODEX_APP_TOOLS_TOKEN"):
        raise DesktopError("missing_executor_context")
    layout = {"appRoot": config["windowsAppRoot"], **files}
    client = ModelDesktop.from_environment(layout=layout)
    if any(client.context[k] != v for k, v in files.items()):
        raise DesktopError("desktop_bootstrap_layout_or_peer_invalid")
    models = catalog(client)
    if not models or not isinstance(client.call("list_projects", {}).get("projects"), list):
        raise DesktopError("model_connection_unavailable")
    if save:
        path = descriptor(config)
        validate_destination(path.parent, path)
        atomic_private_json(path, client.context)
    return {"connected": True, "models": len(models), "savedLocally": save, "nativeWriteCalls": 0}


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--connect", action="store_true", help="Сохранить привязку к этому процессу Desktop")
    args = parser.parse_args()
    try:
        print(json.dumps(connect(manage.load(manage.config_path()), args.connect)))
    except (OSError, ValueError, KeyError, TypeError, AttributeError, DesktopError, subprocess.TimeoutExpired) as error:
        raise SystemExit(error.code if isinstance(error, DesktopError) else "model_connection_unavailable") from None
