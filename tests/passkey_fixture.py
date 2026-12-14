"""Виртуальное устройство для проверки реальной подписи на изолированном localhost."""
import hashlib
import json
import os
import time

from cryptography.hazmat.primitives import hashes
from cryptography.hazmat.primitives.asymmetric import ec
from fido2.cose import ES256
from fido2.utils import websafe_encode as encode
from fido2.webauthn import Aaguid, AttestationObject, AttestedCredentialData, AuthenticatorData


class Device:
    """Имитирует один ключ в памяти, без обращения к реальному аутентификатору."""
    def __init__(self):
        self.private = ec.generate_private_key(ec.SECP256R1())
        self.cred = AttestedCredentialData.create(Aaguid.NONE, os.urandom(32),
                                                  ES256.from_cryptography_key(self.private.public_key()))

    def answer(self, stage, origin='http://localhost:18765', flags=5):
        """Собирает регистрацию или подпись по одноразовому заданию сервера."""
        create = stage['step'] == 'create'
        client = json.dumps({'type': 'webauthn.'+stage['step'], 'origin': origin,
                             'challenge': stage['options']['challenge'], 'crossOrigin': False}).encode()
        rp = hashlib.sha256(b'localhost').digest()
        result = {'clientDataJSON': encode(client)}
        if create:
            data = AuthenticatorData.create(rp, flags | 64, 0, self.cred)
            result['attestationObject'] = encode(AttestationObject.create('none', data, {}))
        else:
            data = AuthenticatorData.create(rp, flags, 1)
            signed = bytes(data)+hashlib.sha256(client).digest()
            result.update(authenticatorData=encode(data),
                          signature=encode(self.private.sign(signed, ec.ECDSA(hashes.SHA256()))))
        cid = encode(self.cred.credential_id)
        return dict(step=stage['step'], ticket=stage['ticket'],
                    credential=dict(id=cid, rawId=cid, type='public-key', response=result))


def bind(test, stage):
    """Проходит обе проверки первого ключа, проверяя отсутствие преждевременной сессии."""
    device = Device()
    test.assertFalse(test.cookie)
    test.assertEqual(test.call('/api/hosts')[0], 401)
    code = os.urandom(10).hex().upper()
    with test.store.transaction() as db:
        db.execute('INSERT INTO pairing VALUES(1,?,?)', (hashlib.sha256(code.encode()).hexdigest(), time.time()+60))
    post = lambda data: test.call('/api/login', data)
    status, create = post(dict(step='pair', ticket=stage['ticket'], code=code))
    test.assertEqual(status, 200, create)
    test.assertEqual(create['options']['user']['displayName'], 'owner')
    test.assertEqual(create['options']['authenticatorSelection']['residentKey'], 'required')
    _,old = test.auth.new_session('owner')
    status, get = post(device.answer(create))
    test.assertEqual(status, 200, get)
    test.assertFalse(test.cookie)
    test.assertEqual(get['options']['userVerification'], 'required')
    proof = device.answer(get)
    test.assertEqual(post(proof)[0], 200)
    test.assertIsNone(test.auth.session(old))
    test.assertEqual(post(proof)[0], 401)
    return device
