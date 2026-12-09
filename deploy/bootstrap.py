"""Создаёт приватные файлы первичного доступа; никогда не печатает токены."""
import argparse
from datetime import datetime, timezone
import hashlib
import json
import os
from pathlib import Path
import secrets
import shlex
import subprocess

ROOT = Path(__file__).resolve().parents[1]
SSH = ['ssh', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes',
       '-o', 'ConnectTimeout=12', '-o', 'ConnectionAttempts=1', 'root@89.125.117.87']
REMOTE = r'''
import json,pathlib,sqlite3,subprocess,sys,time
options=json.load(sys.stdin)
state=pathlib.Path('/var/lib/codex-remote')
assert state.is_dir() and not state.is_symlink()
assert options['mode'] in ('prepare','renew') and 5<=options['minutes']<=120
name=options['name']
assert len(name)<100 and all(c.isalnum() or c in '-.' for c in name)
prefix=['runuser','-u','codexremote','--','env','CR_STATE='+str(state),
 'CR_ORIGIN=https://codex.delodrug.ru','PYTHONDONTWRITEBYTECODE=1','/usr/bin/python3',
 '/opt/codex-remote/current/server/admin.py']
setup=state/name
assert not setup.exists() and not setup.is_symlink()
result=subprocess.run(prefix+['setup-link','--minutes',str(options['minutes']),'--output',str(setup)],
 capture_output=True,text=True,timeout=20)
if result.returncode: raise RuntimeError('owner_exists_or_bootstrap_creation_failed')
host=state/'nicolake-desktop.json'
if options['mode']=='prepare':
 assert not host.exists() and not host.is_symlink()
 result=subprocess.run(prefix+['add-host','--id','nicolake-desktop','--name','Домашний ПК',
  '--output',str(host)],capture_output=True,text=True,timeout=20)
 if result.returncode: raise RuntimeError('host_exists_or_creation_failed')
db=sqlite3.connect('file:'+str(state/'service.sqlite3')+'?mode=ro',uri=True)
assert db.execute('SELECT COUNT(*) FROM owner').fetchone()[0]==0
assert db.execute('SELECT COUNT(*) FROM setup WHERE expires>?',(time.time(),)).fetchone()[0]==1
db.close()
print(json.dumps({'liveBootstrapPrepared':True,'minutes':options['minutes'],
 'ownerNotReset':True,'hostPrepared':options['mode']=='prepare'}))
'''

CLEANUP = r'''
import hashlib,json,pathlib,pwd,re,stat,sys
copies=json.load(sys.stdin)
assert 1<=len(copies)<=2
base=pathlib.Path('/var/lib/codex-remote')
assert base.is_dir() and not base.is_symlink()
owner=pwd.getpwnam('codexremote').pw_uid
checked=[]
for name,expected in copies.items():
 assert name=='nicolake-desktop.json' or re.fullmatch(r'owner-setup-\d{8}-\d{6}-[0-9a-f]{8}\.txt',name)
 assert re.fullmatch(r'[0-9a-f]{64}',expected)
 path=base/name
 assert path.is_file() and not path.is_symlink()
 info=path.stat()
 assert info.st_uid==owner and stat.S_IMODE(info.st_mode)==0o600 and info.st_nlink==1
 assert hashlib.sha256(path.read_bytes()).hexdigest()==expected
 checked.append(path)
for path in checked: path.unlink()
print(json.dumps({'serverPlaintextCopiesRemoved':len(checked),'localPrivateCopiesPreserved':True}))
'''


def private_directory():
    """Не следует ссылкам и ограничивает доступ к локальным личным настройкам."""
    state = ROOT / 'state'
    target = state / 'deployment-private'
    for path in (state, target):
        if path.is_symlink():
            raise ValueError('Приватная папка не может быть ссылкой.')
        path.mkdir(exist_ok=True, mode=0o700)
        path.chmod(0o700)
    return target


def cleanup_server_copies(target, names):
    """Удаляет только новые временные копии после совпадения SHA локальных файлов."""
    copies = {}
    for name in names:
        path = target / name
        if path.is_symlink() or not path.is_file():
            raise ValueError('Нет защищённой локальной копии.')
        copies[name] = hashlib.sha256(path.read_bytes()).hexdigest()
    result = subprocess.run(SSH + ['python3 -c ' + shlex.quote(CLEANUP)],
                            input=json.dumps(copies), capture_output=True, text=True, timeout=30)
    if result.returncode:
        raise RuntimeError('Не удалось проверить/убрать временные серверные копии.')
    return json.loads(result.stdout)


def main():
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('mode', choices=('prepare', 'renew'))
    parser.add_argument('--minutes', type=int, default=120)
    args = parser.parse_args()
    if not 5 <= args.minutes <= 120:
        raise ValueError('Срок должен быть от5до120минут.')
    name = 'owner-setup-' + datetime.now(timezone.utc).strftime('%Y%m%d-%H%M%S-')
    name += secrets.token_hex(4) + '.txt'
    target = private_directory()
    options = {'mode': args.mode, 'minutes': args.minutes, 'name': name}
    result = subprocess.run(SSH + ['python3 -c ' + shlex.quote(REMOTE)],
                            input=json.dumps(options), capture_output=True, text=True, timeout=60)
    if result.returncode:
        error = target / 'bootstrap-error.log'
        error.write_text((result.stdout + '\n' + result.stderr)[-65536:])
        error.chmod(0o600)
        print(json.dumps({'bootstrapFailed': True, 'detailsFile': str(error)}))
        raise SystemExit(result.returncode)
    report = json.loads(result.stdout)
    names = [name] + (['nicolake-desktop.json'] if args.mode == 'prepare' else [])
    for filename in names:
        path = target / filename
        if path.exists() or path.is_symlink():
            raise ValueError('Перезапись локальных секретов запрещена.')
        command = ['scp', '-q', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes',
                   '-o', 'ConnectTimeout=12', 'root@89.125.117.87:/var/lib/codex-remote/' + filename,
                   str(path)]
        transfer = subprocess.run(command, capture_output=True, text=True, timeout=30)
        if transfer.returncode:
            raise RuntimeError('Не удалось перенести приватный файл.')
        path.chmod(0o600)
    report.update(cleanup_server_copies(target, names))
    report['setupFile'] = str(target / name)
    if args.mode == 'prepare':
        report['hostFile'] = str(target / 'nicolake-desktop.json')
    (target / 'bootstrap-report.json').write_text(json.dumps(report, indent=2) + '\n')
    (target / 'bootstrap-report.json').chmod(0o600)
    print(json.dumps(report))


if __name__ == '__main__':
    main()
