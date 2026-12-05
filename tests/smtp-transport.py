#!/usr/bin/env python3
"""Real PHPMailer against a disposable loopback TLS fixture; sends no external mail."""
import email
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
    global checks
    if not condition:
        raise AssertionError(label)
    checks += 1


class Fixture:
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

    def session(self, connection):
        stream = connection.makefile("rwb", buffering=0)
        stream.write(b"220 localhost fixture\r\n")
        authenticated = False
        while True:
            raw = stream.readline()
            if not raw:
                break
            command = raw.decode("ascii", "replace").rstrip("\r\n")
            self.commands.append(command)
            verb = command.split(" ", 1)[0].upper()
            if verb in ("EHLO", "HELO"):
                stream.write(b"250-localhost\r\n250-AUTH PLAIN\r\n250 SIZE 1000000\r\n")
            elif verb == "STARTTLS":
                if self.mode == "no-starttls":
                    stream.write(b"454 TLS unavailable\r\n")
                    continue
                stream.write(b"220 Ready for TLS\r\n")
                stream.close()
                connection = self.context.wrap_socket(connection, server_side=True)
                stream = connection.makefile("rwb", buffering=0)
            elif verb == "AUTH":
                if self.mode == "auth":
                    stream.write(b"535 5.7.8 Authentication failed; secret should not escape\r\n")
                else:
                    stream.write(b"334 \r\n")
                    if not stream.readline():
                        break
                    self.commands.append("AUTH RESPONSE")
                    authenticated = True
                    stream.write(b"235 2.7.0 Authenticated\r\n")
            elif verb == "MAIL":
                stream.write(b"250 Sender OK\r\n" if authenticated else b"530 Authentication required\r\n")
            elif verb == "RCPT":
                stream.write({"temporary": b"450 4.2.0 Try later\r\n", "recipient": b"550 5.1.1 Unknown recipient\r\n"}.get(self.mode, b"250 Recipient OK\r\n"))
            elif verb == "DATA":
                stream.write(b"354 End data with dot\r\n")
                while True:
                    line = stream.readline()
                    if line == b".\r\n" or not line:
                        break
                    self.message += line[1:] if line.startswith(b"..") else line
                if self.mode == "lost-ack":
                    stream.close()
                    connection.close()
                    return
                stream.write(b"250 2.0.0 Message queued\r\n")
            elif verb == "QUIT":
                stream.write(b"221 Bye\r\n")
                break
            elif verb == "RSET":
                stream.write(b"250 Reset\r\n")
            else:
                stream.write(b"500 Unknown command\r\n")
        stream.close()
        connection.close()


with tempfile.TemporaryDirectory(prefix="peopleproject-smtp-") as temporary:
    folder = pathlib.Path(temporary)
    certificate, private_key = folder / "localhost.crt", folder / "localhost.key"
    subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-keyout", str(private_key), "-out", str(certificate), "-days", "1", "-subj", "/CN=localhost", "-addext", "subjectAltName=DNS:localhost,IP:127.0.0.1"], check=True, capture_output=True)
    for mode, starttls, operation in [("success", False, "send"), ("success", True, "send"), ("success", False, "check"), ("temporary", False, "send"), ("recipient", False, "send"), ("auth", False, "send"), ("lost-ack", False, "send"), ("no-starttls", True, "send"), ("untrusted", False, "send")]:
        fixture = Fixture(certificate, private_key, mode, starttls)
        case = {"settings": {"enabled": True, "host": "localhost", "port": fixture.port, "encryption": "starttls" if starttls else "smtps", "username": "smtp-fixture-user", "password": "smtp-fixture-password", "fromAddress": "service@example.com", "fromName": "Платформа", "appUrl": "https://platform.example.com/"}, "operation": operation, "message": {"toEmail": "smtp-fixture@gmail.com", "toName": "Получатель", "subject": "Отмена мероприятия", "text": "Мероприятие отменено. Откройте кабинет.", "html": "<p>Мероприятие отменено. Откройте кабинет.</p>", "messageId": "<notification-fixture@peopleproject.invalid>"}}
        command = ["bash", "scripts/php.sh"]
        if mode != "untrusted":
            command.extend(["-d", "openssl.cafile=" + str(certificate)])
        command.append("tests/smtp-transport.php")
        process = subprocess.run(command, cwd=ROOT, input=json.dumps(case), capture_output=True, text=True, timeout=25)
        fixture.thread.join(timeout=3)
        verify(process.returncode == 0, "PHP fixture process success")
        result = json.loads(process.stdout)
        verify("smtp-fixture-password" not in process.stdout + process.stderr, "no credentials in output")
        verify(fixture.error is None, "fixture state machine")
        if mode == "success":
            verify(result == {"ok": True}, "SMTP success: " + mode + ": " + str(result) + "; commands=" + str([c.split(' ', 1)[0] for c in fixture.commands]))
            if operation == "check":
                verify(not any(c.startswith(("MAIL", "RCPT", "DATA")) for c in fixture.commands), "connection check sends no mail")
            else:
                message = email.message_from_bytes(fixture.message, policy=email.policy.default)
                verify(str(message["Subject"]) == case["message"]["subject"], "UTF-8 subject")
                verify(message["Message-ID"] == case["message"]["messageId"], "stable Message-ID")
                verify(message.get_content_type() == "multipart/alternative", "HTML and plain alternatives")
                verify(message.get_body(preferencelist=("plain",)).get_content().strip() == case["message"]["text"], "plain body")
                verify(message.get_body(preferencelist=("html",)).get_content().strip() == case["message"]["html"], "HTML body")
                verify(message["Bcc"] is None and message["X-Mailer"] is None, "no unwanted headers")
        else:
            expected = {"temporary": ("SMTP_TEMPORARY_FAILURE", True, False), "recipient": ("SMTP_RECIPIENT_REJECTED", False, False), "auth": ("SMTP_AUTH_FAILED", False, False), "lost-ack": ("SMTP_DELIVERY_UNCERTAIN", False, True), "no-starttls": ("SMTP_TEMPORARY_FAILURE", True, False), "untrusted": ("SMTP_CONNECTION_FAILED", True, False)}[mode]
            verify((result["code"], result["retryable"], result["uncertain"]) == expected, "SMTP error classification: " + mode)
            if mode in ("no-starttls", "untrusted"):
                verify(not any(c.startswith("AUTH") for c in fixture.commands), "no plaintext auth fallback")
            if mode == "lost-ack":
                verify(bool(fixture.message), "ambiguous message reached local server")

print(f"PASS: {checks} SMTP/TLS loopback checks (no external mail)")
