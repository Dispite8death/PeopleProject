#!/usr/bin/env python3
"""Prepare/check/send at most one technical SMTP message per each of two approved addresses.

The helper never edits SMTP, DNS, systemd or application configuration. It does
not unblock delivery. --prepare is offline; --preflight and --send are explicit
future operator actions once DNS and provider approval have been completed.
"""
import argparse
from contextlib import contextmanager
from datetime import datetime, timezone
import email.headerregistry
import fcntl
import hashlib
import ipaddress
import json
import os
from pathlib import Path
import re
import shlex
import socket
import stat
import subprocess
import tempfile
import uuid

SENDER = 'notifications@delodrug.ru'
DOMAIN = 'delodrug.ru'
HOSTNAME = 'mail.delodrug.ru'
PUBLIC_IP = '201.51.25.3'
SERVICE = 'peopleproject-smtp.service'
QUARANTINE = '/var/lib/peopleproject-smtp/quarantine/synthetic-smoke-20261124'
TERMINAL = {'accepted', 'uncertain', 'rejected'}


class Problem(Exception):
    pass


def now():
    return datetime.now(timezone.utc).isoformat()


def safe_parent(path, owner=0):
    info = path.parent.lstat()
    if not stat.S_ISDIR(info.st_mode) or info.st_uid != owner or stat.S_IMODE(info.st_mode) != 0o700:
        raise Problem('PRIVATE_PARENT_REQUIRED')


def read_private(path, owner=0):
    safe_parent(path, owner)
    descriptor = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC)
    try:
        info = os.fstat(descriptor)
        if not stat.S_ISREG(info.st_mode) or info.st_uid != owner or stat.S_IMODE(info.st_mode) != 0o600:
            raise Problem('ROOT_ONLY_FILE_REQUIRED')
        with os.fdopen(descriptor, 'r', encoding='utf-8', closefd=False) as stream:
            content = stream.read(65537)
        if len(content) > 65536:
            raise Problem('PRIVATE_FILE_TOO_LARGE')
        return json.loads(content)
    finally:
        os.close(descriptor)


def atomic_private(path, value, owner=0):
    safe_parent(path, owner)
    if path.exists() or path.is_symlink():
        read_private(path, owner)
    descriptor, temporary = tempfile.mkstemp(prefix='.' + path.name + '.', dir=path.parent)
    try:
        os.fchmod(descriptor, 0o600)
        with os.fdopen(descriptor, 'w', encoding='utf-8') as output:
            json.dump(value, output, ensure_ascii=False, indent=2)
            output.write('\n')
            output.flush()
            os.fsync(output.fileno())
        os.replace(temporary, path)
        parent = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
        try:
            os.fsync(parent)
        finally:
            os.close(parent)
    finally:
        if os.path.exists(temporary):
            os.unlink(temporary)


class Store:
    def __init__(self, path, owner=0):
        self.path, self.owner = path, owner

    @contextmanager
    def locked(self):
        safe_parent(self.path, self.owner)
        # Stable inode: the JSON itself is replaced atomically and must not be the lock.
        lock = self.path.with_suffix(self.path.suffix + '.lock')
        descriptor = os.open(lock, os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW | os.O_CLOEXEC, 0o600)
        try:
            info = os.fstat(descriptor)
            if not stat.S_ISREG(info.st_mode) or info.st_uid != self.owner or stat.S_IMODE(info.st_mode) != 0o600:
                raise Problem('ROOT_ONLY_LOCK_REQUIRED')
            try:
                fcntl.flock(descriptor, fcntl.LOCK_EX | fcntl.LOCK_NB)
            except BlockingIOError:
                raise Problem('ANOTHER_TEST_HELPER_IS_RUNNING') from None
            yield
        finally:
            os.close(descriptor)

    def load(self):
        return read_private(self.path, self.owner)

    def save(self, state):
        atomic_private(self.path, state, self.owner)


def recipients(value):
    if not isinstance(value, list) or len(value) != 2:
        raise Problem('EXACTLY_TWO_ADDRESSES_REQUIRED')
    normalized = []
    for item in value:
        if not isinstance(item, str) or not item.isascii() or len(item) > 254 or re.search(r'[\x00-\x20\x7f]', item):
            raise Problem('INVALID_APPROVED_ADDRESS')
        try:
            parsed = email.headerregistry.Address(addr_spec=item)
        except (ValueError, IndexError):
            raise Problem('INVALID_APPROVED_ADDRESS') from None
        if not parsed.username or not parsed.domain or parsed.addr_spec != item or '.' not in parsed.domain:
            raise Problem('INVALID_APPROVED_ADDRESS')
        normalized.append(parsed.username + '@' + parsed.domain.lower())
    if normalized[0].casefold() == normalized[1].casefold():
        raise Problem('TWO_DISTINCT_ADDRESSES_REQUIRED')
    return normalized


def binding_for(addresses):
    value = {'sender': SENDER, 'recipients': addresses, 'smtp': '127.0.0.1:2525'}
    digest = hashlib.sha256(json.dumps(value, sort_keys=True, separators=(',', ':')).encode()).hexdigest()
    return value, digest


def new_state(addresses):
    binding, digest = binding_for(addresses)
    batch = uuid.uuid4().hex
    return {'schema': 1, 'batchId': batch, 'binding': binding, 'bindingSha256': digest, 'createdAtUtc': now(), 'syntheticQuarantinePath': QUARANTINE,
            'entries': [{'index': index + 1, 'messageId': f'<delodrug-live-{batch}-{index + 1}@{DOMAIN}>',
                         'status': 'pending', 'attempts': 0} for index in range(2)]}


def validate_state(state, addresses):
    binding, digest = binding_for(addresses)
    if type(state.get('schema')) is not int or state.get('schema') != 1 or state.get('binding') != binding or state.get('bindingSha256') != digest:
        raise Problem('STATE_RECIPIENT_OR_SENDER_MISMATCH')
    if state.get('syntheticQuarantinePath') != QUARANTINE:
        raise Problem('STATE_QUARANTINE_PATH_MISMATCH')
    batch = state.get('batchId', '')
    if re.fullmatch(r'[a-f0-9]{32}', batch) is None or len(state.get('entries', [])) != 2:
        raise Problem('INVALID_TEST_STATE')
    for index, entry in enumerate(state['entries']):
        if type(entry.get('index')) is not int or entry.get('index') != index + 1 or entry.get('messageId') != f'<delodrug-live-{batch}-{index + 1}@{DOMAIN}>' or entry.get('status') not in TERMINAL | {'pending', 'prepared'}:
            raise Problem('INVALID_TEST_STATE')
        if type(entry.get('attempts')) is not int or entry.get('attempts') not in [0, 1] or (entry['status'] == 'pending') != (entry['attempts'] == 0):
            raise Problem('INVALID_TEST_STATE')


def recover_prepared(state, store):
    changed = False
    for entry in state['entries']:
        if entry['status'] == 'prepared':
            entry.update(status='uncertain', resultCode='INTERRUPTED_AFTER_PREPARE', finishedAtUtc=now())
            changed = True
    if changed:
        store.save(state)


def summary(state):
    return {'batchId': state['batchId'], 'bindingSha256': state['bindingSha256'],
            'results': [{key: entry[key] for key in ['index', 'messageId', 'status', 'attempts', 'resultCode'] if key in entry} for entry in state['entries']],
            'acceptedMeans': 'SMTP acknowledgement, not inbox delivery', 'configurationChanged': False}


def approval_template(state):
    return {'batchId': state['batchId'], 'bindingSha256': state['bindingSha256'],
            'syntheticQuarantinePath': state['syntheticQuarantinePath'],
            'providerPort25Approved': False, 'providerApprovalReference': '', 'externalNetworkApproved': False}


def run_local(command, timeout=15, data=None):
    try:
        process = subprocess.run(command, input=data, text=True, capture_output=True, timeout=timeout)
    except (OSError, subprocess.TimeoutExpired):
        raise Problem('LOCAL_COMMAND_FAILED') from None
    if process.returncode:
        raise Problem('LOCAL_COMMAND_FAILED')
    return process.stdout.strip()


def dns_records(name, kind):
    raw = run_local(['dig', name, kind, '+time=3', '+tries=1', '+noall', '+comments', '+answer'], timeout=5)
    if 'status: NOERROR' not in raw:
        raise Problem('DNS_NOT_READY')
    records = []
    for line in raw.splitlines():
        fields = line.split(None, 4)
        if len(fields) == 5 and fields[2] == 'IN' and fields[3] == kind:
            records.append(''.join(shlex.split(fields[4])) if kind == 'TXT' else fields[4].rstrip('.'))
    return records


def txt_tags(value):
    tags = {}
    for part in value.split(';'):
        if '=' in part:
            key, item = part.strip().split('=', 1)
            if key.lower() in tags:
                raise Problem('DUPLICATE_DNS_TAG')
            tags[key.lower()] = item.strip()
    return tags


def check_dns(proposal):
    if PUBLIC_IP not in dns_records(DOMAIN, 'A') or PUBLIC_IP not in dns_records(HOSTNAME, 'A'):
        raise Problem('DNS_ADDRESS_MISMATCH')
    if dns_records(HOSTNAME, 'AAAA'):
        raise Problem('UNREVIEWED_SMTP_IPV6_RECORD')
    spf = [record for record in dns_records(DOMAIN, 'TXT') if record.lower().startswith('v=spf1')]
    # Conservative check for this known configuration. A first positive ip4 match
    # authorizes this sender before any include/all mechanism can change the result.
    if len(spf) != 1 or len(spf[0].split()) < 2 or spf[0].split()[0].lower() != 'v=spf1' or not spf[0].split()[1].startswith(('ip4:', '+ip4:')):
        raise Problem('EXPLICIT_FIRST_SPF_IP4_REQUIRED')
    try:
        if ipaddress.ip_address(PUBLIC_IP) not in ipaddress.ip_network(spf[0].split()[1].lstrip('+')[4:], strict=False):
            raise Problem('SPF_ADDRESS_NOT_AUTHORIZED')
    except ValueError:
        raise Problem('SPF_ADDRESS_NOT_AUTHORIZED') from None
    selector = proposal['selector']
    expected = next(item['value'] for item in proposal['records'] if item['name'] == f'{selector}._domainkey.{DOMAIN}')
    dkim = dns_records(f'{selector}._domainkey.{DOMAIN}', 'TXT')
    key = lambda record: re.sub(r'\s+', '', txt_tags(record).get('p', ''))
    if len(dkim) != 1 or key(dkim[0]) != key(expected) or txt_tags(dkim[0]).get('v') != 'DKIM1':
        raise Problem('PUBLISHED_DKIM_KEY_MISMATCH')
    pem = run_local(['openssl', 'pkey', '-in', '/etc/peopleproject/smtp/dkim.private.key', '-pubout'])
    public_key = ''.join(line for line in pem.splitlines() if not line.startswith('---'))
    if public_key != key(expected):
        raise Problem('LOCAL_DKIM_KEY_MISMATCH')
    dmarc = [txt_tags(record) for record in dns_records('_dmarc.' + DOMAIN, 'TXT') if record.startswith('v=DMARC1;')]
    if len(dmarc) != 1 or dmarc[0].get('p') not in ['none', 'quarantine', 'reject']:
        raise Problem('DMARC_NOT_READY')
    reverse = '.'.join(reversed(PUBLIC_IP.split('.'))) + '.in-addr.arpa'
    if HOSTNAME not in dns_records(reverse, 'PTR'):
        raise Problem('PTR_MISMATCH')


def queue_message_ids(folder, owner=None):
    result = []
    for path in folder.iterdir():
        if path.name.startswith('.'):
            continue
        if path.is_symlink():
            raise Problem('UNREVIEWED_SMTP_QUEUE_FILE')
        if not path.is_file():
            continue
        info = path.stat()
        if owner is not None and (info.st_uid != owner or stat.S_IMODE(info.st_mode) != 0o600):
            raise Problem('ROOT_ONLY_QUARANTINE_REQUIRED')
        data = path.read_bytes()
        if len(data) < 4:
            raise Problem('UNREVIEWED_SMTP_QUEUE_FILE')
        offset = int.from_bytes(data[:4], 'big') + 4
        if offset > len(data):
            raise Problem('UNREVIEWED_SMTP_QUEUE_FILE')
        headers = data[offset:].split(b'\r\n\r\n', 1)[0]
        found = re.findall(rb'^Message-ID:[ \t]*(<[^\r\n>]+>)[ \t]*\r?$', headers, re.M | re.I)
        if len(found) != 1:
            raise Problem('UNREVIEWED_SMTP_QUEUE_FILE')
        result.append(found[0].decode('ascii'))
    return result


def check_quarantine(base, queue, state, approval):
    smoke = read_private(base / 'smoke.json')
    original = smoke['messageId']
    archive = Path(approval.get('syntheticQuarantinePath', ''))
    if str(archive) != state['syntheticQuarantinePath']:
        raise Problem('APPROVAL_QUARANTINE_PATH_MISMATCH')
    if not archive.is_absolute() or not archive.is_dir() or archive.is_symlink():
        raise Problem('SYNTHETIC_QUARANTINE_REQUIRED')
    info = archive.stat()
    if info.st_uid != 0 or stat.S_IMODE(info.st_mode) != 0o700:
        raise Problem('ROOT_ONLY_QUARANTINE_REQUIRED')
    if original not in queue_message_ids(archive, owner=0):
        raise Problem('SYNTHETIC_MESSAGE_NOT_QUARANTINED')
    allowed = {entry['messageId'] for entry in state['entries'] if entry['status'] == 'accepted'}
    active = queue_message_ids(queue)
    if len(active) != len(set(active)) or any(message not in allowed for message in active):
        raise Problem('UNREVIEWED_MESSAGE_IN_ACTIVE_QUEUE')


def tcp25_probe(addresses):
    for domain in sorted({address.rsplit('@', 1)[1] for address in addresses}):
        records = dns_records(domain, 'MX')
        try:
            exchanges = sorted((int(value.split()[0]), value.split()[1]) for value in records)
        except (ValueError, IndexError):
            raise Problem('RECIPIENT_MX_NOT_READY') from None
        passed = False
        for _, hostname in exchanges[:2]:
            if hostname == '.':
                continue
            for ip in dns_records(hostname, 'A')[:2]:
                try:
                    if not ipaddress.ip_address(ip).is_global:
                        continue
                    with socket.socket(socket.AF_INET) as connection:
                        connection.settimeout(4)
                        connection.connect((ip, 25))
                        passed = connection.recv(1024).startswith(b'220')
                    if passed:
                        break
                except OSError:
                    pass
            if passed:
                break
        if not passed:
            raise Problem('PROVIDER_PORT25_NOT_VERIFIED')


PHP_BRIDGE = r'''
require '/srv/peopleproject/app/app/backend/mail-transport.php';
$payload=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
$settings=json_decode(file_get_contents('/etc/peopleproject/smtp/client-mail.json'),true,512,JSON_THROW_ON_ERROR);
if ($settings['enabled']!==false || $settings['fromAddress']!=='notifications@delodrug.ru' || $settings['host']!=='127.0.0.1' || $settings['port']!==2525) exit(2);
$settings['enabled']=true;
try {
  $transport=new SmtpMailTransport($settings);
  if($payload['action']==='check') $transport->checkConnection();
  else {
    $rendered=mail_render_notification(['title'=>'Проверка почтовых уведомлений','text'=>'Одно техническое письмо для проверки уведомлений платформы «Делодруг».'],[], $settings);
    $transport->send($rendered+['toEmail'=>$payload['recipient'],'toName'=>'','messageId'=>$payload['messageId']]);
  }
  echo json_encode(['ok'=>true]);
} catch(MailDeliveryException $error) {
  echo json_encode(['ok'=>false,'code'=>$error->codeKey,'uncertain'=>$error->uncertain,'retryable'=>$error->retryable]);
}
'''


def php_call(payload):
    try:
        output = run_local(['php', '-r', PHP_BRIDGE], timeout=60, data=json.dumps(payload))
        result = json.loads(output)
        if result.get('ok') is not True and (result.get('ok') is not False or re.fullmatch(r'[A-Z0-9_]{1,80}', result.get('code', '')) is None):
            raise ValueError()
        return result
    except (Problem, ValueError, TypeError):
        return {'ok': False, 'code': 'SMTP_BRIDGE_RESULT_UNKNOWN', 'uncertain': True}


def check_policy(policy, runtime_policy, client, addresses):
    if policy != runtime_policy:
        raise Problem('SMTP_POLICY_RESTART_REQUIRED')
    if any(policy.get(key) != client.get(key) for key in ['username', 'password', 'fromAddress']) or policy.get('fromAddress') != SENDER:
        raise Problem('SMTP_POLICY_CLIENT_MISMATCH')
    approved = recipients(policy.get('allowedRecipients'))
    if {address.casefold() for address in approved} != {address.casefold() for address in addresses}:
        raise Problem('SMTP_RECIPIENT_POLICY_MISMATCH')


def offline_guard(base, state):
    approval = read_private(base / 'live-test-approval.json')
    if approval.get('batchId') != state['batchId'] or approval.get('bindingSha256') != state['bindingSha256']:
        raise Problem('APPROVAL_BATCH_MISMATCH')
    main = json.loads(Path('/etc/peopleproject/config.json').read_text())
    if main.get('mail', {}).get('enabled', False) is not False:
        raise Problem('MAIN_APPLICATION_MAIL_MUST_STAY_DISABLED')
    client = read_private(base / 'client-mail.json')
    if client.get('enabled') is not False or client.get('fromAddress') != SENDER or client.get('host') != '127.0.0.1' or client.get('port') != 2525:
        raise Problem('UNEXPECTED_TEST_SMTP_SETTINGS')
    runtime = Path('/run/peopleproject-smtp/config')
    source_policy = read_private(base / 'policy.json')
    credential = Path('/run/credentials/peopleproject-smtp.service/policy.json')
    if (runtime / 'peopleproject.json').resolve() != credential.resolve():
        raise Problem('SMTP_RUNTIME_CREDENTIAL_PATH_MISMATCH')
    runtime_policy = json.loads(credential.read_text())
    check_policy(source_policy, runtime_policy, client, state['binding']['recipients'])
    check_quarantine(base, Path('/var/lib/peopleproject-smtp/queue'), state, approval)
    return approval


def readiness(base, state):
    try:
        verified = datetime.fromisoformat(state['syntheticVerifiedAtUtc'])
        if verified.tzinfo is None:
            raise ValueError()
    except (KeyError, TypeError, ValueError):
        raise Problem('COMPLETE_OFFLINE_PREPARE_FIRST') from None
    approval = offline_guard(base, state)
    if approval.get('providerPort25Approved') is not True or not approval.get('providerApprovalReference'):
        raise Problem('ROOT_PROVIDER_PORT25_CONFIRMATION_REQUIRED')
    if approval.get('externalNetworkApproved') is not True:
        raise Problem('ROOT_EXTERNAL_NETWORK_APPROVAL_REQUIRED')
    runtime = Path('/run/peopleproject-smtp/config')
    outbound = (runtime / 'outbound.ini').read_text()
    assignments = re.findall(r'^\s*disabled\s*=\s*([^;\r\n]*)', outbound, re.M | re.I)
    if [value.strip().lower() for value in assignments] != ['false'] or any((runtime / ('outbound.' + extension)).exists() for extension in ['json', 'yaml', 'yml']):
        raise Problem('SMTP_OUTBOUND_NOT_READY')
    if run_local(['systemctl', 'is-active', SERVICE]) != 'active':
        raise Problem('SMTP_SERVICE_NOT_READY')
    if run_local(['systemctl', 'show', SERVICE, '-p', 'IPAddressDeny', '--value']):
        raise Problem('SMTP_SERVICE_EGRESS_STILL_BLOCKED')
    proposal = read_private(base / 'dns-proposal.json')
    check_dns(proposal)
    tcp25_probe(state['binding']['recipients'])
    if php_call({'action': 'check'}).get('ok') is not True:
        raise Problem('LOCAL_SMTP_TLS_AUTH_NOT_READY')


def send_remaining(state, store, transport=php_call, preflight=None):
    if any(entry['status'] in ['uncertain', 'rejected'] for entry in state['entries']):
        raise Problem('MANUAL_RESULT_REVIEW_REQUIRED')
    pending = [entry for entry in state['entries'] if entry['status'] == 'pending']
    if not pending:
        return
    if preflight is None:
        raise Problem('READINESS_GUARD_REQUIRED')
    preflight()
    for entry in pending:
        entry.update(status='prepared', attempts=1, preparedAtUtc=now())
        store.save(state)  # Durable before the one permitted network attempt.
        try:
            result = transport({'action': 'send', 'recipient': state['binding']['recipients'][entry['index'] - 1], 'messageId': entry['messageId']})
        except BaseException:
            result = {'ok': False, 'code': 'INTERRUPTED_SEND', 'uncertain': True}
        if result.get('ok') is True:
            entry.update(status='accepted', resultCode='SMTP_ACCEPTED')
        else:
            entry.update(status='uncertain' if result.get('uncertain', True) else 'rejected', resultCode=result.get('code', 'SMTP_RESULT_UNKNOWN'))
        entry['finishedAtUtc'] = now()
        store.save(state)
        if entry['status'] != 'accepted':
            raise Problem('MANUAL_RESULT_REVIEW_REQUIRED')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['status', 'prepare', 'offline-check', 'preflight', 'send'], nargs='?', default='status')
    parser.add_argument('--recipients-json', type=Path, default=Path('/etc/peopleproject/smtp/live-test-recipients.json'))
    parser.add_argument('--confirm-two-messages', action='store_true')
    arguments = parser.parse_args()
    if os.geteuid() != 0:
        raise Problem('ROOT_REQUIRED')
    base = Path('/etc/peopleproject/smtp')
    store = Store(base / 'live-test-state.json')
    with store.locked():
        if arguments.action == 'status' and not store.path.exists():
            print(json.dumps({'prepared': False, 'messagesSentByHelper': 0}))
            return
        addresses = recipients(read_private(arguments.recipients_json))
        if not store.path.exists():
            if arguments.action != 'prepare':
                raise Problem('RUN_OFFLINE_PREPARE_FIRST')
            store.save(new_state(addresses))
        state = store.load()
        validate_state(state, addresses)
        recover_prepared(state, store)
        if arguments.action == 'prepare':
            # Verify the old synthetic message is isolated BEFORE an operator ever
            # unpauses the common SMTP service. This phase has no network calls.
            check_quarantine(base, Path('/var/lib/peopleproject-smtp/queue'), state, {'syntheticQuarantinePath': state['syntheticQuarantinePath']})
            if not (base / 'live-test-approval.json').exists():
                atomic_private(base / 'live-test-approval.json', approval_template(state))
            offline_guard(base, state)
            state['syntheticVerifiedAtUtc'] = now()
            store.save(state)
        if arguments.action == 'offline-check':
            offline_guard(base, state)
        if arguments.action == 'preflight':
            readiness(base, state)
            state['lastPreflightAtUtc'] = now()
            store.save(state)
        if arguments.action == 'send':
            if not arguments.confirm_two_messages:
                raise Problem('EXPLICIT_SEND_FLAG_REQUIRED')
            send_remaining(state, store, preflight=lambda: readiness(base, state))
        output = summary(state)
        output['action'] = arguments.action
        if arguments.action in ['prepare', 'offline-check']:
            output['offlineChecksPassed'] = True
            approval = read_private(base / 'live-test-approval.json')
            output['providerPort25Approved'] = approval.get('providerPort25Approved') is True
            output['externalNetworkApproved'] = approval.get('externalNetworkApproved') is True
            output['dnsQueriesPerformed'] = False
        print(json.dumps(output, ensure_ascii=False, indent=2))


if __name__ == '__main__':
    try:
        main()
    except Problem as error:
        print(json.dumps({'ok': False, 'code': str(error)}))
        raise SystemExit(1)
    except (Exception, KeyboardInterrupt):
        print(json.dumps({'ok': False, 'code': 'UNEXPECTED_LOCAL_TEST_ERROR'}))
        raise SystemExit(1)
