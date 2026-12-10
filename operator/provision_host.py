#!/usr/bin/env python3
"""Однократная регистрация отдельной ОС через уже разрешённый SSH администратора VPS."""

import argparse
import json
from pathlib import Path
import re
import shlex
import subprocess
import sys

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'host'))
from private_files import assert_private, atomic_private_json
from relay_client import RelayClient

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
token=new_token()
with store.transaction() as db:
    assert not db.execute('SELECT 1 FROM hosts WHERE id=?',(payload['id'],)).fetchone(),'host_already_exists'
    db.execute('INSERT INTO hosts(id,name,token_hash) VALUES(?,?,?)',
               (payload['id'],payload['name'],hash_token(token)))
print(json.dumps({'relayOrigin':values['CR_ORIGIN'],'hostId':payload['id'],
                 'hostName':payload['name'],'token':token,'allowWrites':False},ensure_ascii=False))
'''


def provision(target, host_id, name, output):
    """Создаёт новый host; не ротирует существующий и не повторяет SSH при неизвестном исходе.

    output должен находиться в заранее закрытой папке. Секрет идёт только по SSH
    и пишется закрытым файлом; в argv, отчёт и Git не попадает. Ошибка после SSH
    требует проверки результата, а не автоматического повторения команды.
    """
    if not re.fullmatch(r'root@[A-Za-z0-9][A-Za-z0-9.-]{0,252}', target):
        raise OSError('explicit_root_ssh_target_required')
    if not re.fullmatch(r'[A-Za-z0-9_-]{1,80}', host_id):
        raise OSError('invalid_host_id')
    if not name or len(name) > 100 or not name.isprintable():
        raise OSError('invalid_host_name')
    output = Path(output)
    if not output.is_absolute() or output.exists() or output.is_symlink():
        raise OSError('new_absolute_private_output_required')
    assert_private(output.parent, is_directory=True)
    command = ['ssh', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes',
               '-o', 'ConnectTimeout=12', target, 'python3 -c ' + shlex.quote(REMOTE)]
    try:
        result = subprocess.run(command, input=json.dumps({'id': host_id, 'name': name}),
                                text=True, encoding='utf-8', capture_output=True, timeout=45)
    except (OSError, subprocess.TimeoutExpired):
        raise OSError('provision_result_uncertain') from None
    if result.returncode:
        raise OSError('provision_failed_or_uncertain')
    try:
        value = json.loads(result.stdout)
        RelayClient(value)
        if value.get('hostId') != host_id:
            raise ValueError()
        if output.exists() or output.is_symlink():
            raise ValueError()
        atomic_private_json(output, value)
    except Exception:
        raise OSError('provision_result_uncertain') from None
    return {'hostCreated': True, 'configFile': str(output), 'secretPrinted': False}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--ssh', default='root@89.125.117.87')
    parser.add_argument('--id', required=True)
    parser.add_argument('--name', required=True)
    parser.add_argument('--output', required=True)
    args = parser.parse_args()
    print(json.dumps(provision(args.ssh, args.id, args.name, args.output), ensure_ascii=False))


if __name__ == '__main__':
    try:
        main()
    except Exception:
        print('Регистрация не подтверждена. Проверьте SSH и наличие host ID на VPS. Не повторяйте вслепую.')
        raise SystemExit(1)
