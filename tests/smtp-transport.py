#!/usr/bin/env python3
"""Стандартный PHP SMTP против одноразового loopback TLS; внешней почты нет."""
import copy
import email
import email.header
import email.policy
import json
import pathlib
import socket
import ssl
import subprocess
import tempfile
import threading

ROOT = pathlib.Path(__file__).resolve().parents[1]
checks = 0


def verify(condition, label):
    """Завершает тест при нарушении условия, печатая только безопасную метку."""
    global checks
    if not condition:
        raise AssertionError(label)
    checks += 1


class Fixture:
    """Минимальный SMTP-сервер теста, доступный только через loopback."""
    def __init__(self, certificate, private_key, mode="success", starttls=False):
        self.mode, self.starttls = mode, starttls
        self.commands, self.message, self.error = [], b"", None
        self.context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        self.context.load_cert_chain(certificate, private_key)
        self.listener = socket.socket()
        self.listener.bind(("127.0.0.1", 0))
        self.port = self.listener.getsockname()[1]
        self.listener.listen(1)
        self.listener.settimeout(20)
        self.thread = threading.Thread(target=self.serve, daemon=True)
        self.thread.start()

    def serve(self):
        """Принимает ровно одно тестовое соединение и всегда освобождает listener."""
        try:
            connection, _ = self.listener.accept()
            connection.settimeout(20)
            if not self.starttls:
                connection = self.context.wrap_socket(connection, server_side=True)
            self.session(connection)
        except (ssl.SSLError, ConnectionResetError, BrokenPipeError):
            if self.mode != "untrusted":
                self.error = "unexpected TLS/socket error"
        except Exception as error:
            self.error = type(error).__name__
        finally:
            self.listener.close()

    def hello(self, stream):
        """Возвращает проверяемые варианты EHLO, включая сломанные ответы."""
        if self.mode == "mixed-multiline":
            stream.write(b"250-localhost\r\n251 wrong final code\r\n")
        elif self.mode == "too-many-lines":
            stream.write(b"250-more\r\n" * 101 + b"250 done\r\n")
        elif self.mode == "no-auth":
            stream.write(b"250-localhost\r\n250 SIZE 1000000\r\n")
        else:
            mechanism = b"LOGIN" if self.mode == "auth-login" else b"PLAIN"
            stream.write(b"250-localhost\r\n250-AUTH " + mechanism + b"\r\n250 SIZE 1000000\r\n")

    def auth(self, stream, command):
        """Проверяет последовательность AUTH, но не сохраняет его секретные байты."""
        if self.mode == "auth":
            stream.write(b"535 5.7.8 Authentication failed; secret should not escape\r\n")
            return False
        stream.write(b"334 \r\n")
        if not stream.readline():
            return False
        self.commands.append("AUTH RESPONSE")
        if command == "AUTH LOGIN":
            stream.write(b"334 Password\r\n")
            if not stream.readline():
                return False
            self.commands.append("AUTH RESPONSE")
        stream.write(b"235 2.7.0 Authenticated\r\n")
        return True

    def data(self, stream):
        """Читает DATA, снимает dot-stuffing и моделирует известный/неизвестный исход."""
        stream.write(b"354 End data with dot\r\n")
        while True:
            line = stream.readline()
            if line == b".\r\n" or not line:
                break
            self.message += line[1:] if line.startswith(b"..") else line
        if self.mode == "lost-ack":
            return False
        code = {"data-temporary": b"450 Retry later\r\n", "data-rejected": b"550 Rejected\r\n"}.get(self.mode, b"250 2.0.0 Message queued\r\n")
        stream.write(code)
        return self.mode != "quit-lost"

    def session(self, connection):
        """Обслуживает команды одного соединения; TLS обязателен перед AUTH."""
        stream = connection.makefile("rwb", buffering=0)
        greeting = b"220 localhost fixture\r\n"
        if self.mode == "bad-greeting":
            greeting = b"not SMTP\r\n"
        elif self.mode == "oversized-reply":
            greeting = b"220 " + b"x" * 1100 + b"\r\n"
        stream.write(greeting)
        authenticated = False
        while raw := stream.readline():
            command = raw.decode("ascii", "replace").rstrip("\r\n")
            self.commands.append(command)
            verb = command.split(" ", 1)[0].upper()
            if verb in ("EHLO", "HELO"):
                self.hello(stream)
            elif verb == "STARTTLS":
                if self.mode == "no-starttls":
                    stream.write(b"454 TLS unavailable\r\n")
                    continue
                stream.write(b"220 Ready for TLS\r\n")
                stream.close()
                connection = self.context.wrap_socket(connection, server_side=True)
                stream = connection.makefile("rwb", buffering=0)
            elif verb == "AUTH":
                authenticated = self.auth(stream, command)
            elif verb == "MAIL":
                stream.write(b"250 Sender OK\r\n" if authenticated else b"530 Authentication required\r\n")
            elif verb == "RCPT":
                stream.write({"temporary": b"450 Try later\r\n", "recipient": b"550 Unknown recipient\r\n"}.get(self.mode, b"250 Recipient OK\r\n"))
            elif verb == "DATA":
                if not self.data(stream):
                    break
            elif verb == "QUIT":
                stream.write(b"221 Bye\r\n")
                break
            else:
                stream.write(b"500 Unknown command\r\n")
        stream.close()
        connection.close()


def base_case(port):
    """Готовит только синтетическое письмо и тестовые SMTP-учётные данные."""
    return {"settings": {"enabled": True, "host": "localhost", "port": port, "encryption": "smtps", "username": "smtp-fixture-user", "password": "smtp-fixture-password", "fromAddress": "service@example.com", "fromName": "Платформа", "appUrl": "https://platform.example.com/"}, "operation": "send", "message": {"toEmail": "smtp-fixture@gmail.com", "toName": "Получатель", "subject": "Отмена мероприятия", "text": "Мероприятие отменено. Откройте кабинет.", "html": "<p>Мероприятие отменено. Откройте кабинет.</p>", "messageId": "<notification-fixture@peopleproject.invalid>"}}


def php_case(case, certificate=None):
    """Запускает PHP-клиент, запрещая появление секрета в stdout/stderr."""
    command = ["bash", "scripts/php.sh"]
    if certificate:
        command.extend(["-d", "openssl.cafile=" + str(certificate)])
    process = subprocess.run(command + ["tests/smtp-transport.php"], cwd=ROOT, input=json.dumps(case), capture_output=True, text=True, timeout=25)
    verify(process.returncode == 0, "PHP fixture process success")
    verify("smtp-fixture-password" not in process.stdout + process.stderr, "no credentials in output")
    return json.loads(process.stdout)


def verify_message(fixture, case):
    """Проверяет MIME, заголовки, Unicode и точность двух версий тела."""
    message = email.message_from_bytes(fixture.message, policy=email.policy.default)
    verify(str(message["Subject"]) == case["message"]["subject"], "UTF-8 subject")
    verify(message["Message-ID"] == case["message"]["messageId"], "stable Message-ID")
    verify(message.get_content_type() == "multipart/alternative", "HTML and plain alternatives")
    for subtype, field in [("plain", "text"), ("html", "html")]:
        actual = message.get_body(preferencelist=(subtype,)).get_content().replace("\r\n", "\n").strip()
        verify(actual == case["message"][field].replace("\r\n", "\n").strip(), field + " body preserved")
    verify(message["Bcc"] is None and message["X-Mailer"] is None, "no unwanted headers")
    verify(max(map(len, fixture.message.split(b"\r\n"))) <= 998, "bounded SMTP data lines")
    raw_sender = next(value for key, value in message.raw_items() if key.lower() == "from")
    decoded_sender = "".join(part.decode(charset or "ascii") if isinstance(part, bytes) else part for part, charset in email.header.decode_header(raw_sender))
    verify(decoded_sender == case["settings"]["fromName"] + " <" + case["settings"]["fromAddress"] + ">", "RFC 2047 sender display name")


def network_checks(certificate, private_key):
    """Проверяет настоящие loopback TLS-сокеты без внешних отправок."""
    cases = [("success", False, "send"), ("success", True, "send"), ("success", False, "check"), ("temporary", False, "send"), ("recipient", False, "send"), ("auth", False, "send"), ("lost-ack", False, "send"), ("no-starttls", True, "send"), ("untrusted", False, "send"), ("auth-login", False, "send"), ("data-temporary", False, "send"), ("data-rejected", False, "send"), ("quit-lost", False, "send"), ("bad-greeting", False, "send"), ("oversized-reply", False, "send"), ("mixed-multiline", False, "send"), ("too-many-lines", False, "send"), ("no-auth", False, "send"), ("long-body", False, "send")]
    expected = {"temporary": ("SMTP_TEMPORARY_FAILURE", True, False), "recipient": ("SMTP_RECIPIENT_REJECTED", False, False), "auth": ("SMTP_AUTH_FAILED", False, False), "lost-ack": ("SMTP_DELIVERY_UNCERTAIN", False, True), "no-starttls": ("SMTP_TEMPORARY_FAILURE", True, False), "untrusted": ("SMTP_CONNECTION_FAILED", True, False), "data-temporary": ("SMTP_TEMPORARY_FAILURE", True, False), "data-rejected": ("SMTP_REJECTED", False, False), "no-auth": ("SMTP_AUTH_FAILED", False, False)}
    for mode, starttls, operation in cases:
        fixture = Fixture(certificate, private_key, mode, starttls)
        case = base_case(fixture.port)
        case["operation"] = operation
        case["settings"]["encryption"] = "starttls" if starttls else "smtps"
        if mode == "long-body":
            case["message"]["subject"] = "Длинная тема " * 25
            case["settings"]["fromName"] = "Отправитель " * 20
            case["message"]["text"] = ".Первая\n..Вторая\n" + "строка" * 180
        result = php_case(case, None if mode == "untrusted" else certificate)
        fixture.thread.join(timeout=3)
        verify(fixture.error is None, "fixture state machine")
        if mode in ("success", "auth-login", "quit-lost", "long-body"):
            verify(result == {"ok": True}, "SMTP success: " + mode)
            if operation == "check":
                verify(not any(c.startswith(("MAIL", "RCPT", "DATA")) for c in fixture.commands), "connection check sends no mail")
            else:
                verify_message(fixture, case)
        else:
            error = expected.get(mode, ("SMTP_CONNECTION_FAILED", True, False))
            verify((result["code"], result["retryable"], result["uncertain"]) == error, "SMTP error classification: " + mode)
            if mode in ("no-starttls", "untrusted", "bad-greeting", "oversized-reply", "no-auth", "mixed-multiline", "too-many-lines"):
                verify(not any(c.startswith("AUTH") for c in fixture.commands), "no plaintext/invalid-session auth fallback")
            if mode == "lost-ack":
                verify(bool(fixture.message), "ambiguous message reached local server")


def validation_checks():
    """Проверяет границы и внедрение заголовков до открытия какого-либо сокета."""
    case = base_case(65535)
    case["operation"] = "validate"
    cases = [("message", "toEmail", "bad\r\n@example.com", "MAIL_INVALID_RECIPIENT"), ("message", "toEmail", "x@example.invalid", "MAIL_TEST_RECIPIENT_BLOCKED"), ("message", "subject", "x\r\nBcc: victim@example.com", "MAIL_INVALID_MESSAGE"), ("message", "subject", "x" * 1025, "MAIL_INVALID_MESSAGE"), ("message", "toName", "x\nBcc: victim@example.com", "MAIL_INVALID_MESSAGE"), ("message", "text", "x\0y", "MAIL_INVALID_MESSAGE"), ("message", "html", "", "MAIL_INVALID_MESSAGE"), ("message", "messageId", "<bad>\r\n", "MAIL_INVALID_MESSAGE"), ("settings", "host", "tls://localhost", "MAIL_NOT_CONFIGURED"), ("settings", "encryption", "none", "MAIL_NOT_CONFIGURED"), ("settings", "dailyLimit", False, "MAIL_NOT_CONFIGURED"), ("settings", "caFile", None, "MAIL_NOT_CONFIGURED"), ("settings", "username", "x\r\nAUTH", "MAIL_NOT_CONFIGURED")]
    for group, key, value, code in cases:
        invalid = copy.deepcopy(case)
        invalid[group][key] = value
        result = php_case(invalid)
        verify(result["code"] == code, "preconnection validation: " + group + "." + key)
        verify(not result["retryable"] and not result["uncertain"], "invalid message/config is not a delivery attempt")


with tempfile.TemporaryDirectory(prefix="peopleproject-smtp-") as temporary:
    folder = pathlib.Path(temporary)
    certificate, private_key = folder / "localhost.crt", folder / "localhost.key"
    subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-keyout", str(private_key), "-out", str(certificate), "-days", "1", "-subj", "/CN=localhost", "-addext", "subjectAltName=DNS:localhost,IP:127.0.0.1"], check=True, capture_output=True)
    network_checks(certificate, private_key)
    validation_checks()
print(f"PASS: {checks} native SMTP/TLS loopback checks (no external mail)")
