"""QR первоначальной TOTP-настройки строится локально; секрет не отправляется сторонним сервисам."""
from pathlib import Path
import subprocess


def render_qr(uri):
    binary = Path('/usr/bin/qrencode')
    if not binary.is_file() or binary.stat().st_uid != 0:
        return None
    try:
        result = subprocess.run([str(binary),'-t','SVG','-o','-'],input=uri.encode(),
                                stdout=subprocess.PIPE,stderr=subprocess.DEVNULL,timeout=3,check=True)
        svg = result.stdout.decode()
        return svg if len(svg)<100000 and '<svg' in svg else None
    except (OSError,UnicodeError,subprocess.SubprocessError):
        return None

