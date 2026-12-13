"""Личный импорт через stdin консоли Windows. Ввод не виден и не попадает в argv или историю shell."""

import base64
import ctypes
from ctypes import wintypes
import sys


def packet():
    """Читает ограниченный base64-пакет короткими строками до точки. Возвращает исходные байты."""
    kernel = ctypes.WinDLL("kernel32", use_last_error=True)
    kernel.GetStdHandle.argtypes = [wintypes.DWORD]
    kernel.GetStdHandle.restype = wintypes.HANDLE
    kernel.GetConsoleMode.argtypes = [wintypes.HANDLE, ctypes.POINTER(wintypes.DWORD)]
    kernel.SetConsoleMode.argtypes = [wintypes.HANDLE, wintypes.DWORD]
    handle = kernel.GetStdHandle(-10)
    mode = wintypes.DWORD()
    if not kernel.GetConsoleMode(handle, ctypes.byref(mode)) or not kernel.SetConsoleMode(handle, mode.value & ~4):
        raise OSError("private_console_input_unavailable")
    try:
        print("ready", flush=True)
        parts = bytearray()
        while len(parts) <= 1400000:
            line = sys.stdin.buffer.readline(1025)
            if not line or len(line) > 1024:
                break
            if line.rstrip() == b".":
                return base64.b64decode(parts, validate=True)
            parts.extend(line.strip())
        raise OSError("invalid_import_packet")
    finally:
        kernel.SetConsoleMode(handle, mode.value)
