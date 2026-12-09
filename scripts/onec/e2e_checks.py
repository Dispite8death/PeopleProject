"""Настоящий HTTP/PDO/native-MVC проход; отправитель1С пока синтетический HTTP-клиент, не имитация runtime1С."""
from datetime import datetime, timedelta, timezone
from html.parser import HTMLParser
import http.cookiejar
import json
import urllib.error
import urllib.request
import uuid
from e2e_setup import TEACHER, TEACHER_NAME, php


class NoRedirect(urllib.request.HTTPRedirectHandler):
    """Не позволяет тесту незаметно перейти с loopback на произвольную страницу."""
    def redirect_request(self, request, file, code, message, headers, target):
        """303/302 возвращаются вызывающему коду, не создавая внешний запрос."""
        return None


class Form(HTMLParser):
    """Читает только настоящую data-events-form из HTML карточки; hidden CSRF не угадывается из session."""
    def __init__(self, html):
        super().__init__()
        self.action, self.values, self.buttons, self.inside = '', {}, [], False
        self.feed(html)

    def handle_starttag(self, tag, attributes):
        """Сохраняет action/hidden-поля и разрешённые кнопки, не выполняя JavaScript."""
        attrs = dict(attributes)
        if tag == 'form' and 'data-events-form' in attrs:
            self.inside, self.action = True, attrs.get('action', '')
        if self.inside and tag == 'input' and attrs.get('name'):
            self.values[attrs['name']] = attrs.get('value', '')
        if self.inside and tag == 'button' and attrs.get('name') == 'action':
            self.buttons.append(attrs.get('value'))

    def handle_endtag(self, tag):
        """Закрывает только текущую events-form."""
        if tag == 'form':
            self.inside = False


class Client:
    """Независимый браузер с cookie jar; сервисный клиент создаётся отдельно и cookie не получает."""
    def __init__(self, base, checker):
        self.base, self.checker = base, checker
        self.opener = urllib.request.build_opener(urllib.request.ProxyHandler({}),
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()), NoRedirect())

    def call(self, path, data=None, expected=200, headers=None):
        """Печатает при сбое только безопасные operation/status; тело/токен в исключение не попадают."""
        values = {'Accept': 'text/html'} | (headers or {})
        body = None if data is None else json.dumps(data).encode()
        if data is not None:
            values['Content-Type'] = 'application/json'
        request = urllib.request.Request(self.base + path, data=body, headers=values)
        try:
            response = self.opener.open(request, timeout=15)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            text = response.read().decode()
            self.checker(response.status == expected, f'E2E {path.split("?")[0]} expected{expected}, received{response.status}')
            return text

    def student(self, alias):
        """Выбирает только явный synthetic principal в собственной fixture-точке, не входит в настоящий ЛК."""
        self.call('/__e2e/student/' + alias, expected=303)
        return self.call('/events')


class Run:
    """Собирает проверенные факты; письмо/MAX ни один метод не вызывает."""
    def __init__(self, base, config):
        self.base, self.config, self.count = base, config, 0

    def check(self, condition, message):
        """Учитывает факт либо останавливается на безопасной метке без персональных/секретных данных."""
        if not condition:
            raise AssertionError(message)
        self.count += 1

    def service(self, method, packet, key=None, expected=200):
        """Использует настоящий Bearer/TLS-loopback API; UUID и ФИО только тестовые server-owned значения."""
        client = Client(self.base, self.check)
        headers = {'Accept': 'application/json', 'Authorization': 'Bearer ' + self.config['integrations']['onec']['token']}
        if key:
            headers['Idempotency-Key'] = key
        body = {'schemaVersion': 1, 'instructorExternalId': TEACHER, 'instructorName': TEACHER_NAME} | packet
        text = client.call('/events/service/onec/v1/' + method, body, expected, headers)
        value = json.loads(text)
        self.check(value.get('ok') is (expected < 400), 'E2E API has explicit result envelope')
        return value.get('data', value.get('error'))

    def execute(self):
        """APIcreate→DBinvites→настоящий studentMVC→ответы/резерв/автозамена; после теста runner отдельно очищает только fixture."""
        Client(self.base, self.check).call('/events', expected=401)
        groups = self.service('groups/query', {})
        self.check({group['externalId'] for group in groups['groups']} == {'group-one', 'group-two'}, 'Source catalogue is synthetic and selectable')
        start = datetime.now(timezone.utc).replace(microsecond=0) + timedelta(days=14)
        packet = {'externalId': 'e2e-http-validation', 'request': {'title': '[E2E] Проверка всей цепочки',
            'description': 'Только вымышленные участники; никаких внешних отправок.', 'type': 'event', 'location': 'Тестовая аудитория',
            'startsAt': start.isoformat(), 'endsAt': (start + timedelta(hours=1)).isoformat(), 'audience': 'selected',
            'groupExternalIds': ['group-one'], 'limit': 1}}
        created = self.service('requests', packet, 'e2e-create-replay-0001', 201)
        self.service('requests', packet, 'e2e-create-replay-0001')
        state = json.loads(php('scripts/onec/e2e_seed.php', 'status'))
        self.check(len(state['requests']) == 1 and created['workflow'] == 'direct' and len(state['invitations']) == 3,
            'One direct event immediately yields three invitations without group approval')
        self.student_flow(created, packet)
        self.check(not state['emailJobs'] and not state['maxJobs'], 'No initial email or MAX delivery jobs')
        return {'checksCount': self.count, 'directInvitations': 3, 'nativeRouterView': True,
            'studentPrivacy': True, 'authorNameWithoutPlatformId': True, 'acceptedReserveDeclineAndFifo': True,
            'actualOnecUiUsedForThisAutomaticRun': False, 'syntheticLoopbackOnly': True, 'externalDelivery': False}

    def student_flow(self, created, packet):
        """Три независимые fixture-сессии отвечают через реальную MVC-форму/CSRF; чужая группа получает404."""
        request_path = '/events/requests/' + created['requestId']
        outsider = Client(self.base, self.check)
        listing = outsider.student('outsider')
        self.check(packet['request']['title'] not in listing, 'Non-invited student list does not reveal event')
        outsider.call(request_path, expected=404, headers={'Accept': 'application/json'})
        students = [Client(self.base, self.check) for _ in range(3)]
        forms = []
        for client, alias in zip(students, ['one', 'two', 'three']):
            listing = client.student(alias)
            self.check(packet['request']['title'] in listing and TEACHER_NAME in listing and TEACHER not in listing,
                'Only invited profile sees title and organiser name without platform UUID')
            html = client.call(request_path)
            self.check('authorId' not in html and 'instructorExternalId' not in html and 'data-events-module' in html,
                'Native layout and module expose no internal author identifiers')
            forms.append(Form(html))
        bad = forms[0].values | {'action': 'accept', '_csrf': 'invalid'}
        students[0].call(forms[0].action, bad, 403, {'Accept': 'application/json'})
        self.respond(students[0], forms[0], 'accept')
        form_two = Form(students[1].call(request_path))
        self.check('reserve' in form_two.buttons and 'accept' not in form_two.buttons, 'Full event explicitly offers reserve instead of silent acceptance')
        students[1].call(forms[0].action, form_two.values | {'action': 'withdraw'}, 404, {'Accept': 'application/json'})
        self.respond(students[1], form_two, 'reserve')
        self.respond(students[2], forms[2], 'decline')
        before = json.loads(php('scripts/onec/e2e_seed.php', 'status'))
        responses = {row['user_id']: row['response'] for row in before['invitations']}
        self.check(responses == {'student': 'accepted', 'student2': 'reserved', 'student3': 'declined'}, 'MVC persists acceptance/reserve/decline in real PDO database')
        self.respond(students[0], Form(students[0].call(request_path)), 'withdraw')
        after = json.loads(php('scripts/onec/e2e_seed.php', 'status'))
        responses = {row['user_id']: row['response'] for row in after['invitations']}
        self.check(responses == {'student': 'withdrawn', 'student2': 'accepted', 'student3': 'declined'}, 'FIFO replacement occurs through existing domain rules')
        self.check(not after['emailJobs'] and not after['maxJobs'], 'Responses/FIFO create no real delivery jobs')

    def respond(self, client, form, action):
        """Использует csrf/operationKey из настоящей формы; HTML не изменяется и бизнес-команда не вызывается напрямую."""
        self.check(action in form.buttons and bool(form.action) and bool(form.values.get('_csrf')), 'Requested action is server-rendered with CSRF')
        body = form.values | {'action': action}
        result = json.loads(client.call(form.action, body, headers={'Accept': 'application/json'}))
        self.check(result.get('ok') is True and result.get('redirect', '').startswith('/events/requests/'), 'MVC command returns own-card redirect')
