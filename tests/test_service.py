"""Проверки реального HTTP на временной SQLite: вход, CSRF, очередь, вложения; реальный Codex не вызывается."""
import base64
import hashlib
import hmac
import http.client
import json
from pathlib import Path
import sys
import tempfile
import threading
import time
import unittest
from unittest.mock import patch

sys.path.insert(0,str(Path(__file__).resolve().parents[1]/'server'))
from config import Config
from store import Store
from auth import Auth
from passkey_fixture import bind, Device
from broker import Broker
from uploads import Uploads
from api import Api
from http_server import server
from security import new_token,hash_token,_hotp


class ServiceTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.config = Config(Path(self.temp.name),Path(__file__).parents[1]/'web','http://localhost:18765',False)
        self.store = Store(self.config.state)
        self.auth = Auth(self.store,self.config)
        self.broker = Broker(self.store)
        self.uploads = Uploads(self.store,self.config)
        self.api = Api(self.store,self.auth,self.broker,self.uploads)
        self.http = server(self.config,self.store,self.auth,self.broker,self.uploads,self.api,0)
        self.thread = threading.Thread(target=self.http.serve_forever,daemon=True)
        self.thread.start()
        self.cookie,self.csrf = '', ''
        self.host_token = new_token()
        with self.store.transaction() as db:
            db.execute('INSERT INTO hosts(id,name,token_hash) VALUES(?,?,?)',('test-host','Тестовый компьютер',hash_token(self.host_token)))

    def tearDown(self):
        self.http.shutdown()
        self.http.server_close()
        self.thread.join(2)
        self.temp.cleanup()

    def call(self,path,body=None,*,method=None,headers=None,raw=False):
        h = {'Origin':self.config.origin,'Cookie':self.cookie,'X-CSRF-Token':self.csrf}
        h.update(headers or {})
        if body is not None and not isinstance(body,bytes):
            body=json.dumps(body).encode()
            h['Content-Type']='application/json'
        connection=http.client.HTTPConnection('127.0.0.1',self.http.server_port,timeout=5)
        connection.request(method or ('POST' if body is not None else 'GET'),path,body,h)
        response=connection.getresponse()
        data=response.read()
        cookie=response.getheader('Set-Cookie')
        if cookie:
            self.cookie=cookie.split(';')[0]
        result=data if raw else json.loads(data)
        if isinstance(result,dict) and result.get('csrfToken'):
            self.csrf=result['csrfToken']
        code=response.status
        connection.close()
        return code,result

    def enroll(self):
        token=new_token()
        with self.store.transaction() as db:
            db.execute('INSERT INTO setup(id,token_hash,expires) VALUES(1,?,?)',(hash_token(token),time.time()+300))
        status,stage=self.call('/api/setup/begin',{'token':token,'username':'owner','password':'owner-test-password-strong'})
        self.assertEqual(status,200)
        code=_hotp(base64.b32decode(stage['secret']),int(time.time()//30))
        status,session=self.call('/api/setup/finish',{'setupId':stage['setupId'],'totp':code})
        self.assertEqual(status,200)
        self.device = bind(self,session)
        return stage,code

    def test_binding_gate(self):
        '''Без действующего кода ПК и одноразового билета создать ключ нельзя.'''
        from passkeys import begin
        step,_ = begin(self.auth)
        body = dict(ticket=step['ticket'],step='pair',code='EXAMPLE')
        self.assertEqual(self.call('/api/login',body)[0],401)
        with self.store.transaction() as db:
            db.execute('INSERT INTO pairing VALUES(1,?,?)',(hash_token('EXAMPLE'),time.time()+60))
        self.assertEqual(self.call('/api/login',body)[0],401)
        body['ticket'] = begin(self.auth)[0]['ticket']
        with self.store.transaction() as db:
            db.execute('UPDATE key_steps SET expires=0')
        self.assertEqual(self.call('/api/login',body)[0],401)
        self.assertFalse(self.cookie)

    def test_key_checks(self):
        """Проверяет отсутствие сессии после пароля и TOTP, подпись, домен и проверку владельца."""
        from passkeys import begin
        stage,_ = self.enroll()
        self.call('/api/logout',{})
        self.cookie = ''
        with self.store.transaction() as db:
            db.execute('UPDATE owner SET last_counter=-1')
        code = _hotp(base64.b32decode(stage['secret']),int(time.time()//30))
        status,step = self.call('/api/login',dict(username='owner',password='owner-test-password-strong',totp=code))
        self.assertEqual(status,200)
        self.assertEqual(step['step'],'get')
        self.assertFalse(self.cookie)
        self.assertEqual(self.call('/api/hosts')[0],401)
        for answer in (self.device.answer(step,flags=1),self.device.answer(begin(self.auth)[0],origin='https://other.example'),
                       Device().answer(begin(self.auth)[0])):
            self.assertEqual(self.call('/api/login',answer)[0],401)
            self.assertFalse(self.cookie)
        self.assertEqual(self.call('/api/login',self.device.answer(begin(self.auth)[0]))[0],200)
        self.assertEqual(self.call('/api/hosts')[0],200)

    def test_no_access_without_three_factors(self):
        self.assertEqual(self.call('/api/hosts')[0],401)
        stage,code=self.enroll()
        self.assertEqual(self.call('/api/hosts')[0],200)
        self.assertEqual(self.call('/api/logout',{})[0],200)
        self.assertEqual(self.call('/api/login',{'username':'owner','password':'owner-test-password-strong','totp':code})[0],401)
        self.assertEqual(self.call('/api/login',{'username':'owner','password':'owner-test-password-strong','totp':'000000'})[0],401)
        self.assertNotIn('secret',self.call('/api/session')[1])

    def test_csrf_and_foreign_origin(self):
        self.enroll()
        body={'hostId':'test-host','threadId':'thread','text':'test','attachmentIds':[],'requestId':'once'}
        self.assertEqual(self.call('/api/messages',body,headers={'X-CSRF-Token':'wrong'})[0],403)
        self.assertEqual(self.call('/api/messages',body,headers={'Origin':'https://untrusted.example'})[0],403)
        self.assertEqual(self.call('/api/messages',body)[0],202)

    def test_setup_cannot_replace_owner(self):
        self.enroll()
        self.assertEqual(self.call('/api/setup/begin',{'token':new_token(),'username':'other','password':'owner-test-password-strong'})[0],401)
        with self.store.connect() as db:
            self.assertEqual(db.execute('SELECT username FROM owner').fetchone()[0],'owner')

    def test_model_choice_does_not_require_direct_turns(self):
        self.enroll()
        agent = {'Authorization':'Bearer '+self.host_token}
        heartbeat = {'hostId':'test-host','name':'Windows','capabilities':['message','model_choice']}
        self.assertEqual(self.call('/agent/heartbeat',heartbeat,headers=agent)[0],200)
        body = {'hostId':'test-host','threadId':'chosen','text':'example','requestId':'choose-model',
                'source':'codex','reasoning':{'model':'fixture','effort':'high'}}
        for invalid in ({'source':'chatgpt'}, {'reasoning':{'model':'fixture'}}, {'attachmentIds':['f']}):
            self.assertEqual(self.call('/api/messages',{**body,**invalid})[0],400)
        self.assertEqual(self.call('/api/messages',body)[0],202)
        job = self.call('/agent/poll?hostId=test-host',headers=agent)[1]['jobs'][0]
        self.assertEqual(job['payload']['reasoning'],body['reasoning'])

    def test_effort_requires_capability_and_survives_delivery(self):
        self.enroll()
        body = {'hostId':'test-host','threadId':'chosen','text':'hello','requestId':'effort-test',
                'source':'codex','reasoning':{'model':'fixture','effort':'ultra'}}
        self.assertEqual(self.call('/api/messages',body)[0],400)
        agent = {'Authorization':'Bearer '+self.host_token}
        heartbeat = {'hostId':'test-host','name':'Windows','capabilities':['message','direct_turns']}
        self.assertEqual(self.call('/agent/heartbeat',heartbeat,headers=agent)[0],200)
        self.assertEqual(self.call('/api/messages',dict(body,source='chatgpt'))[0],400)
        self.assertEqual(self.call('/api/messages',body)[0],202)
        job = self.call('/agent/poll?hostId=test-host',headers=agent)[1]['jobs'][0]
        self.assertEqual(job['payload']['reasoning'],body['reasoning'])
        receipt = {'threadId':'chosen','accepted':True,'steered':True}
        ack = {'hostId':'test-host','requestId':'effort-test','state':'delivered','result':receipt}
        self.assertEqual(self.call('/agent/result',ack,headers=agent)[0],200)
        with self.broker.lock:
            self.broker.results.clear()
        self.assertEqual(self.call('/api/requests/effort-test')[1]['result'],receipt)

    def test_queue_exact_once_and_terminal_ack_retry(self):
        self.enroll()
        body={'hostId':'test-host','threadId':'thread','text':'hello','attachmentIds':[],'requestId':'same-once'}
        self.assertEqual(self.call('/api/messages',body)[0],202)
        self.assertEqual(self.call('/api/messages',body)[0],202)
        self.assertEqual(self.call('/api/messages',dict(body,text='different'))[0],400)
        agent={'Authorization':'Bearer '+self.host_token}
        self.assertEqual(self.call('/agent/poll?hostId=test-host')[0],401)
        status,result=self.call('/agent/poll?hostId=test-host',headers=agent)
        self.assertEqual(status,200)
        self.assertEqual(len(result['jobs']),1)
        self.assertEqual(self.call('/agent/poll?hostId=test-host',headers=agent)[1]['jobs'],[])
        ack={'hostId':'test-host','requestId':'same-once','state':'delivered','result':{'threadId':'thread','accepted':True}}
        self.assertEqual(self.call('/agent/result',ack,headers=agent)[0],200)
        self.assertEqual(self.call('/agent/result',ack,headers=agent)[0],200)
        self.assertEqual(self.call('/agent/result',dict(ack,result={'accepted':False}),headers=agent)[0],400)
        self.assertEqual(self.call('/api/requests/same-once')[1]['state'],'delivered')
        with self.store.connect() as db:
            self.assertIsNone(db.execute('SELECT payload FROM requests').fetchone()[0])

    def test_upload_access_and_filename_is_not_path(self):
        self.enroll()
        boundary='test-boundary'
        raw=('--'+boundary+'\r\nContent-Disposition: form-data; name="file"; filename="../../file.txt"\r\nContent-Type: text/plain\r\n\r\nhello\r\n--'+boundary+'--\r\n').encode()
        status,result=self.call('/api/uploads',raw,headers={'Content-Type':'multipart/form-data; boundary='+boundary})
        self.assertEqual(status,201)
        upload=result['uploads'][0]
        self.assertEqual(upload['name'],'file.txt')
        self.assertEqual(self.call('/api/uploads/'+upload['id'],raw=True)[1],b'hello')
        agent={'Authorization':'Bearer '+self.host_token}
        self.assertEqual(self.call('/agent/uploads/'+upload['id']+'?hostId=test-host',headers=agent)[0],400)
        body={'hostId':'test-host','threadId':'thread','text':'file','attachmentIds':[upload['id']],'requestId':'upload-once'}
        self.assertEqual(self.call('/api/messages',body)[0],202)
        self.call('/agent/poll?hostId=test-host',headers=agent)
        self.assertEqual(self.call('/agent/uploads/'+upload['id']+'?hostId=test-host',headers=agent,raw=True)[1],b'hello')

    def test_auth_attempt_limit(self):
        for index in range(8):
            self.assertEqual(self.call('/api/login',{'username':'owner','password':'wrong','totp':'123456'})[0],401)
        self.assertEqual(self.call('/api/login',{'username':'owner','password':'wrong','totp':'123456'})[0],429)

    def test_backend_does_not_expose_paths_or_raw_rpc(self):
        self.enroll()
        for path in ['/../server/admin.py','/api/rpc','/api/files?path=/etc/passwd','/api/shell']:
            self.assertEqual(self.call(path)[0],404)


if __name__=='__main__':
    unittest.main()
