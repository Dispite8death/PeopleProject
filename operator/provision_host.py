#!/usr/bin/env python3
"""Однократная регистрация отдельной ОС через уже разрешённый SSH администратора VPS."""

import argparse
import hashlib
import json
import os
import secrets
from pathlib import Path
import re
import shlex
import subprocess
import sys

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'host'))
from private_files import assert_private, atomic_private_json
from relay_client import RelayClient, private_json

REMOTE = r'''
import json,os,pathlib,pwd,re,sys
payload=json.load(sys.stdin)
assert os.geteuid()==0
assert re.fullmatch(r'[A-Za-z0-9_-]{1,80}',payload['id'])
assert isinstance(payload['name'],str) and 0<len(payload['name'])<=100 and payload['name'].isprintable()
base=pathlib.Path('/opt/codex-remote/current')
assert base.is_dir() and (base/'server/admin.py').is_file()
state=pathlib.Path('/var/lib/codex-remote')
assert (state/'service.sqlite3').is_file() and not state.is_symlink()
values={}
for line in pathlib.Path('/etc/codex-remote/service.env').read_text().splitlines():
    key,sep,value=line.partition('=')
    if sep and key in ('CR_ORIGIN','CR_STATE'):values[key]=value
assert values.get('CR_STATE')==str(state) and values.get('CR_ORIGIN','').startswith('https://')
user=pwd.getpwnam('codexremote')
os.initgroups(user.pw_name,user.pw_gid)
os.setgid(user.pw_gid);os.setuid(user.pw_uid)
sys.path.insert(0,str(base/'server'))
from store import Store
from security import new_token,hash_token
store=Store(state)
if 'tokenHash' in payload:
    digest=payload['tokenHash']
    if not re.fullmatch(r'[a-f0-9]{64}',digest) or values['CR_ORIGIN']!=payload['origin']:
        raise ValueError('invalid_registration_request')
    with store.transaction() as db:
        row=db.execute('SELECT token_hash FROM hosts WHERE id=?',(payload['id'],)).fetchone()
        if row is None:
            db.execute('INSERT INTO hosts(id,name,token_hash) VALUES(?,?,?)',
                       (payload['id'],payload['name'],digest))
        elif row[0]!=digest:
            raise ValueError('host_id_conflict')
    print(json.dumps({'hostId':payload['id'],'registered':True,'created':row is None}))
    sys.exit(0)
token=new_token()
with store.transaction() as db:
    assert not db.execute('SELECT 1 FROM hosts WHERE id=?',(payload['id'],)).fetchone(),'host_already_exists'
    db.execute('INSERT INTO hosts(id,name,token_hash) VALUES(?,?,?)',
               (payload['id'],payload['name'],hash_token(token)))
print(json.dumps({'relayOrigin':values['CR_ORIGIN'],'hostId':payload['id'],
                 'hostName':payload['name'],'token':token,'allowWrites':False},ensure_ascii=False))
'''


def validate_identity(host_id, name):
    """Проверяет имя и идентификатор отдельной ОС перед подготовкой или регистрацией."""
    if not isinstance(host_id, str) or not re.fullmatch(r'[A-Za-z0-9_-]{1,80}', host_id):
        raise OSError('invalid_host_id')
    if not isinstance(name, str) or not 0 < len(name) <= 100 or not name.isprintable():
        raise OSError('invalid_host_name')


def new_path(output):
    """Возвращает свободное имя в существующем каталоге с проверенными правами."""
    path = Path(output)
    if not path.is_absolute() or path.exists() or path.is_symlink():
        raise OSError('new_absolute_private_output_required')
    assert_private(path.parent, is_directory=True)
    return path


def save_new(output, value):
    """Публикует полностью записанный защищённый файл без замены при одновременной настройке."""
    temp = output.with_name('.enroll-' + secrets.token_hex(16) + '.tmp')
    atomic_private_json(temp, value)
    try:
        os.link(temp, output)
    finally:
        temp.unlink()


def prepare_local(output, host_id, name, origin):
    """Создаёт локальный ключ и файл для Setup. На сервере ничего не меняет."""
    validate_identity(host_id, name)
    output = new_path(output)
    value = {'relayOrigin': origin, 'hostId': host_id, 'hostName': name,
             'token': secrets.token_urlsafe(32), 'allowWrites': False}
    client = RelayClient(value)
    value['relayOrigin'] = client.origin
    save_new(output, value)
    return {'configFile': str(output), 'requiresRegistration': True}


def request_host(target, payload):
    """Одно обращение по уже доверенному административному SSH. Закрывает вывод при ошибке."""
    if not re.fullmatch(r'root@[A-Za-z0-9][A-Za-z0-9.-]{0,252}', target):
        raise OSError('explicit_root_ssh_target_required')
    command = ['ssh', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes',
               '-o', 'ConnectTimeout=12', target, 'python3 -c ' + shlex.quote(REMOTE)]
    try:
        result = subprocess.run(command, input=json.dumps(payload),
                                text=True, encoding='utf-8', capture_output=True, timeout=45)
    except (OSError, subprocess.TimeoutExpired):
        raise OSError('provision_result_uncertain') from None
    if result.returncode:
        raise OSError('provision_failed_or_uncertain')
    return result


def register_local(target, source):
    """Регистрирует закреплённый origin, ID и SHA256. Исходный токен остаётся у владельца."""
    source = Path(source)
    if not source.is_absolute():
        raise OSError('absolute_import_path_required')
    assert_private(source.parent, is_directory=True)
    value = private_json(source)
    client = RelayClient(value)
    validate_identity(client.host_id, value.get('hostName'))
    digest = hashlib.sha256(client.token.encode('ascii')).hexdigest()
    result = request_host(target, {'id': client.host_id, 'name': value['hostName'],
                                   'origin': client.origin, 'tokenHash': digest})
    receipt = json.loads(result.stdout)
    if receipt.get('registered') is not True or receipt.get('hostId') != client.host_id:
        raise OSError('provision_result_uncertain')
    return {'registered': True, 'hostId': client.host_id}


def provision(target, host_id, name, output):
    """Создаёт новый host по прежней схеме. Полученный от VPS секрет сохраняет один раз."""
    validate_identity(host_id, name)
    output = new_path(output)
    result = request_host(target, {'id': host_id, 'name': name})
    try:
        value = json.loads(result.stdout)
        RelayClient(value)
        if value.get('hostId') != host_id:
            raise ValueError()
        save_new(output, value)
    except Exception:
        raise OSError('provision_result_uncertain') from None
    return {'hostCreated': True, 'configFile': str(output), 'secretPrinted': False}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--ssh', default='root@89.125.117.87')
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument('--prepare-local', action='store_true', help='Подготовить ключ на этом ПК')
    mode.add_argument('--register-local', action='store_true', help='Зарегистрировать ключ из закрытого файла')
    parser.add_argument('--origin', help='HTTPS-адрес панели для локальной подготовки')
    parser.add_argument('--id')
    parser.add_argument('--name')
    parser.add_argument('--output', required=True)
    args = parser.parse_args()
    if args.prepare_local:
        if not args.origin or not args.id or not args.name:
            parser.error('--prepare-local требует --origin, --id и --name')
        result = prepare_local(args.output, args.id, args.name, args.origin)
    elif args.register_local:
        result = register_local(args.ssh, args.output)
    else:
        if not args.id or not args.name:
            parser.error('Укажите --id и --name')
        result = provision(args.ssh, args.id, args.name, args.output)
    print(json.dumps(result, ensure_ascii=False))


if __name__ == '__main__':
    try:
        main()
    except Exception:
        print('Регистрация не подтверждена. Проверьте SSH и наличие host ID на VPS. Не повторяйте вслепую.')
        raise SystemExit(1)
