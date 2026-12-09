"""Локальная административная CLI: bootstrap/хосты только через защищённый доступ к VPS."""
import argparse
import json
import os
from pathlib import Path
import re
import time
from config import Config
from store import Store
from security import new_token,hash_token


def protected_write(path,data):
    path = Path(path)
    if path.is_symlink() or path.exists():
        raise ValueError('Файл уже существует; перезапись секретов запрещена.')
    path.parent.mkdir(parents=True,exist_ok=True,mode=0o700)
    descriptor = os.open(path,os.O_CREAT|os.O_EXCL|os.O_WRONLY,0o600)
    with os.fdopen(descriptor,'w') as output:
        output.write(data)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest='command',required=True)
    setup = commands.add_parser('setup-link')
    setup.add_argument('--output',required=True)
    setup.add_argument('--minutes',type=int,default=30)
    host = commands.add_parser('add-host')
    host.add_argument('--id',required=True)
    host.add_argument('--name',required=True)
    host.add_argument('--output',required=True)
    args = parser.parse_args()
    config = Config.environment()
    store = Store(config.state)
    token = new_token()
    if args.command == 'setup-link':
        if store.owner_exists() or not 5<=args.minutes<=120:
            raise ValueError('Владелец уже настроен или некорректный срок.')
        protected_write(args.output,config.origin+'/#setup='+token+'\n')
        with store.transaction() as db:
            db.execute('DELETE FROM setup')
            db.execute('INSERT INTO setup(id,token_hash,expires) VALUES(1,?,?)',
                       (hash_token(token),time.time()+args.minutes*60))
    else:
        if not re.fullmatch(r'[a-zA-Z0-9_-]{1,80}',args.id) or len(args.name)>100:
            raise ValueError('Некорректный компьютер.')
        with store.transaction() as db:
            if db.execute('SELECT 1 FROM hosts WHERE id=?',(args.id,)).fetchone():
                raise ValueError('Компьютер уже зарегистрирован; автоматическая ротация запрещена.')
            protected_write(args.output,json.dumps({'relayOrigin':config.origin,'hostId':args.id,
                'hostName':args.name,'token':token,'allowWrites':False},ensure_ascii=False,indent=2)+'\n')
            db.execute('INSERT INTO hosts(id,name,token_hash) VALUES(?,?,?)',(args.id,args.name,hash_token(token)))
    print('Создан защищённый файл настройки. Содержимое в журнал не выведено.')


if __name__ == '__main__':
    main()

