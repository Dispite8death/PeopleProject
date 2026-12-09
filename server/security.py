"""Чистые средства личного CodexRemote: пароль, TOTP, токены и ограниченные строки; без БД/сети/логов."""
import base64
import hashlib
import hmac
import math
import re
import secrets
import time

PASSWORD_MIN = 14
PASSWORD_MAX = 256
_SCRYPT_N = 2 ** 14
_SCRYPT_R = 8
_SCRYPT_P = 1
_MAX_COUNTER = (1 << 64) - 1


def read_string(value, name="value", *, minimum=0, maximum=4096, strip=False):
    """Проверяет тип/границы/NUL до strip; возвращает строку, иначе безопасный ValueError без исходного значения.

    name — метка вызывающего кода, в ошибку не отражается; newlines разрешены для текста сообщений.
    minimum/maximum — целые 0..1000000; strip включается явно, для пароля применять его не следует.
    """
    if type(minimum) is not int or type(maximum) is not int or not 0 <= minimum <= maximum <= 1_000_000:
        raise ValueError("Invalid string bounds.")
    if not isinstance(value, str) or len(value) > maximum or "\x00" in value:
        raise ValueError("Invalid string value.")
    result = value.strip() if strip else value
    if len(result) < minimum:
        raise ValueError("Invalid string value.")
    return result


def _password_bytes(password):
    """Принимает 14..256 Unicode-символов без NUL; возвращает UTF-8 <=1024 байт или ValueError без пароля."""
    value = read_string(password, minimum=PASSWORD_MIN, maximum=PASSWORD_MAX)
    try:
        encoded = value.encode("utf-8")
    except UnicodeError:
        raise ValueError("Invalid password value.") from None
    if len(encoded) > 1024:
        raise ValueError("Invalid password value.")
    return encoded


def _b64(value):
    """Кодирует внутренние bytes в канонический URL-safe Base64 без padding; секреты не выводит."""
    return base64.urlsafe_b64encode(value).decode("ascii").rstrip("=")


def _unb64(value, size):
    """Декодирует только канонический ASCII URL-safe Base64 заданной длины; неверный формат даёт ValueError."""
    if not re.fullmatch(r"[A-Za-z0-9_-]+", value, flags=re.ASCII):
        raise ValueError("Invalid hash encoding.")
    decoded = base64.b64decode(value + "=" * (-len(value) % 4), altchars=b"-_", validate=True)
    if len(decoded) != size or _b64(decoded) != value:
        raise ValueError("Invalid hash encoding.")
    return decoded


def _derive(password, salt):
    """Вычисляет фиксированный scrypt 16384/8/1, salt16, dk32, максимум32MiB; параметров клиента не принимает."""
    return hashlib.scrypt(password, salt=salt, n=_SCRYPT_N, r=_SCRYPT_R, p=_SCRYPT_P,
                          dklen=32, maxmem=32 * 1024 * 1024)


def hash_password(password):
    """Хеширует валидный пароль со свежей salt16; возвращает scrypt$16384$8$1$salt$hash, ошибка — ValueError."""
    value = _password_bytes(password)
    salt = secrets.token_bytes(16)
    return "$".join(["scrypt", "16384", "8", "1", _b64(salt), _b64(_derive(value, salt))])


def verify_password(password, encoded):
    """Возвращает bool; тип/размер/каноническое кодирование/точные KDF-параметры проверяются до scrypt.

    Неизвестный или повреждённый формат не повышает CPU/память. Сравнение итоговых32байт constant-time.
    Неверные значения дают False; БД, сеть и логирование отсутствуют.
    """
    if not isinstance(encoded, str) or len(encoded) > 128 or not encoded.isascii():
        return False
    parts = encoded.split("$")
    if len(parts) != 6 or parts[:4] != ["scrypt", "16384", "8", "1"]:
        return False
    if len(parts[4]) != 22 or len(parts[5]) != 43:
        return False
    try:
        salt, expected = _unb64(parts[4], 16), _unb64(parts[5], 32)
        actual = _derive(_password_bytes(password), salt)
        return hmac.compare_digest(actual, expected)
    except (ValueError, UnicodeError, TypeError):
        return False


def new_totp_secret():
    """Создаёт20случайныхбайт; возвращает32символа канонического Base32 для приложения-аутентификатора."""
    return base64.b32encode(secrets.token_bytes(20)).decode("ascii")


def _secret_bytes(secret):
    """Принимает только канонический32-символьный Base32 SHA1-секрет; иначе ValueError без раскрытия входа."""
    if not isinstance(secret, str) or not re.fullmatch(r"[A-Z2-7]{32}", secret, flags=re.ASCII):
        raise ValueError("Invalid TOTP secret.")
    return base64.b32decode(secret, casefold=False)


def _hotp(secret, counter):
    """RFC4226: внутренние bytes20 и проверенный uint64 counter → шесть ASCII-цифр, без побочных действий."""
    digest = hmac.new(secret, counter.to_bytes(8, "big"), hashlib.sha1).digest()
    offset = digest[-1] & 15
    number = int.from_bytes(digest[offset:offset + 4], "big") & 0x7fffffff
    return f"{number % 1_000_000:06d}"


def _time_counter(now):
    """Проверяет конечное Unix-время >=0 и диапазон uint64; возвращает30s counter либо None."""
    if type(now) not in (int, float) or (type(now) is float and not math.isfinite(now)):
        return None
    if now < 0 or now >= (_MAX_COUNTER + 1) * 30:
        return None
    return int(now // 30)


def totp_counter(secret, code, now=None, last_counter=-1):
    """RFC6238 SHA1/6цифр/30s, окно±1; возвращает только совпавший counter>last_counter или None.

    Все три допустимых шага сравниваются constant-time; при совпадениях выбирается максимальный.
    Вызывающий код обязан атомарно сохранить counter в своей БД, иначе параллельный replay не устранён.
    Неверные типы/секрет/время дают None; никаких записей, сети или вывода секретов.
    """
    if not isinstance(code, str) or not re.fullmatch(r"[0-9]{6}", code, flags=re.ASCII):
        return None
    if type(last_counter) is not int or not -1 <= last_counter <= _MAX_COUNTER:
        return None
    current = _time_counter(time.time() if now is None else now)
    if current is None:
        return None
    try:
        raw = _secret_bytes(secret)
    except (ValueError, TypeError):
        return None
    matched = None
    for counter in range(max(0, current - 1), min(_MAX_COUNTER, current + 1) + 1):
        equal = hmac.compare_digest(_hotp(raw, counter), code)
        if equal and counter > last_counter:
            matched = counter
    return matched


def new_token():
    """Возвращает43URL-safeсимвола из32случайныхбайт; сохранение/выдачу токена контролирует вызывающий код."""
    return secrets.token_urlsafe(32)


def hash_token(token):
    """URL-safe строка1..512символов → SHA256hex; невалидный ввод даёт ValueError без исходного значения."""
    value = read_string(token, minimum=1, maximum=512)
    if not re.fullmatch(r"[A-Za-z0-9_-]+", value, flags=re.ASCII):
        raise ValueError("Invalid token value.")
    return hashlib.sha256(value.encode("ascii")).hexdigest()
