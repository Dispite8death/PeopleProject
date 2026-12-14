import hashlib,urllib.request
URL = ('https://files.pythonhosted.org/packages/5d/3e/98772a7e5f38bf7047997d12709e308d42d492b284b66f922827505122bf/'
       'fido2-2.3.0-py3-none-any.whl')
SHA256 = '5fccd1751dcee50a27c2d437c5469b92eaaabc85611a7b63eb51e605247014ad'


def wheel():
    """Загружает проверенное по SHA-256 колесо Yubico без изменения системных пакетов."""
    with urllib.request.urlopen(URL, timeout=40) as response:
        data = response.read(800000)
    if hashlib.sha256(data).hexdigest() != SHA256:
        raise ValueError('fido2 checksum mismatch')
    return data
