"""Изолированная установка личной панели; публикация HTTPS — отдельное действие."""
import argparse
import ast
import base64
import hashlib
import json
from pathlib import Path
import re
import shlex
import subprocess

HERE = Path(__file__).resolve().parent
ROOT = HERE.parent
SERVER = ('admin.py', 'api.py', 'auth.py', 'broker.py', 'config.py', 'errors.py',
          'http_server.py', 'main.py', 'passkeys.py', 'security.py', 'setup_qr.py', 'store.py', 'uploads.py')
WEB = ('index.html', 'styles.css', 'main.js', 'api.js', 'dom.js', 'auth.js', 'jobs.js',
       'navigation.js', 'chat.js', 'files.js', 'base.css', 'auth.css', 'layout.css',
       'chat.css', 'panels.css', 'responsive.css', 'projects.js', 'markdown.js',
       'markdown-inline.js', 'markdown-widgets.js', 'markdown.css')
REMOTE = r'''
import ast,base64,grp,hashlib,json,os,pathlib,pwd,sqlite3,subprocess,sys,time,urllib.request
payload=json.load(sys.stdin)
action=payload['action']
assert action in ('stage','activate') and os.geteuid()==0
marker='# codex-remote owned configuration v1'
def command(argv):
    result=subprocess.run(argv,capture_output=True,text=True,timeout=30)
    if result.returncode: raise RuntimeError('command_failed:'+pathlib.Path(argv[0]).name)
    return result.stdout.strip()
def directory(name,mode=0o755):
    path=pathlib.Path(name)
    assert not path.is_symlink()
    path.mkdir(parents=True,exist_ok=True,mode=mode)
    assert path.is_dir()
    path.chmod(mode)
    return path
if action=='stage':
    try:
        user=pwd.getpwnam('codexremote')
        assert user.pw_dir=='/var/lib/codex-remote' and user.pw_shell=='/usr/sbin/nologin'
    except KeyError:
        command(['useradd','--system','--user-group','--home-dir','/var/lib/codex-remote',
                 '--no-create-home','--shell','/usr/sbin/nologin','codexremote'])
        user=pwd.getpwnam('codexremote')
    base=directory('/opt/codex-remote')
    releases=directory(str(base/'releases'))
    config=directory('/etc/codex-remote',0o750)
    os.chown(config,0,user.pw_gid)
    state=directory('/var/lib/codex-remote',0o700)
    assert state.stat().st_uid==user.pw_uid or not any(state.iterdir())
    os.chown(state,user.pw_uid,user.pw_gid)
    files=payload['files']
    assert len(files)==34 and len(json.dumps(files))<2*1024*1024
    digest=hashlib.sha256(json.dumps(files,sort_keys=True).encode()).hexdigest()
    assert payload['release']==digest
    release=directory(str(releases/digest[:20]))
    for relative,encoded in files.items():
        path=pathlib.PurePosixPath(relative)
        assert len(path.parts)==2 and path.parts[0] in ('server','web')
        assert '..' not in path.parts and not path.is_absolute()
        raw=base64.b64decode(encoded,validate=True)
        assert len(raw)<1024*1024
        if path.parts[0]=='server':
            assert path.suffix=='.py' and not path.name.startswith('test')
            ast.parse(raw.decode('utf-8'))
        target=release/relative
        directory(str(target.parent))
        assert not target.is_symlink()
        if target.exists(): assert target.read_bytes()==raw
        else: target.write_bytes(raw)
        target.chmod(0o644)
    import io,zipfile
    data=base64.b64decode(payload['wheel'],validate=True)
    if hashlib.sha256(data).hexdigest()!='5fccd1751dcee50a27c2d437c5469b92eaaabc85611a7b63eb51e605247014ad':
        raise ValueError('Invalid WebAuthn dependency')
    with zipfile.ZipFile(io.BytesIO(data)) as wheel:
        wheel.extractall(release/'server')
    command(['runuser','-u','codexremote','--','/usr/bin/python3','-B','-c',
             'import sys; sys.path.insert(0,sys.argv[1]); import passkeys',str(release/'server')])
    environment='CR_ORIGIN=https://codex.delodrug.ru\nCR_STATE=/var/lib/codex-remote\n'
    env=config/'service.env'
    assert not env.is_symlink()
    if env.exists(): assert env.read_text()==environment
    else: env.write_text(environment)
    env.chmod(0o640);os.chown(env,0,user.pw_gid)
    unit=pathlib.Path('/etc/systemd/system/codex-remote.service')
    assert marker in payload['unit'] and not unit.is_symlink()
    if unit.exists(): assert marker in unit.read_text()
    unit.write_text(payload['unit']);unit.chmod(0o644)
    current=base/'current'
    if current.exists() or current.is_symlink():
        assert current.is_symlink() and current.resolve().parent==releases
    temporary=base/'current.codex-new'
    assert not temporary.exists() and not temporary.is_symlink()
    temporary.symlink_to(release)
    temporary.replace(current)
    command(['systemctl','daemon-reload'])
    command(['systemd-analyze','verify',str(unit)])
    if payload['start']:
        command(['systemctl','enable','codex-remote.service'])
        command(['systemctl','restart','codex-remote.service'])
        for attempt in range(10):
            try:
                with urllib.request.urlopen('http://127.0.0.1:18765/health',timeout=2) as response:
                    assert json.load(response)=={'ok':True}
                break
            except Exception:
                if attempt==9: raise RuntimeError('private_backend_not_healthy')
                time.sleep(.5)
    public_proxy='proxy_pass' in pathlib.Path('/etc/nginx/sites-available/codex-remote').read_text()
    tls_checked=False
    if payload['start'] and public_proxy:
        with urllib.request.urlopen('https://codex.delodrug.ru/api/session',timeout=15) as response:
            assert json.load(response)=={'authenticated':False}
        tls_checked=True
    print(json.dumps({'staged':True,'releaseSha256':digest,'serviceStarted':payload['start'],
                      'backendBind':'127.0.0.1:18765','publicProxyNotActivated':not public_proxy,
                      'certificateAndAnonymousGateRechecked':tls_checked}))
else:
    assert payload.get('confirmed') is True
    state=pathlib.Path('/var/lib/codex-remote')
    dbfile=state/'service.sqlite3'
    assert dbfile.is_file() and not dbfile.is_symlink()
    db=sqlite3.connect('file:'+str(dbfile)+'?mode=ro',uri=True)
    owner=db.execute('SELECT COUNT(*) FROM owner').fetchone()[0]
    bootstrap=db.execute('SELECT COUNT(*) FROM setup WHERE expires>?',(time.time(),)).fetchone()[0]
    db.close()
    assert owner==1 or bootstrap==1, 'private_bootstrap_required'
    with urllib.request.urlopen('http://127.0.0.1:18765/health',timeout=3) as response:
        assert json.load(response)=={'ok':True}
    path=pathlib.Path('/etc/nginx/sites-available/codex-remote')
    assert not path.is_symlink() and marker in path.read_text() and marker in payload['nginx']
    previous=path.read_text()
    path.write_text(payload['nginx'])
    try: command(['/usr/sbin/nginx','-t'])
    except BaseException:
        path.write_text(previous)
        raise
    command(['systemctl','reload','nginx'])
    with urllib.request.urlopen('https://codex.delodrug.ru/api/session',timeout=15) as response:
        assert json.load(response)=={'authenticated':False}
    print(json.dumps({'httpsProxyActivated':True,'anonymousSessionDenied':True,
                      'certificateValidated':True,'publicSshOrRpcExposed':False}))
'''


def validate_static_policy(server_source, nginx_source, web_files):
    """Сверяет три allowlist до сети; API, HTML и неизвестные файлы не являются статикой."""
    tree = ast.parse(server_source)
    assignments = [node for node in ast.walk(tree) if isinstance(node, ast.Assign)
                   and any(isinstance(target, ast.Name) and target.id == 'names'
                           for target in node.targets)]
    if len(assignments) != 1:
        raise ValueError('Не найден однозначный серверный static allowlist.')
    names = ast.literal_eval(assignments[0].value)
    if len(web_files) != len(set(web_files)) or set(names) != set(web_files):
        raise ValueError('Сервер и WEB должны разрешать один и тот же набор файлов.')
    expressions = re.findall(r'^\s*location ~ (\S+) \{$', nginx_source, re.MULTILINE)
    if len(expressions) != 1:
        raise ValueError('Нужен один точный static regex в собственном nginx-vhost.')
    pattern = re.compile(expressions[0])
    static = set(web_files) - {'index.html'}
    expression = expressions[0]
    if not expression.startswith('^/(') or not expression.endswith(')$'):
        raise ValueError('Static regex должен быть закрытым перечислением имён.')
    alternatives = expression[3:-2].split('|')
    expected = {name.replace('.', r'\.') for name in static}
    if len(alternatives) != len(static) or set(alternatives) != expected:
        raise ValueError('В static regex допустимы только известные CSS/JS имена.')
    if not all(pattern.fullmatch('/' + name) for name in static):
        raise ValueError('Nginx не охватывает все CSS/JS файлы интерфейса.')
    forbidden = ('/', '/index.html', '/api/session', '/api/login', '/api/setup/begin',
                 '/api/uploads', '/agent/poll', '/uploads/any', '/unknown.js', '/.env')
    if any(pattern.fullmatch(path) for path in forbidden):
        raise ValueError('Static regex не должен охватывать HTML, API или чужие файлы.')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest='action', required=True)
    stage = commands.add_parser('stage', help='Новый пользователь/каталоги/release, без смены HTTPS503')
    stage.add_argument('--start', action='store_true', help='Запустить только loopback backend')
    activate = commands.add_parser('activate', help='После приватного bootstrap включить HTTPS proxy')
    activate.add_argument('--confirm-bootstrap-ready', action='store_true', required=True)
    args = parser.parse_args()
    payload = {'action': args.action}
    if args.action == 'stage':
        validate_static_policy((ROOT / 'server/http_server.py').read_text(),
                               (HERE / 'nginx-https.conf').read_text(), WEB)
        files = {}
        for directory, names in (('server', SERVER), ('web', WEB)):
            for name in names:
                path = ROOT / directory / name
                if path.is_symlink():
                    raise ValueError('Ссылка в коде недопустима.')
                raw = path.read_bytes()
                if directory == 'server':
                    ast.parse(raw.decode('utf-8'))
                files[directory + '/' + name] = base64.b64encode(raw).decode('ascii')
        from passkey_dependency import wheel
        payload['wheel'] = base64.b64encode(wheel()).decode('ascii')
        payload.update(files=files, start=args.start, unit=(HERE / 'codex-remote.service').read_text())
        payload['release'] = hashlib.sha256(json.dumps(files, sort_keys=True).encode()).hexdigest()
    else:
        payload.update(confirmed=args.confirm_bootstrap_ready,
                       nginx=(HERE / 'nginx-https.conf').read_text())
    command = ['ssh', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes',
               '-o', 'ConnectTimeout=12', '-o', 'ConnectionAttempts=1',
               'root@89.125.117.87', 'python3 -c ' + shlex.quote(REMOTE)]
    result = subprocess.run(command, input=json.dumps(payload), capture_output=True,
                            text=True, timeout=120)
    if result.returncode:
        error_file = HERE / ('deployment-' + args.action + '-error.log')
        error_file.write_text((result.stdout + '\n' + result.stderr)[-65536:])
        error_file.chmod(0o600)
        print(json.dumps({'deploymentFailed': True, 'phase': args.action, 'exitCode': result.returncode}))
        raise SystemExit(result.returncode)
    report = json.loads(result.stdout)
    (HERE / ('deployment-' + args.action + '-report.json')).write_text(json.dumps(report, indent=2) + '\n')
    print(json.dumps(report))


if __name__ == '__main__':
    main()
