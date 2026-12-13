"""Windows ACL/handles через stdlib ctypes; Linux может импортировать модуль без WinDLL."""
import ctypes as c
from ctypes import wintypes as w
from contextlib import contextmanager
from functools import lru_cache
import os
from pathlib import Path
import re


class SecurityAttributes(c.Structure):
    _fields_ = [('length', w.DWORD), ('descriptor', c.c_void_p), ('inherit', w.BOOL)]


class FileInfo(c.Structure):
    _fields_ = [('attributes', w.DWORD), ('created', w.FILETIME), ('accessed', w.FILETIME),
                ('written', w.FILETIME), ('volume', w.DWORD), ('sizeHigh', w.DWORD),
                ('sizeLow', w.DWORD), ('links', w.DWORD), ('indexHigh', w.DWORD), ('indexLow', w.DWORD)]


class AclInfo(c.Structure):
    _fields_ = [('count', w.DWORD), ('used', w.DWORD), ('free', w.DWORD)]


@lru_cache(maxsize=1)
def _api():
    """Загружает системные DLL только на Windows, фиксирует 64-bit-safe прототипы."""
    if os.name != 'nt':
        raise OSError('windows_security_unavailable')
    kernel, adv = c.WinDLL('kernel32', use_last_error=True), c.WinDLL('advapi32', use_last_error=True)
    pointer = c.POINTER(c.c_void_p)
    specs = [(kernel, 'GetCurrentProcess', w.HANDLE, []),
             (kernel, 'CloseHandle', w.BOOL, [w.HANDLE]),
             (kernel, 'LocalFree', c.c_void_p, [c.c_void_p]),
             (kernel, 'GetFileAttributesW', w.DWORD, [w.LPCWSTR]),
             (kernel, 'CreateDirectoryW', w.BOOL, [w.LPCWSTR, c.c_void_p]),
             (kernel, 'CreateFileW', w.HANDLE, [w.LPCWSTR,w.DWORD,w.DWORD,c.c_void_p,w.DWORD,w.DWORD,w.HANDLE]),
             (kernel, 'GetFileInformationByHandle', w.BOOL, [w.HANDLE,c.POINTER(FileInfo)]),
             (adv, 'OpenProcessToken', w.BOOL, [w.HANDLE,w.DWORD,c.POINTER(w.HANDLE)]),
             (adv, 'GetTokenInformation', w.BOOL, [w.HANDLE,c.c_int,c.c_void_p,w.DWORD,c.POINTER(w.DWORD)]),
             (adv, 'ConvertSidToStringSidW', w.BOOL, [c.c_void_p,c.POINTER(w.LPWSTR)]),
             (adv, 'IsValidSid', w.BOOL, [c.c_void_p]),
             (adv, 'GetSecurityInfo', w.DWORD, [w.HANDLE,c.c_int,w.DWORD,pointer,pointer,pointer,pointer,pointer]),
             (adv, 'GetAclInformation', w.BOOL, [c.c_void_p,c.c_void_p,w.DWORD,c.c_int]),
             (adv, 'GetAce', w.BOOL, [c.c_void_p,w.DWORD,pointer]),
             (adv, 'ConvertStringSecurityDescriptorToSecurityDescriptorW', w.BOOL,
              [w.LPCWSTR,w.DWORD,pointer,c.POINTER(w.DWORD)])]
    for library, name, result, args in specs:
        function = getattr(library,name)
        function.restype, function.argtypes = result, args
    return kernel, adv


def _sid_text(pointer):
    """Копирует проверенный SID; освобождает выделенную Windows строку."""
    kernel, adv = _api()
    text = w.LPWSTR()
    if not pointer or not adv.IsValidSid(pointer) or not adv.ConvertSidToStringSidW(pointer,c.byref(text)):
        raise OSError('windows_sid_unavailable')
    try:
        return text.value
    finally:
        kernel.LocalFree(c.cast(text,c.c_void_p))


def process_user_sid(process_handle):
    """Возвращает SID токена уже открытого процесса; не читает environment/auth."""
    kernel, adv = _api()
    token, length = w.HANDLE(), w.DWORD()
    if not adv.OpenProcessToken(process_handle,0x0008,c.byref(token)):
        raise OSError('windows_token_unavailable')
    try:
        adv.GetTokenInformation(token,1,None,0,c.byref(length))
        if not 0 < length.value <= 65536:
            raise OSError('windows_token_invalid')
        buffer = c.create_string_buffer(length.value)
        if not adv.GetTokenInformation(token,1,buffer,length,c.byref(length)):
            raise OSError('windows_token_unavailable')
        return _sid_text(c.cast(buffer,c.POINTER(c.c_void_p))[0])
    finally:
        kernel.CloseHandle(token)


def current_user_sid():
    """Возвращает SID текущего процесса, не логин/пароль и не SID из конфига."""
    return process_user_sid(_api()[0].GetCurrentProcess())


def validate_acl(owner, entries, current):
    """Pure policy: владелец current SID, allow ACE только current/SYSTEM/Administrators."""
    allowed = {current,'S-1-5-18','S-1-5-32-544'}
    if owner != current or not entries:
        raise OSError('unsafe_private_owner')
    own_full = False
    for kind, mask, sid in entries:
        if kind != 0 or sid not in allowed:
            raise OSError('unsafe_private_permissions')
        own_full |= sid == current and (mask & 0x1F01FF == 0x1F01FF or bool(mask & 0x10000000))
    if not own_full:
        raise OSError('unsafe_private_permissions')


def _check_acl(handle):
    """Проверяет owner/DACL на том же открытом handle; NULL DACL запрещена."""
    kernel, adv = _api()
    owner, dacl, descriptor = c.c_void_p(), c.c_void_p(), c.c_void_p()
    status = adv.GetSecurityInfo(handle,1,5,c.byref(owner),None,c.byref(dacl),None,c.byref(descriptor))
    if status or not descriptor.value:
        raise OSError('windows_acl_unavailable')
    try:
        if not dacl.value:
            raise OSError('unsafe_private_permissions')
        info = AclInfo()
        if not adv.GetAclInformation(dacl,c.byref(info),c.sizeof(info),2) or info.count > 1024:
            raise OSError('windows_acl_unavailable')
        entries = []
        for index in range(info.count):
            ace = c.c_void_p()
            if not adv.GetAce(dacl,index,c.byref(ace)) or not ace.value:
                raise OSError('windows_acl_unavailable')
            kind = c.c_ubyte.from_address(ace.value).value
            size = c.c_ushort.from_address(ace.value+2).value
            if kind != 0 or size < 12:
                raise OSError('unsafe_private_permissions')
            entries.append((kind,c.c_uint32.from_address(ace.value+4).value,_sid_text(ace.value+8)))
        validate_acl(_sid_text(owner),entries,current_user_sid())
    finally:
        kernel.LocalFree(descriptor)


def _absolute(path):
    """Принимает только обычный локальный drive path, не UNC/device namespace/ADS."""
    value = Path(path).absolute()
    validate_local_path(value)
    return value


def validate_local_path(value):
    """Pure Windows path policy; отдельна от доступа к filesystem для тестирования на Linux."""
    if not value.is_absolute() or not re.fullmatch(r'[A-Za-z]:',value.drive) or ':' in str(value)[2:]:
        raise OSError('unsafe_private_path')
    for part in value.parts[1:]:
        if (part in ('.','..') or part.endswith((' ','.')) or any(x in part for x in '<>"|?*')):
            raise OSError('unsafe_private_path')
        stem = part.split('.')[0].upper()
        if stem in {'CON','PRN','AUX','NUL'} or re.fullmatch(r'(COM|LPT)[1-9¹²³]',stem):
            raise OSError('unsafe_private_path')


def _wide(path):
    return '\\\\?\\' + str(path)


def _no_reparse(path):
    """Проверяет существующую цепочку пути, не переходя через junction/reparse."""
    kernel, _ = _api()
    for item in reversed((path,*path.parents)):
        attributes = kernel.GetFileAttributesW(_wide(item))
        if attributes == 0xFFFFFFFF or attributes & 0x400:
            raise OSError('unsafe_private_path')


def _checked_handle(path, directory=False, write=False):
    """Открывает существующий объект без reparse и SHARE_DELETE; ACL проверяется по handle."""
    kernel, _ = _api()
    path = _absolute(path)
    _no_reparse(path)
    access = 0x80000000 | (0x40000000 if write else 0) | 0x00020000
    handle = kernel.CreateFileW(_wide(path),access,3,None,3,0x02200000,None)
    if handle in (None,c.c_void_p(-1).value):
        raise OSError('unsafe_private_file')
    try:
        info = FileInfo()
        if not kernel.GetFileInformationByHandle(handle,c.byref(info)):
            raise OSError('unsafe_private_file')
        if info.attributes & 0x400 or bool(info.attributes & 0x10) != directory:
            raise OSError('unsafe_private_file')
        _check_acl(handle)
        return handle
    except BaseException:
        kernel.CloseHandle(handle)
        raise


@contextmanager
def hold_parent_directory(path):
    """Удерживает предка без права переименования. Корень тома исключается вызывающим кодом."""
    kernel, _ = _api()
    handle = kernel.CreateFileW(_wide(_absolute(path)), 0x80, 3, None, 3, 0x02200000, None)
    if handle in (None, c.c_void_p(-1).value):
        raise OSError("unsafe_project_base")
    try:
        info = FileInfo()
        if not kernel.GetFileInformationByHandle(handle, c.byref(info)) or info.attributes & 0x410 != 0x10:
            raise OSError("unsafe_project_base")
        yield
    finally:
        kernel.CloseHandle(handle)


@contextmanager
def hold_private_directory(path):
    """Удерживает проверенный каталог без SHARE_DELETE до окончания операции."""
    handle = _checked_handle(path, True)
    try:
        yield
    finally:
        _api()[0].CloseHandle(handle)


def assert_private(path, is_directory=False):
    """Проверяет локальный объект, owner SID и DACL; никаких chmod fallback."""
    handle = _checked_handle(path,is_directory)
    _api()[0].CloseHandle(handle)


def _attributes(directory):
    """Создаёт protected DACL с наследованием только у нового приватного каталога."""
    _, adv = _api()
    sid = current_user_sid()
    if not re.fullmatch(r'S-1-[0-9-]+',sid):
        raise OSError('windows_sid_invalid')
    flags = 'OICI' if directory else ''
    sddl = 'O:'+sid+'D:P'+''.join('(A;'+flags+';FA;;;'+x+')' for x in (sid,'SY','BA'))
    descriptor = c.c_void_p()
    if not adv.ConvertStringSecurityDescriptorToSecurityDescriptorW(sddl,1,c.byref(descriptor),None):
        raise OSError('windows_acl_unavailable')
    return SecurityAttributes(c.sizeof(SecurityAttributes),descriptor,False), descriptor


def ensure_private_directory(path):
    """Создаёт отсутствующие каталоги с protected DACL; существующий final обязан быть приватным."""
    kernel, _ = _api()
    path = _absolute(path)
    attributes, descriptor = _attributes(True)
    try:
        for item in reversed((path,*path.parents)):
            found = kernel.GetFileAttributesW(_wide(item))
            if found == 0xFFFFFFFF:
                if not kernel.CreateDirectoryW(_wide(item),c.byref(attributes)):
                    raise OSError('private_directory_creation_failed')
            elif found & 0x400 or not found & 0x10:
                raise OSError('unsafe_private_path')
    finally:
        kernel.LocalFree(descriptor)
    assert_private(path,True)


def _descriptor_fd(handle, write):
    """Передаёт владение handle CRT-дескриптору без наследования дочерним процессом."""
    import msvcrt
    try:
        return msvcrt.open_osfhandle(handle,(os.O_RDWR if write else os.O_RDONLY) | os.O_BINARY | os.O_NOINHERIT)
    except BaseException:
        _api()[0].CloseHandle(handle)
        raise OSError('private_handle_conversion_failed') from None


def open_private_read(path, readwrite=False):
    """Читает/блокирует только тот же проверенный handle, не переоткрывает путь."""
    return _descriptor_fd(_checked_handle(path,write=readwrite),readwrite)


def open_private_new(path):
    """CREATE_NEW с protected DACL с момента создания; существующий файл не перезаписывается."""
    kernel, _ = _api()
    path = _absolute(path)
    _no_reparse(path.parent)
    attributes, descriptor = _attributes(False)
    try:
        handle = kernel.CreateFileW(_wide(path),0xC0020000,3,c.byref(attributes),1,0x00200000,None)
        failure = c.get_last_error()
    finally:
        kernel.LocalFree(descriptor)
    if handle in (None,c.c_void_p(-1).value):
        if failure in (80,183):
            raise FileExistsError('private_file_exists')
        raise OSError('private_file_creation_failed')
    try:
        _check_acl(handle)
    except BaseException:
        kernel.CloseHandle(handle)
        raise
    return _descriptor_fd(handle,True)
