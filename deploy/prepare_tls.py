"""Устанавливает только новый HTTPS503 и renewal; backend ещё не публикует."""
import json
from pathlib import Path
import shlex
import subprocess

ROOT = Path(__file__).resolve().parent
REMOTE = r'''
import json, os, pathlib, subprocess, sys, urllib.request, urllib.error
files=json.load(sys.stdin)
marker='# codex-remote owned configuration v1'
targets={
 'nginx-maintenance.conf':'/etc/nginx/sites-available/codex-remote',
 'codex-remote-certbot-renew.service':'/etc/systemd/system/codex-remote-certbot-renew.service',
 'codex-remote-certbot-renew.timer':'/etc/systemd/system/codex-remote-certbot-renew.timer',
 'codex-remote-certbot-deploy':'/usr/local/sbin/codex-remote-certbot-deploy',
}
assert set(files)==set(targets) and os.geteuid()==0
cert=pathlib.Path('/etc/letsencrypt/live/codex.delodrug.ru/cert.pem')
assert cert.is_file()
previous={}
for name,target in targets.items():
    path=pathlib.Path(target)
    assert not path.is_symlink()
    if path.exists():
        assert path.is_file() and marker in path.read_text()
        previous[target]=path.read_text()
    else:
        previous[target]=None
    assert marker in files[name]
    temp=path.with_name(path.name+'.codex-new')
    assert not temp.exists() and not temp.is_symlink()
    temp.write_text(files[name]); temp.chmod(0o755 if name.endswith('-deploy') else 0o644)
    temp.replace(path)
test=subprocess.run(['/usr/sbin/nginx','-t'],capture_output=True,text=True)
if test.returncode:
    for target,content in previous.items():
        path=pathlib.Path(target)
        if content is None: path.unlink(missing_ok=True)
        else: path.write_text(content)
    raise RuntimeError('new_nginx_configuration_rejected_restored')
subprocess.run(['systemctl','reload','nginx'],check=True,capture_output=True)
subprocess.run(['systemctl','daemon-reload'],check=True,capture_output=True)
subprocess.run(['systemctl','enable','--now','codex-remote-certbot-renew.timer'],check=True,capture_output=True)
def status(url):
    try:
        with urllib.request.urlopen(url,timeout=15) as response: return response.status
    except urllib.error.HTTPError as error: return error.code
report={
 'newHttpsCertificateValidated':True,
 'newHttpsMaintenanceStatus':status('https://codex.delodrug.ru/'),
 'oldSiteStatus':status('https://delodrug.ru/'),
 'newRenewTimerActive':subprocess.run(['systemctl','is-active','codex-remote-certbot-renew.timer'],capture_output=True,text=True).stdout.strip()=='active',
 'backendNotPublished':True,
 'nginxConfigurationTestPassed':True,
}
assert report['newHttpsMaintenanceStatus']==503 and report['oldSiteStatus']==410
print(json.dumps(report))
'''


def main():
    names = ('nginx-maintenance.conf', 'codex-remote-certbot-renew.service',
             'codex-remote-certbot-renew.timer', 'codex-remote-certbot-deploy')
    payload = json.dumps({name: (ROOT / name).read_text() for name in names})
    command = ['ssh', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes',
               '-o', 'ConnectTimeout=12', '-o', 'ConnectionAttempts=1',
               'root@89.125.117.87', 'python3 -c ' + shlex.quote(REMOTE)]
    result = subprocess.run(command, input=payload, text=True, capture_output=True, timeout=90)
    if result.returncode:
        print(json.dumps({'newTlsPreparationFailed': True, 'exitCode': result.returncode}))
        raise SystemExit(result.returncode)
    report = json.loads(result.stdout)
    (ROOT / 'tls-preparation-report.json').write_text(json.dumps(report, indent=2) + '\n')
    print(json.dumps(report))


if __name__ == '__main__':
    main()
