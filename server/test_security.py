"""Изолированные тесты чистой безопасности; RFC-векторы публичные, рабочие секреты не используются/не печатаются."""
import base64
import math
import json
from pathlib import Path
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import patch

import security

RFC_SECRET = base64.b32encode(b"12345678901234567890").decode("ascii")


class PasswordTests(unittest.TestCase):
    """Проверяет пароль и защиту от KDF DoS; все пароли вымышленные."""

    def test_password_roundtrip_and_unique_salt(self):
        value = "example-password-2026"
        first, second = security.hash_password(value), security.hash_password(value)
        self.assertNotEqual(first, second)
        self.assertTrue(security.verify_password(value, first))
        self.assertFalse(security.verify_password("another-password-2026", first))

    def test_unicode_and_boundaries(self):
        for value in ["a" * 14, "a" * 256, "пароль" * 4, "🙂" * 256]:
            with self.subTest(length=len(value)):
                self.assertTrue(security.verify_password(value, security.hash_password(value)))
        for value in ["a" * 13, "a" * 257, None, 12345, "a" * 14 + "\x00", "a" * 14 + "\ud800"]:
            with self.subTest(kind=type(value).__name__):
                with self.assertRaises(ValueError):
                    security.hash_password(value)

    def test_untrusted_encoded_limits_before_cpu(self):
        salt, digest = "A" * 22, "A" * 43
        encoded = [None, 123, "x" * 129, "scrypt$999999999999$8$1$" + salt + "$" + digest,
                   "scrypt$16384$9999$1$" + salt + "$" + digest,
                   "scrypt$16384$8$9999$" + salt + "$" + digest,
                   "scrypt$016384$8$1$" + salt + "$" + digest,
                   "pbkdf2$16384$8$1$" + salt + "$" + digest,
                   "scrypt$16384$8$1$" + "!" * 22 + "$" + digest,
                   "scrypt$16384$8$1$" + salt + "$" + "!" * 43,
                   "scrypt$16384$8$1$" + "A" * 21 + "B$" + digest]
        with patch.object(security.hashlib, "scrypt", side_effect=AssertionError("KDF reached")) as kdf:
            for value in encoded:
                self.assertFalse(security.verify_password("example-password-2026", value))
            kdf.assert_not_called()


class TotpTests(unittest.TestCase):
    """RFC6238 AppendixB SHA1 и RFC4226 AppendixD: шесть цифр — остаток опубликованного8-значного вектора."""

    def test_rfc6238_vectors(self):
        vectors = [(59, "94287082"), (1111111109, "07081804"), (1111111111, "14050471"),
                   (1234567890, "89005924"), (2000000000, "69279037"), (20000000000, "65353130")]
        for stamp, code in vectors:
            with self.subTest(timestamp=stamp):
                self.assertEqual(security.totp_counter(RFC_SECRET, code[-6:], stamp), stamp // 30)

    def test_rfc4226_and_zero_counter(self):
        values = ["755224", "287082", "359152", "969429", "338314", "254676", "287922", "162583", "399871", "520489"]
        for counter, code in enumerate(values):
            self.assertEqual(security.totp_counter(RFC_SECRET, code, counter * 30), counter)

    def test_window_boundaries_and_replay(self):
        self.assertEqual(security.totp_counter(RFC_SECRET, "287082", 89.999), 1)
        self.assertIsNone(security.totp_counter(RFC_SECRET, "287082", 90))
        self.assertEqual(security.totp_counter(RFC_SECRET, "359152", 59, 1), 2)
        self.assertIsNone(security.totp_counter(RFC_SECRET, "359152", 60, 2))
        self.assertIsNone(security.totp_counter(RFC_SECRET, "287082", 59, 1))
        self.assertIsNone(security.totp_counter(RFC_SECRET, "000000", 59))
        self.assertIsNone(security.totp_counter(RFC_SECRET, "755224", 0, 0))

    def test_invalid_inputs_and_uint64_edges(self):
        for now in [-1, math.inf, math.nan, True, "59", 10 ** 1000]:
            self.assertIsNone(security.totp_counter(RFC_SECRET, "287082", now))
        for code in [287082, "28708", "2870820", "２８７０８２", "287082\n", None]:
            self.assertIsNone(security.totp_counter(RFC_SECRET, code, 59))
        for last in [-2, True, "1", 2 ** 64]:
            self.assertIsNone(security.totp_counter(RFC_SECRET, "287082", 59, last))
        for secret in ["A" * 31, RFC_SECRET.lower(), RFC_SECRET + "=", "!" * 32, None]:
            self.assertIsNone(security.totp_counter(secret, "287082", 59))
        maximum = (1 << 64) - 1
        code = security._hotp(base64.b32decode(RFC_SECRET), maximum)
        self.assertEqual(security.totp_counter(RFC_SECRET, code, maximum * 30), maximum)
        self.assertIsNone(security.totp_counter(RFC_SECRET, code, maximum * 30, maximum))

    def test_all_candidates_compared_and_collision_consumes_maximum(self):
        with patch.object(security, "_hotp", return_value="123456") as hotp:
            self.assertEqual(security.totp_counter(RFC_SECRET, "123456", 300), 11)
            self.assertEqual(hotp.call_count, 3)

    def test_random_secret_format(self):
        one, two = security.new_totp_secret(), security.new_totp_secret()
        self.assertNotEqual(one, two)
        self.assertEqual(len(one), 32)
        self.assertEqual(len(base64.b32decode(one)), 20)


class TokenAndStringTests(unittest.TestCase):
    """Проверяет непрозрачные токены, границы строк и отсутствие отражения секретного входа в ошибках."""

    def test_token_hash_and_format(self):
        one, two = security.new_token(), security.new_token()
        self.assertNotEqual(one, two)
        self.assertEqual(len(one), 43)
        self.assertEqual(len(security.hash_token(one)), 64)
        self.assertEqual(security.hash_token("abc"), "ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad")
        for value in ["", "a" * 513, "not valid", "x\n", "а", None]:
            with self.assertRaises(ValueError):
                security.hash_token(value)

    def test_limited_strings(self):
        self.assertEqual(security.read_string("  text ", maximum=8, strip=True), "text")
        self.assertEqual(security.read_string("line\nline"), "line\nline")
        self.assertEqual(security.read_string("  password phrase  "), "  password phrase  ")
        for value in [None, 1, True, "a" * 9, "x\x00y"]:
            with self.assertRaises(ValueError) as result:
                security.read_string(value, maximum=8)
            self.assertNotIn("password phrase", str(result.exception))
        with self.assertRaises(ValueError):
            security.read_string("   ", minimum=1, strip=True)
        with self.assertRaises(ValueError):
            security.read_string("a", minimum=True)
        with self.assertRaises(ValueError):
            security.read_string("a", maximum=1_000_001)


class ServiceGuardTests(unittest.TestCase):
    """Изолированная SQLite и Handler без сокетов: ранний отказ, rate limit и ограничение временного результата."""

    def setUp(self):
        from auth import Auth
        from store import Store
        from broker import Broker
        self.temp = tempfile.TemporaryDirectory()
        self.store = Store(Path(self.temp.name) / 'state')
        self.config = SimpleNamespace(origin='http://127.0.0.1:18765',secure=False,session_seconds=3600)
        self.auth = Auth(self.store,self.config)
        self.broker = Broker(self.store)
        self.token = security.new_token()
        with self.store.transaction() as db:
            db.execute('INSERT INTO hosts(id,name,token_hash) VALUES(?,?,?)',('host','Test',security.hash_token(self.token)))
            db.execute('INSERT INTO setup(id,token_hash,expires) VALUES(1,?,?)',(security.hash_token(self.token),9_999_999_999))

    def tearDown(self):
        self.temp.cleanup()

    def test_setup_rejects_before_password_work(self):
        from auth import AuthError
        body = {'username':'tester','password':'example-password-2026','token':security.new_token()}
        with patch('auth.hash_password',side_effect=AssertionError('KDF reached')) as kdf:
            with self.assertRaises(AuthError):
                self.auth.setup_begin(body,'ip')
            kdf.assert_not_called()
        with self.store.transaction() as db:
            db.execute('INSERT INTO owner VALUES(1,?,?,?,?)',('tester','fixture',RFC_SECRET,-1))
        body['token'] = self.token
        with patch('auth.hash_password',side_effect=AssertionError('KDF reached')) as kdf:
            with self.assertRaises(AuthError):
                self.auth.setup_begin(body,'ip')
            kdf.assert_not_called()

    def test_setup_rechecked_after_password_work(self):
        from auth import AuthError
        def changed(_password):
            with self.store.transaction() as db:
                db.execute('DELETE FROM setup')
            return 'fixture'
        with patch('auth.hash_password',side_effect=changed):
            with self.assertRaises(AuthError):
                self.auth.setup_begin({'username':'tester','password':'example-password-2026','token':self.token},'ip')
        self.assertFalse(self.store.owner_exists())

    def test_ip_eight_and_exact_window_boundary(self):
        from auth import AuthError
        with patch('auth.time.time',return_value=1000):
            for _ in range(8):
                self.auth.limited('login','ip')
            with self.assertRaises(AuthError) as error:
                self.auth.limited('login','ip')
            self.assertEqual(error.exception.status,429)
        with patch('auth.time.time',return_value=1600):
            self.auth.limited('login','ip')
        with self.store.connect() as db:
            self.assertEqual(db.execute('SELECT failures FROM attempts WHERE key=?',('login:global',)).fetchone()[0],1)

    def test_global_sixty_across_different_ips(self):
        from auth import AuthError
        for i in range(60):
            self.auth.limited('login','ip'+str(i))
        with self.assertRaises(AuthError) as error:
            self.auth.limited('login','another-ip')
        self.assertEqual(error.exception.status,429)

    def test_agent_auth_before_body_and_host_binding(self):
        from auth import AuthError
        from http_server import handler_for
        api = unittest.mock.Mock()
        handler = handler_for(self.config,self.store,self.auth,self.broker,None,api).__new__(
            handler_for(self.config,self.store,self.auth,self.broker,None,api))
        handler.headers = {'Authorization':'Bearer invalid'}
        handler.body = unittest.mock.Mock(side_effect=AssertionError('Body read before auth'))
        with self.assertRaises(AuthError):
            handler.agent_route('/agent/result',{},True)
        handler.body.assert_not_called()
        handler.headers = {'Authorization':'Bearer '+self.token}
        handler.body = unittest.mock.Mock(return_value=b'{"hostId":"other"}')
        with self.assertRaises(AuthError):
            handler.agent_route('/agent/result',{},True)
        api.agent.assert_not_called()

    def test_result_cache_has_32_bounded_serialized_items(self):
        for i in range(33):
            name = 'job'+str(i)
            self.broker.enqueue(name,'host','thread',{})
            self.broker.poll('host')
            self.broker.finish('host',name,'delivered',{'threadId':'thread','accepted':True,'text':'fixture'})
        self.assertEqual(len(self.broker.results),32)
        self.assertNotIn('job0',self.broker.results)
        self.assertTrue(all(isinstance(item[1],bytes) for item in self.broker.results.values()))
        self.assertEqual(self.broker.status('job32')['result']['text'],'fixture')
        self.assertNotIn('text',self.broker.status('job0')['result'])

    def test_summary_rejects_arbitrary_persistent_trees(self):
        self.broker.enqueue('job','host','thread',{})
        self.broker.poll('host')
        with self.assertRaises(ValueError):
            self.broker.finish('host','job','delivered',{'threadId':{'text':'not-a-short-id'}})
        self.assertEqual(self.broker.status('job')['state'],'running')
        with self.assertRaises(ValueError):
            self.broker.finish('host','job','delivered',{'accepted':{'text':'not-a-bool'}})


if __name__ == "__main__":
    unittest.main(verbosity=2)
