"""Один процесс на private state: flock Linux либо byte-range lock Windows; не PID/kill."""
import os
from pathlib import Path
from private_files import ensure_private_directory, open_private_new, open_private_read


def _windows_lock(descriptor, release=False):
    """Блокирует байт0 без ожидания; fd удерживается доclose, ОС освобождает lock после crash."""
    import msvcrt
    os.lseek(descriptor,0,os.SEEK_SET)
    msvcrt.locking(descriptor,msvcrt.LK_UNLCK if release else msvcrt.LK_NBLCK,1)


def _posix_lock(descriptor, release=False):
    """fcntl импортируется только в POSIX backend, не блокирует импорт agent на Windows."""
    import fcntl
    fcntl.flock(descriptor,fcntl.LOCK_UN if release else fcntl.LOCK_EX | fcntl.LOCK_NB)


class InstanceLock:
    """Держит проверенный дескриптор; lock берётся раньше Ledger recovery."""
    def __init__(self, directory):
        ensure_private_directory(directory)
        path = Path(directory)/'agent.lock'
        try:
            descriptor = open_private_new(path)
        except FileExistsError:
            descriptor = open_private_read(path,True)
        self.descriptor = descriptor
        self.backend = _windows_lock if os.name == 'nt' else _posix_lock
        try:
            if os.fstat(descriptor).st_size==0:
                os.write(descriptor,b'\0')
                os.fsync(descriptor)
            self.backend(descriptor)
        except OSError:
            os.close(descriptor)
            self.descriptor = None
            raise OSError('agent_already_running') from None

    def close(self):
        """Идемпотентно освобождает только свой lock; чужой процесс/lockfile не удаляется."""
        if self.descriptor is None:
            return
        descriptor,self.descriptor = self.descriptor,None
        try:
            self.backend(descriptor,True)
        finally:
            os.close(descriptor)
