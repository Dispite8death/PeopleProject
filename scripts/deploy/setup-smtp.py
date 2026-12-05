#!/usr/bin/env python3
"""Root-only VPS preparation for paused, loopback Haraka. Does not configure the application or publish DNS."""
import argparse
import base64
import hashlib
import json
import os
from pathlib import Path
import pwd
import re
import shutil
import subprocess
import tarfile

ROOT = Path(__file__).resolve().parents[2]
SOURCE = ROOT / 'scripts/smtp'
PACKAGE = Path(__file__).with_name('smtp')
BASE = Path('/opt/peopleproject-smtp')
SECRETS = Path('/etc/peopleproject/smtp')
STATE = Path('/var/lib/peopleproject-smtp')
MANIFEST = json.loads((SOURCE / 'runtime.json').read_text())
NODE_HOME = BASE / ('node-' + MANIFEST['nodeVersion'] + '-linux-x64')
RUNTIME = BASE / 'runtime'


def run(command, **kwargs):
    result = subprocess.run(command, capture_output=True, text=True, **kwargs)
    if result.returncode:
        raise RuntimeError('SMTP_SETUP_COMMAND_FAILED: ' + Path(str(command[0])).name + '\n' + result.stderr[-1500:])
    return result


def private(path, data):
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(data)
    path.chmod(0o600)


def prepare_script():
    return '''#!/usr/bin/env python3
import os,pwd,shutil
from pathlib import Path
source=Path('/etc/peopleproject/smtp/template')
runtime=Path('/run/peopleproject-smtp')
state=Path('/var/lib/peopleproject-smtp')
credentials=Path(os.environ['CREDENTIALS_DIRECTORY'])
user=pwd.getpwnam('peopleproject-smtp')
for name in ['config','plugins']:
    folder=runtime/name
    folder.mkdir(mode=0o700,exist_ok=True)
    os.chown(folder,user.pw_uid,user.pw_gid)
for path in (source/'config').iterdir():
    target=runtime/'config'/path.name
    if target.is_symlink():target.unlink()
    shutil.copyfile(path,target)
    target.chmod(0o600)
    os.chown(target,user.pw_uid,user.pw_gid)
for path in (source/'plugins').iterdir():
    target=runtime/'plugins'/path.name
    shutil.copyfile(path,target)
    target.chmod(0o600)
    os.chown(target,user.pw_uid,user.pw_gid)
for name,credential in [('peopleproject.json','policy.json'),('dkim.private.key','dkim.key')]:
    target=runtime/'config'/name
    target.unlink(missing_ok=True)
    target.symlink_to(credentials/credential)
queue=runtime/'queue'
if queue.is_symlink():
    if queue.resolve()!=state/'queue':raise RuntimeError('SMTP_QUEUE_PATH_MISMATCH')
elif queue.exists():raise RuntimeError('SMTP_QUEUE_PATH_OCCUPIED')
else:queue.symlink_to(state/'queue',target_is_directory=True)
'''


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--node-archive', type=Path, required=True)
    parser.add_argument('--domain', required=True)
    parser.add_argument('--public-ip', required=True)
    parser.add_argument('--recipients-json', type=Path)
    arguments = parser.parse_args()
    if os.geteuid() != 0:
        raise RuntimeError('Run this preparation as root on the authorized VPS.')
    domain = arguments.domain.lower()
    if not re.fullmatch(r'[a-z0-9](?:[a-z0-9.-]{1,250}[a-z0-9])?',domain) or '.' not in domain:
        raise RuntimeError('ASCII sender domain required.')
    import ipaddress
    if not ipaddress.ip_address(arguments.public_ip).is_global:
        raise RuntimeError('Public sender address required for the DNS proposal.')
    os.umask(0o077)
    existing_unit=Path('/etc/systemd/system/peopleproject-smtp.service')
    if existing_unit.exists():
        run(['systemctl','stop','peopleproject-smtp.service'])
    BASE.mkdir(mode=0o755,exist_ok=True)
    BASE.chmod(0o755)
    RUNTIME.mkdir(mode=0o755,exist_ok=True)
    SECRETS.mkdir(mode=0o700,parents=True,exist_ok=True)
    SECRETS.chmod(0o700)
    try: user=pwd.getpwnam('peopleproject-smtp')
    except KeyError:
        run(['useradd','--system','--home-dir',str(STATE),'--shell','/usr/sbin/nologin','--user-group','peopleproject-smtp'])
        user=pwd.getpwnam('peopleproject-smtp')
    for folder in [STATE,STATE/'queue']:
        folder.mkdir(mode=0o700,exist_ok=True)
        folder.chmod(0o700)
        os.chown(folder,user.pw_uid,user.pw_gid)
    if hashlib.sha256(arguments.node_archive.read_bytes()).hexdigest()!=MANIFEST['nodeSha256']:
        raise RuntimeError('NODE_SHA256_MISMATCH')
    if not NODE_HOME.exists():
        with tarfile.open(arguments.node_archive) as archive:
            archive.extractall(BASE,filter='data')
    node=NODE_HOME/'bin/node'
    if 'libatomic.so.1 => not found' in run(['ldd',str(node)]).stdout:
        run(['apt-get','install','--no-install-recommends','-y','libatomic1'],env={**os.environ,'DEBIAN_FRONTEND':'noninteractive'},timeout=120)
    npm=NODE_HOME/'lib/node_modules/npm/bin/npm-cli.js'
    shutil.copyfile(PACKAGE/'package.json',RUNTIME/'package.json')
    if (PACKAGE/'package-lock.json').exists():shutil.copyfile(PACKAGE/'package-lock.json',RUNTIME/'package-lock.json')
    environment=os.environ.copy()
    environment['PATH']=str(NODE_HOME/'bin')+os.pathsep+environment.get('PATH','')
    run([str(node),str(npm),'ci' if (PACKAGE/'package-lock.json').exists() else 'install','--omit=dev','--omit=optional','--ignore-scripts','--no-audit','--no-fund'],cwd=RUNTIME,env=environment,timeout=180)
    audit=subprocess.run([str(node),str(npm),'audit','--omit=dev','--omit=optional','--json'],cwd=RUNTIME,env=environment,capture_output=True,text=True,timeout=60)
    report=json.loads(audit.stdout)
    private(SECRETS/'npm-audit.json',json.dumps(report,indent=2)+'\n')
    vulnerabilities=report.get('metadata',{}).get('vulnerabilities',{})
    if vulnerabilities.get('high',0) or vulnerabilities.get('critical',0):raise RuntimeError('SMTP_DEPENDENCY_AUDIT_REQUIRES_REVIEW')
    # Application source is public code; secrets remain in root-only files / systemd credentials.
    run(['chmod','-R','a+rX',str(NODE_HOME),str(RUNTIME)])
    if not (SECRETS/'ca.pem').exists():
        run(['openssl','req','-x509','-newkey','rsa:3072','-nodes','-keyout',str(SECRETS/'ca.key'),'-out',str(SECRETS/'ca.pem'),'-days','3650','-subj','/CN=PeopleProject VPS SMTP CA','-addext','basicConstraints=critical,CA:TRUE','-addext','keyUsage=critical,keyCertSign,cRLSign'])
    if not (SECRETS/'server.pem').exists():
        run(['openssl','req','-new','-newkey','rsa:2048','-nodes','-keyout',str(SECRETS/'server.key'),'-out',str(SECRETS/'server.csr'),'-subj','/CN=localhost'])
        private(SECRETS/'server.ext','subjectAltName=DNS:localhost,IP:127.0.0.1,DNS:mail.'+domain+'\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\n')
        run(['openssl','x509','-req','-in',str(SECRETS/'server.csr'),'-CA',str(SECRETS/'ca.pem'),'-CAkey',str(SECRETS/'ca.key'),'-CAcreateserial','-out',str(SECRETS/'server.pem'),'-days','365','-sha256','-extfile',str(SECRETS/'server.ext')])
    if not (SECRETS/'dkim.private.key').exists():
        run(['openssl','genpkey','-algorithm','RSA','-pkeyopt','rsa_keygen_bits:2048','-out',str(SECRETS/'dkim.private.key')])
    public_der=subprocess.run(['openssl','pkey','-in',str(SECRETS/'dkim.private.key'),'-pubout','-outform','DER'],capture_output=True,check=True).stdout
    selector='pp202611'
    recipients=json.loads(arguments.recipients_json.read_text()) if arguments.recipients_json else []
    policy_file=SECRETS/'policy.json'
    if policy_file.exists():
        policy=json.loads(policy_file.read_text())
        if policy['fromAddress']!='notifications@'+domain:raise RuntimeError('Existing sender differs; explicit migration required.')
    else:
        import secrets
        policy={'username':'peopleproject-'+secrets.token_hex(6),'password':secrets.token_urlsafe(48),'fromAddress':'notifications@'+domain,'allowedRecipients':recipients}
    private(policy_file,json.dumps(policy,ensure_ascii=False,indent=2)+'\n')
    template=SECRETS/'template'
    for folder in ['config','plugins']:(template/folder).mkdir(mode=0o700,parents=True,exist_ok=True)
    for source in (SOURCE/'config').iterdir():
        data=source.read_text()
        if source.name=='tls.ini':data='key=/run/credentials/peopleproject-smtp.service/server.key\ncert=/run/credentials/peopleproject-smtp.service/server.pem\nminVersion=TLSv1.2\n\n[outbound]\nminVersion=TLSv1.2\n'
        if source.name=='plugins':data='tls\npeopleproject\ndkim\n'
        private(template/'config'/source.name,data)
    private(template/'config/me','mail.'+domain+'\n')
    private(template/'config/dkim.ini','[sign]\nenabled=true\nselector='+selector+'\ndomain='+domain+'\nheaders=From,Sender,Reply-To,Subject,Date,Message-ID,To,Cc,MIME-Version,Content-Type,Content-Transfer-Encoding,List-Unsubscribe,List-Unsubscribe-Post\n\n[canon]\nbody=relaxed\n\n[verify]\nenabled=false\n')
    private(template/'plugins/peopleproject.js',(SOURCE/'peopleproject.js').read_text())
    private(BASE/'prepare.py',prepare_script())
    (BASE/'prepare.py').chmod(0o755)
    unit='''[Unit]
Description=PeopleProject outgoing SMTP (external delivery paused)
After=network.target

[Service]
Type=simple
User=peopleproject-smtp
Group=peopleproject-smtp
RuntimeDirectory=peopleproject-smtp
RuntimeDirectoryMode=0700
StateDirectory=peopleproject-smtp
StateDirectoryMode=0700
WorkingDirectory=/run/peopleproject-smtp
LoadCredential=policy.json:/etc/peopleproject/smtp/policy.json
LoadCredential=server.key:/etc/peopleproject/smtp/server.key
LoadCredential=server.pem:/etc/peopleproject/smtp/server.pem
LoadCredential=dkim.key:/etc/peopleproject/smtp/dkim.private.key
ExecStartPre=+/usr/bin/python3 /opt/peopleproject-smtp/prepare.py
ExecStart=NODE RUNTIME/node_modules/haraka/bin/haraka -c /run/peopleproject-smtp
Restart=on-failure
RestartSec=5
TimeoutStopSec=15
UMask=0077
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=strict
ProtectHome=true
RestrictSUIDSGID=true
LockPersonality=true
CapabilityBoundingSet=
RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6 AF_NETLINK
# Defense in depth while DNS / provider outbound25 approval are pending.
IPAddressDeny=any
IPAddressAllow=localhost

[Install]
WantedBy=multi-user.target
'''.replace('NODE',str(node)).replace('RUNTIME',str(RUNTIME))
    unitfile=Path('/etc/systemd/system/peopleproject-smtp.service')
    unitfile.write_text(unit)
    unitfile.chmod(0o644)
    app_group=pwd.getpwnam('peopleproject').pw_gid
    app_ca=Path('/etc/peopleproject/smtp-ca.pem')
    shutil.copyfile(SECRETS/'ca.pem',app_ca)
    app_ca.chmod(0o640)
    os.chown(app_ca,0,app_group)
    client={'enabled':False,'host':'127.0.0.1','port':2525,'encryption':'starttls','username':policy['username'],'password':policy['password'],'fromAddress':policy['fromAddress'],'fromName':'ПОКЕМОН','appUrl':'https://'+domain+'/','caFile':str(app_ca)}
    private(SECRETS/'client-mail.json',json.dumps(client,ensure_ascii=False,indent=2)+'\n')
    proposal={'domain':domain,'sender':policy['fromAddress'],'hostname':'mail.'+domain,'selector':selector,'records':[{'type':'A','name':'mail.'+domain,'value':arguments.public_ip},{'type':'TXT','name':domain,'value':'v=spf1 ip4:'+arguments.public_ip+' -all'},{'type':'TXT','name':selector+'._domainkey.'+domain,'value':'v=DKIM1; k=rsa; p='+base64.b64encode(public_der).decode()},{'type':'TXT','name':'_dmarc.'+domain,'value':'v=DMARC1; p=none; adkim=s; aspf=s'}],'providerPtr':{'ip':arguments.public_ip,'hostname':'mail.'+domain},'mxRequiredForOutgoingOnly':False,'dnsPublished':False,'externalDeliveryEnabled':False,'notes':['Outgoing SMTP only; no inboxes/IMAP configured.','No MX record pointing to this paused server is proposed.','Provider outbound port25 approval, DNS and recipient delivery remain unverified.']}
    private(SECRETS/'dns-proposal.json',json.dumps(proposal,ensure_ascii=False,indent=2)+'\n')
    for path in SECRETS.iterdir():
        if path.is_file():path.chmod(0o600)
    run(['systemctl','daemon-reload'])
    run(['systemctl','enable','peopleproject-smtp.service'])
    run(['systemctl','restart','peopleproject-smtp.service'])
    print(json.dumps({'prepared':True,'service':'peopleproject-smtp.service','listener':'127.0.0.1:2525','outboundPaused':True,'systemdNetworkLoopbackOnly':True,'dkimDomain':domain,'dkimSelector':selector,'dnsPublished':False,'audit':vulnerabilities}))


if __name__=='__main__':main()
