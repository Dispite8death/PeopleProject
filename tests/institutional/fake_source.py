"""Read-only fake directory/CAS server; never contacts university infrastructure."""
from http.server import BaseHTTPRequestHandler
from urllib.parse import parse_qs, urlparse
import json


def handler_class(state):
    """Returns a handler closing over only synthetic test data and counters."""
    class Handler(BaseHTTPRequestHandler):
        def log_message(self, _format, *_args):
            """Suppresses request URLs so even synthetic ticket values are not logged."""
            return

        def do_GET(self):
            """Implements bounded directory export and CAS serviceValidate for the test."""
            path = urlparse(self.path).path
            if path == '/directory':
                if self.headers.get('Authorization') != 'Bearer ' + state['token']:
                    self.send_error(403)
                    return
                body = json.dumps(state['document']).encode()
                self.send_response(200)
                self.send_header('Content-Type', 'application/json')
            elif path == '/cas/serviceValidate':
                state['validations'] += 1
                ticket = parse_qs(urlparse(self.path).query).get('ticket', [''])[0]
                principal = {'ST-new-student': 'student-new-principal', 'ST-teacher-only': 'teacher-new-principal',
                    'ST-unknown': 'unknown-principal', 'ST-disabled-student': 'student-principal'}.get(ticket)
                inside = '<cas:authenticationFailure code="INVALID_TICKET"/>'
                if principal and ticket not in state['used']:
                    inside = '<cas:authenticationSuccess><cas:user>' + principal + '</cas:user></cas:authenticationSuccess>'
                    state['used'].add(ticket)
                body = ('<cas:serviceResponse xmlns:cas="http://www.yale.edu/tp/cas">' + inside + '</cas:serviceResponse>').encode()
                self.send_response(200)
                self.send_header('Content-Type', 'application/xml')
            else:
                self.send_error(404)
                return
            self.send_header('Content-Length', str(len(body)))
            self.end_headers()
            self.wfile.write(body)
    return Handler
