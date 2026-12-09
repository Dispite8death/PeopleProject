"""Loopback HTTP за отдельным HTTPS virtual host; исключения/секреты в журнал не выводятся."""
from email.parser import BytesParser
from email.policy import default
from http.cookies import SimpleCookie
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
import json
import mimetypes
import secrets
from urllib.parse import parse_qs, urlparse, quote
from auth import AuthError
from errors import ClientError


class Handler(BaseHTTPRequestHandler):
    server_version = 'CodexRemote'

    def log_message(self,*args):
        pass

    def parse(self):
        parsed = urlparse(self.path)
        if len(self.path)>4096:
            raise ValueError('Слишком длинный адрес.')
        return parsed.path,{k:v[-1] for k,v in parse_qs(parsed.query).items()}

    def token(self):
        cookie = SimpleCookie()
        try:
            cookie.load(self.headers.get('Cookie',''))
            return cookie[self.cookie_name].value if self.cookie_name in cookie else ''
        except Exception:
            return ''

    def respond(self,status,body,*,cookie=None,content_type='application/json; charset=utf-8',extra=None):
        data = body if isinstance(body,bytes) else json.dumps(body,ensure_ascii=False).encode()
        self.send_response(status)
        self.send_header('Content-Type',content_type)
        self.send_header('Content-Length',str(len(data)))
        self.send_header('Cache-Control','no-store')
        self.send_header('X-Content-Type-Options','nosniff')
        self.send_header('Referrer-Policy','no-referrer')
        self.send_header('Content-Security-Policy',"default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data: blob:; connect-src 'self'; object-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'")
        if cookie is not None:
            value = self.cookie_name+'='+cookie+'; Path=/; HttpOnly; SameSite=Strict'
            value += '; Secure' if self.config.secure else ''
            value += '; Max-Age='+str(self.config.session_seconds if cookie else 0)
            self.send_header('Set-Cookie',value)
        for key,value in (extra or {}).items():
            self.send_header(key,value)
        self.end_headers()
        self.wfile.write(data)

    def authorize(self,write=False):
        session = self.auth.session(self.token())
        if not session:
            raise AuthError()
        if write and not secrets.compare_digest(self.headers.get('X-CSRF-Token',''),session['csrfToken']):
            raise AuthError('Обновите страницу перед отправкой.',403)
        return session

    def agent_auth(self):
        header = self.headers.get('Authorization','')
        host = self.broker.host_from_token(header[7:]) if header.startswith('Bearer ') else None
        if host is None:
            raise AuthError('Компьютер не авторизован.',401)
        return host

    def body(self):
        if self.headers.get('Transfer-Encoding'):
            raise ValueError('Неподдерживаемый способ отправки.')
        length = int(self.headers.get('Content-Length','0'))
        maximum = self.config.max_upload+256000 if self.path == '/api/uploads' else 4*1024*1024
        if length<1 or length>maximum:
            raise ValueError('Некорректный размер запроса.')
        self.connection.settimeout(20)
        data = self.rfile.read(length)
        if len(data)!=length:
            raise ValueError('Запрос получен не полностью.')
        return data

    def file(self,file_id,host=None):
        info,data = self.uploads.read(file_id,host)
        self.respond(200,data,content_type='application/octet-stream',extra={
            'Content-Disposition':"attachment; filename*=UTF-8''"+quote(info['name']),
            'X-File-SHA256':info['sha256'],'X-File-Name':quote(info['name'])})

    def upload(self,data):
        content_type = self.headers.get('Content-Type','')
        if not content_type.startswith('multipart/form-data;') or len(content_type)>300:
            raise ValueError('Ожидалась загрузка файла.')
        parsed = BytesParser(policy=default).parsebytes(('Content-Type: '+content_type+'\r\nMIME-Version: 1.0\r\n\r\n').encode()+data)
        parts = list(parsed.iter_parts()) if parsed.is_multipart() else []
        if len(parts)!=1 or parts[0].get_param('name',header='content-disposition')!='file':
            raise ValueError('Передайте один файл в поле file.')
        part = parts[0]
        self.respond(201,{'uploads':[self.uploads.save(part.get_filename(),part.get_content_type(),part.get_payload(decode=True))]})

    def do_GET(self):
        self.dispatch(False)

    def do_POST(self):
        self.dispatch(True)

    def dispatch(self,write):
        try:
            self.route(write)
        except AuthError as error:
            self.respond(error.status,{'error':{'code':'auth_required' if error.status==401 else 'forbidden','message':str(error)}})
        except ClientError as error:
            self.respond(400,{'error':{'code':'invalid_request','message':str(error)}})
        except (ValueError,KeyError,TypeError,UnicodeError,json.JSONDecodeError):
            self.respond(400,{'error':{'code':'invalid_request','message':'Проверьте поля запроса и повторите действие.'}})
        except (BrokenPipeError,ConnectionResetError,TimeoutError):
            pass
        except Exception:
            self.respond(500,{'error':{'code':'internal','message':'Внутренняя ошибка. Запрос автоматически не повторён.'}})

    def route(self,write):
        path,query = self.parse()
        if path == '/health' and not write:
            return self.respond(200,{'ok':True})
        if path.startswith('/agent/'):
            return self.agent_route(path,query,write)
        if write and self.headers.get('Origin')!=self.config.origin:
            raise AuthError('Недопустимый источник запроса.',403)
        if not write and path == '/api/session':
            return self.respond(200,self.auth.session(self.token()) or {'authenticated':False})
        if write and path in {'/api/login','/api/setup/begin','/api/setup/finish'}:
            return self.auth_route(path)
        if path.startswith('/api/'):
            self.authorize(write)
            return self.api_route(path,query,write)
        if write:
            return self.respond(404,{'error':{'message':'Не найдено.'}})
        names = ['index.html','styles.css','main.js','api.js','dom.js','auth.js','jobs.js',
                 'navigation.js','chat.js','files.js','base.css','auth.css','layout.css',
                 'chat.css','panels.css','responsive.css','projects.js',
                 'markdown.js','markdown-inline.js','markdown-widgets.js','markdown.css']
        allowed = {'/'+name:name for name in names}
        allowed['/'] = 'index.html'
        if path not in allowed or not (self.config.web/allowed[path]).is_file():
            return self.respond(404,{'error':{'message':'Не найдено.'}})
        file = self.config.web/allowed[path]
        self.respond(200,file.read_bytes(),content_type=mimetypes.guess_type(str(file))[0]+'; charset=utf-8')

    def auth_route(self,path):
        body = json.loads(self.body())
        if not isinstance(body,dict):
            raise ValueError('Некорректное тело.')
        ip = self.headers.get('X-Real-IP',self.client_address[0])[:100]
        if path == '/api/setup/begin':
            return self.respond(200,self.auth.setup_begin(body,ip))
        result,token = self.auth.setup_finish(body,ip) if path.endswith('/finish') else self.auth.login(body,ip)
        return self.respond(200,result,cookie=token)

    def api_route(self,path,query,write):
        if not write and path.startswith('/api/uploads/'):
            return self.file(path.split('/')[-1])
        if not write:
            status,result = self.api.get(path,query)
            return self.respond(status,result)
        if path == '/api/uploads':
            return self.upload(self.body())
        body = json.loads(self.body())
        if not isinstance(body,dict):
            raise ValueError('Некорректное тело.')
        if path == '/api/logout':
            self.auth.logout(self.token())
            return self.respond(200,{'ok':True},cookie='')
        status,result = self.api.post(path,body)
        self.respond(status,result)

    def agent_route(self,path,query,write):
        authenticated_host = self.agent_auth()
        body = json.loads(self.body()) if write else {}
        if not isinstance(body,dict):
            raise ValueError('Некорректное тело.')
        host = body.get('hostId') if write else query.get('hostId','')
        if not isinstance(host,str) or not secrets.compare_digest(host,authenticated_host):
            raise AuthError('Компьютер не авторизован.',401)
        if not write and path == '/agent/poll':
            return self.respond(200,self.broker.poll(host))
        if not write and path.startswith('/agent/uploads/'):
            return self.file(path.split('/')[-1],host)
        status,result = self.api.agent(path,body)
        self.respond(status,result)



def handler_for(config,store,auth,broker,uploads,api):
    return type('BoundHandler',(Handler,),{'config':config,'store':store,'auth':auth,
        'broker':broker,'uploads':uploads,'api':api,
        'cookie_name':'__Host-codexremote' if config.secure else 'codexremote_dev'})


def server(config,store,auth,broker,uploads,api,port=18765):
    return ThreadingHTTPServer(('127.0.0.1',port),handler_for(config,store,auth,broker,uploads,api))
