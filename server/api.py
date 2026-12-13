"""Маршруты одного владельца. Сеть не предоставляет произвольный RPC, shell или чтение путей ПК."""
from errors import ClientError
import hmac
import json
import re
import secrets
import time
from broker import identifier
from security import read_string


def source_of(value):
    if value not in {'codex','chatgpt'}:
        raise ClientError('Неизвестный режим чата.')
    return value


class Api:
    def __init__(self,store,auth,broker,uploads):
        self.store,self.auth,self.broker,self.uploads = store,auth,broker,uploads

    def get(self,path,query):
        if path == '/api/hosts':
            return 200, {'hosts':self.store.hosts()}
        if path == '/api/uploads':
            return 200,self.uploads.list()
        if path == '/api/requests':
            with self.store.connect() as db:
                rows = db.execute('SELECT * FROM requests WHERE kind IN ("message","new_thread","register_project") '
                                  'ORDER BY created DESC LIMIT 50').fetchall()
            return 200,{'requests':[self.broker.public(row) for row in rows]}
        if path.startswith('/api/requests/'):
            return 200,self.broker.status(path.split('/')[-1])
        kind = {'/api/projects':'projects','/api/threads':'threads','/api/thread':'thread',
                '/api/directories':'project_dirs'}.get(path)
        if not kind:
            return 404,{'error':{'code':'not_found','message':'Раздел не найден.'}}
        host = identifier(query.get('hostId',''))
        payload = {'source':source_of(query.get('source','codex'))}
        if kind == 'project_dirs' and payload['source'] != 'codex':
            raise ClientError('Каталоги относятся к локальным проектам Codex.')
        if query.get('projectId'):
            payload['projectId'] = identifier(query['projectId'])
        if kind == 'thread':
            payload['threadId'] = identifier(query.get('threadId',''))
            if query.get('cursor'):
                payload['cursor'] = read_string(query['cursor'],'cursor',minimum=1,maximum=4096)
        if kind == 'threads' and query.get('cursor'):
            payload['cursor'] = read_string(query['cursor'],'cursor',minimum=1,maximum=4096)
        return 202,self.broker.enqueue(secrets.token_hex(16),host,kind,payload)

    def post(self,path,body):
        if path == '/api/uploads/delete':
            return 200,self.uploads.delete(body.get('id'))
        if path == '/api/projects':
            if source_of(body.get('source','codex')) != 'codex':
                raise ClientError('Папки создаются только для локальных проектов Codex.')
            name = read_string(body.get('directoryName'),'directoryName',minimum=1,maximum=80)
            if name.startswith('.') or name != name.strip() or any(c in name for c in '/\\:') or any(ord(c)<32 for c in name):
                raise ClientError('Укажите имя подпапки без пути и служебных символов.')
            if body.get('mode') not in {'existing','create'}:
                raise ClientError('Выберите существующую папку или создание новой.')
            payload = {'source':'codex','directoryName':name,'mode':body['mode'],
                       'requestId':identifier(body.get('requestId'))}
            return 202,self.broker.enqueue(payload['requestId'],identifier(body.get('hostId')),'register_project',payload)
        if path not in {'/api/messages','/api/threads'}:
            return 404,{'error':{'code':'not_found','message':'Действие не найдено.'}}
        host = identifier(body.get('hostId'))
        text = read_string(body.get('text'),'text',minimum=0,maximum=32000)
        attachments = body.get('attachmentIds',[])
        if not isinstance(attachments,list) or len(attachments)>10:
            raise ClientError('Разрешено до 10 вложений.')
        attachments = [identifier(v) for v in attachments]
        source = source_of(body.get('source','codex'))
        if source == 'chatgpt' and (attachments or path == '/api/threads'):
            raise ClientError('Для ChatGPT пока доступны чтение и текстовые ответы в существующих чатах.')
        if len(set(attachments)) != len(attachments):
            raise ClientError('Вложение указано дважды.')
        if not text.strip() and not attachments:
            raise ClientError('Напишите сообщение или приложите файл.')
        payload = {'text':text,'attachmentIds':attachments,'requestId':identifier(body.get('requestId')),'source':source}
        if 'reasoning' in body:
            value = body['reasoning']
            if path != '/api/messages' or source != 'codex' or not isinstance(value, dict) or set(value) != {'model','effort'}:
                raise ClientError('Уровень размышления доступен в существующем чате Codex.')
            if attachments or not any(h['id'] == host and 'message' in h['capabilities']
                    and {'direct_turns', 'model_choice'}.intersection(h['capabilities']) for h in self.store.hosts()):
                raise ClientError('Этот компьютер принимает сообщения с настройками самого чата.')
            payload['reasoning'] = {key: read_string(value[key],key,minimum=1,maximum=size)
                                    for key,size in (('model',256),('effort',64))}
        if path == '/api/messages':
            payload['threadId'] = identifier(body.get('threadId'))
        else:
            payload['projectId'] = identifier(body.get('projectId'))
        return 202,self.broker.enqueue(payload['requestId'],host,
            'message' if path == '/api/messages' else 'new_thread',payload)

    def agent(self,path,body):
        host = identifier(body.get('hostId'))
        if path == '/agent/heartbeat':
            name = read_string(body.get('name'),'name',minimum=1,maximum=100)
            allowed = {'projects','threads','thread','message','new_thread','uploads','chatgpt_threads','chatgpt_thread','chatgpt_message',
                       'project_dirs','register_project','direct_turns','model_choice'}
            caps = body.get('capabilities',[])
            if not isinstance(caps,list) or any(v not in allowed for v in caps):
                raise ClientError('Некорректные возможности компьютера.')
            with self.store.transaction() as db:
                db.execute('UPDATE hosts SET name=?,last_seen=?,capabilities=? WHERE id=?',
                           (name,time.time(),json.dumps(caps),host))
            return 200,{'ok':True}
        if path == '/agent/result':
            result,error = body.get('result',{}),body.get('error')
            if not isinstance(result,dict) or (error is not None and not isinstance(error,dict)):
                raise ClientError('Некорректный ответ компьютера.')
            self.broker.finish(host,identifier(body.get('requestId')),body.get('state'),result,error)
            return 200,{'ok':True}
        return 404,{'error':{'code':'not_found','message':'Метод не найден.'}}

