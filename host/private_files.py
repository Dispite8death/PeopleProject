"""Приватные файлы Windows/Linux: POSIX UID/mode либо Windows owner/DACL/reparse checks."""
import json
import os
from pathlib import Path
import re
import stat
import uuid


def _windows():
    import windows_security
    return windows_security


def _check_posix(info, directory=False):
    """Проверяет тип, UID и ровно0700/0600; отсутствие UID на Windows не имитируется."""
    valid_type = stat.S_ISDIR(info.st_mode) if directory else stat.S_ISREG(info.st_mode)
    if not valid_type or info.st_uid != os.getuid():
        raise OSError('unsafe_private_file')
    if stat.S_IMODE(info.st_mode) != (0o700 if directory else 0o600):
        raise OSError('unsafe_private_permissions')


def assert_private(path, is_directory=False):
    """Проверяет существующий leaf без следования ссылке; ошибки имеют фиксированные коды."""
    if os.name == 'nt':
        return _windows().assert_private(path,is_directory)
    try:
        _check_posix(Path(path).lstat(),is_directory)
    except OSError as error:
        if str(error) in ('unsafe_private_file','unsafe_private_permissions'):
            raise
        raise OSError('unsafe_private_file') from None


def ensure_private_directory(path):
    """Создаёт0700/DACL-private каталог; чужие каталоги/ссылки не исправляет."""
    if os.name == 'nt':
        return _windows().ensure_private_directory(path)
    path = Path(path)
    try:
        path.mkdir(mode=0o700,parents=True,exist_ok=True)
        info = path.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid != os.getuid():
            raise OSError('unsafe_private_file')
        path.chmod(0o700)
        assert_private(path,True)
    except OSError as error:
        if str(error) == 'unsafe_private_file':
            raise
        raise OSError('private_directory_creation_failed') from None


def open_private_read(path, readwrite=False):
    """Возвращает проверенный fd, JSON читается с него без повторного открытия leaf."""
    if os.name == 'nt':
        return _windows().open_private_read(path,readwrite)
    descriptor = None
    try:
        descriptor = os.open(path,(os.O_RDWR if readwrite else os.O_RDONLY) | os.O_NOFOLLOW)
        _check_posix(os.fstat(descriptor))
        os.set_inheritable(descriptor,False)
        return descriptor
    except OSError as error:
        if descriptor is not None:
            os.close(descriptor)
        if str(error) in ('unsafe_private_file','unsafe_private_permissions'):
            raise
        raise OSError('unsafe_private_file') from None


def open_private_new(path):
    """Эксклюзивно создаёт0600/DACL-private файл; никогда не перезаписывает существующий."""
    if os.name == 'nt':
        return _windows().open_private_new(path)
    try:
        descriptor = os.open(path,os.O_RDWR | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW,0o600)
    except FileExistsError:
        raise FileExistsError('private_file_exists') from None
    except OSError:
        raise OSError('private_file_creation_failed') from None
    try:
        _check_posix(os.fstat(descriptor))
        os.set_inheritable(descriptor,False)
        return descriptor
    except BaseException:
        os.close(descriptor)
        raise


def read_private_json(path, maximum=1024*1024):
    """Читает ограниченный UTF-8 JSON-object; BOM допустим, secrets не отражаются в ошибках."""
    if type(maximum) is not int or not 1 <= maximum <= 16*1024*1024:
        raise OSError('invalid_private_json_limit')
    descriptor = open_private_read(path)
    with os.fdopen(descriptor,'rb') as stream:
        raw = stream.read(maximum+1)
    if len(raw)>maximum:
        raise OSError('private_json_too_large')
    try:
        value = json.loads(raw.decode('utf-8-sig'))
    except (ValueError,UnicodeError):
        raise OSError('invalid_private_json') from None
    if not isinstance(value,dict):
        raise OSError('invalid_private_json')
    return value


def atomic_private_json(path, value):
    """Атомарно записывает UTF-8 JSON под защитой с момента создания temp; не меняет чужой leaf."""
    try:
        if not isinstance(value,dict):
            raise ValueError()
        raw = (json.dumps(value,ensure_ascii=False,indent=2,allow_nan=False)+'\n').encode('utf-8')
    except (ValueError,TypeError,UnicodeError):
        raise OSError('invalid_private_json') from None
    if len(raw) > 1024*1024:
        raise OSError('private_json_too_large')
    path = Path(path)
    ensure_private_directory(path.parent)
    if path.exists() or path.is_symlink():
        assert_private(path)
    temp = path.with_name('.'+path.name+'.'+uuid.uuid4().hex+'.tmp')
    descriptor = open_private_new(temp)
    try:
        with os.fdopen(descriptor,'wb') as stream:
            stream.write(raw)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(temp,path)
        assert_private(path)
    except BaseException:
        temp.unlink(missing_ok=True)
        raise OSError('private_json_write_failed') from None


def safe_basename(value, windows=None):
    """Очищает имя вложения; Windows device names/ADS/trailingdot не становятся device paths."""
    name = value.replace('\\','/').split('/')[-1]
    name = re.sub(r'[^\w .()\-]','_',name,flags=re.UNICODE).strip(' .')[:120].rstrip(' .')
    windows = os.name == 'nt' if windows is None else windows
    stem = name.split('.')[0].upper()
    reserved = stem in {'CON','PRN','AUX','NUL'} or re.fullmatch(r'(COM|LPT)[1-9¹²³]',stem)
    if not name or name in ('.','..') or windows and reserved:
        return 'attachment'
    return name
