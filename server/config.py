"""Отдельная конфигурация личного сервиса; университетские конфиги не читаются."""
from dataclasses import dataclass
from pathlib import Path
import os


@dataclass(frozen=True)
class Config:
    state: Path
    web: Path
    origin: str
    secure: bool = True
    max_upload: int = 20 * 1024 * 1024
    storage_limit: int = 2 * 1024 * 1024 * 1024
    session_seconds: int = 8 * 3600

    @classmethod
    def environment(cls):
        origin = os.environ.get('CR_ORIGIN', 'https://codex.delodrug.ru').rstrip('/')
        secure = origin.startswith('https://')
        if not secure and origin not in {'http://127.0.0.1:18765', 'http://localhost:18765'}:
            raise ValueError('HTTPS origin required')
        return cls(Path(os.environ.get('CR_STATE', '/var/lib/codex-remote')),
                   Path(__file__).resolve().parents[1] / 'web', origin, secure)

