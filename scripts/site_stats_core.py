#!/usr/bin/env python3
"""Read nginx snapshots and summarise them without changing the server.

The checkpoint follows content segments, not rotation filenames or timestamps.
It therefore survives rename/compression and also counts delayed log records.
"""

import collections
import datetime as dt
import gzip
import hashlib
import json
import math
import pathlib
import re
import sys
from urllib.parse import unquote, urlsplit


UTC = dt.timezone.utc
MAX_FILE_BYTES = 100 * 1024 * 1024
MAX_TOTAL_BYTES = 256 * 1024 * 1024
MONTHS = {name: number for number, name in enumerate(
    ('Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'), 1)}
LOG_ROW = re.compile(
    r'^(\S+) \S+ \S+ \[([^\]]+)\] "((?:[^"\\]|\\.)*)" '
    r'(\d{3}) (?:\d+|-) "(?:[^"\\]|\\.)*" "((?:[^"\\]|\\.)*)"(?: .*)?$')
AUTH_PATHS = {'/api/v1/auth/login', '/api/v1/auth/logout', '/api/v1/auth/access'}
STANDARD_METHODS = {'GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'}
AUTOMATION_UA = re.compile(
    r'bot|spider|crawler|scanner|headless|pandalytics|internetmeasurement|seoradar|'
    r'curl/|wget/|python[-/ ]|go-http-client|axios/|zgrab|nmap|sqlmap|masscan|scrapy|'
    r'libwww-perl|httpclient', re.IGNORECASE)
SCAN_TARGETS = (
    ('WordPress', re.compile(r'/(?:wp-admin(?:/|$)|wp-login\.php(?:/|$)|xmlrpc\.php(?:/|$)|wp-content/|wp-includes/)', re.I)),
    ('.env', re.compile(r'(?:^|/)\.env(?:[./]|$)', re.I)),
    ('.git', re.compile(r'(?:^|/)\.git(?:/|$)', re.I)),
    ('GeoServer', re.compile(r'(?:^|/)geoserver(?:/|$)', re.I)),
    ('WebUI', re.compile(r'(?:^|/)webui(?:/|$)', re.I)),
    ('PHPUnit', re.compile(r'(?:^|/)phpunit(?:/|$)|eval-stdin\.php', re.I)),
    ('Actuator', re.compile(r'(?:^|/)actuator(?:/|$)', re.I)),
    ('phpMyAdmin', re.compile(r'(?:^|/)(?:phpmyadmin|pma)(?:/|$)', re.I)),
    ('CGI', re.compile(r'(?:^|/)cgi-bin(?:/|$)', re.I)),
    ('Server status', re.compile(r'(?:^|/)(?:server-status|server-info)(?:/|$)', re.I)),
)
METRICS = (
    'pageLoads', 'assets', 'loginSubmissions', 'loginSuccess', 'loginRejected',
    'loginValidationErrors', 'loginRateLimited', 'loginCsrfRejected', 'loginServerErrors',
    'accessSubmissions', 'accessSuccess', 'workspaceAuthorized', 'workspaceAnonymous',
    'sessionChecks', 'logoutSuccess', 'redirects', 'notFound', 'invalidRequests',
    'serverErrors', 'automationRequests', 'scanRequests', 'declaredAutomationRequests',
)
API_ACTIONS = ('requests', 'invitations', 'groupApprovals', 'admin', 'profile', 'feedback', 'maxWebhook')


def _hash(data):
    return hashlib.sha256(data).hexdigest()


def _instant(value):
    if not isinstance(value, str):
        raise ValueError('Время должно быть строкой ISO 8601 с часовым поясом.')
    try:
        result = dt.datetime.fromisoformat(value.replace('Z', '+00:00'))
    except ValueError:
        raise ValueError('Некорректное время ISO 8601.') from None
    if result.utcoffset() is None:
        raise ValueError('У времени должен быть указан часовой пояс.')
    return result.astimezone(UTC)


def _iso(value):
    return value.astimezone(UTC).isoformat()


def _clean(value, limit=220):
    # A forged User-Agent must not emit terminal escapes or invisible controls.
    text = ''.join(char if char.isprintable() else '\\u%04x' % ord(char)
                   for char in value)
    return text[:limit]


def _checkpoint(value):
    if value is None:
        return None
    if not isinstance(value, dict) or type(value.get('version')) is not int or value['version'] != 1:
        raise ValueError('Неизвестный или повреждённый формат контрольной точки.')
    _instant(value.get('capturedAtUtc'))
    segments = value.get('segments')
    if not isinstance(segments, dict) or len(segments) > 10000:
        raise ValueError('Повреждён список сегментов контрольной точки.')
    for key, cursor in segments.items():
        if not isinstance(key, str) or not re.fullmatch(r'(?:app|default):[a-f0-9]{64}', key):
            raise ValueError('Повреждён идентификатор сегмента контрольной точки.')
        if (not isinstance(cursor, dict) or type(cursor.get('lineCount')) is not int
                or cursor['lineCount'] < 1 or not isinstance(cursor.get('anchor'), str)
                or not re.fullmatch(r'[a-f0-9]{64}', cursor['anchor'])):
            raise ValueError('Повреждена позиция в сегменте контрольной точки.')
    return value


def _timestamp(value):
    # Explicit English month mapping does not depend on the server's locale.
    match = re.fullmatch(r'(\d{2})/([A-Za-z]{3})/(\d{4}):(\d{2}):(\d{2}):(\d{2}) ([+-])(\d{2})(\d{2})', value)
    if not match or match[2] not in MONTHS:
        raise ValueError('Некорректное время строки журнала.')
    day, month, year, hour, minute, second, sign, offset_h, offset_m = match.groups()
    offset = dt.timedelta(hours=int(offset_h), minutes=int(offset_m))
    if sign == '-':
        offset = -offset
    zone = dt.timezone(offset)
    return dt.datetime(int(year), MONTHS[month], int(day), int(hour), int(minute),
                       int(second), tzinfo=zone).astimezone(UTC)


def _parse(raw):
    row = LOG_ROW.match(raw.decode('utf-8', errors='replace').rstrip('\r'))
    if row is None:
        return None
    ip, stamp, request, status, user_agent = row.groups()
    try:
        when = _timestamp(stamp)
    except ValueError:
        return None
    parts = request.split(' ')
    method = parts[0] if parts else ''
    normal = (len(parts) == 3 and parts[2].startswith('HTTP/')
              and method in STANDARD_METHODS)
    path = ''
    if len(parts) >= 2:
        try:
            path = urlsplit(parts[1]).path
        except ValueError:
            pass
    # Only static route names and scan labels leave this function in reports.
    scan_path = unquote(path)
    scan = next((label for label, pattern in SCAN_TARGETS if pattern.search(scan_path)), None)
    if not normal:
        scan = scan or 'Нестандартный протокол или метод'
    return {'when': when, 'ip': ip, 'ua': user_agent, 'method': method,
            'path': path, 'status': int(status), 'scan': scan,
            'declaredAutomation': bool(AUTOMATION_UA.search(user_agent))}


def _read_segments(log_dir):
    directory = pathlib.Path(log_dir)
    if not directory.is_dir():
        raise ValueError('Каталог журналов не найден: ' + str(directory))
    paths = sorted(set(directory.glob('access.log*'))
                   | set(directory.glob('peopleproject-access.log*')))
    segments, files, warnings = {}, [], []
    read_bytes = 0
    for path in paths:
        if path.is_symlink() or not path.is_file():
            raise ValueError('Ожидался обычный файл журнала: ' + str(path))
        opener = gzip.open if path.name.endswith('.gz') else open
        with opener(path, 'rb') as stream:
            data = stream.read(MAX_FILE_BYTES + 1)
        if len(data) > MAX_FILE_BYTES:
            raise ValueError('Журнал превышает предел чтения 100 МиБ: ' + str(path))
        read_bytes += len(data)
        if read_bytes > MAX_TOTAL_BYTES:
            raise ValueError('Общий размер журналов превышает предел чтения 256 МиБ.')
        lines = data.split(b'\n')[:-1]
        info = {'file': str(path), 'lineCount': len(lines),
                'incompleteBytes': len(data.rsplit(b'\n', 1)[-1]), 'parsedRows': 0,
                'unparsedRows': 0, 'duplicateSnapshot': False}
        files.append(info)
        if not lines:
            continue
        stream_name = 'app' if path.name.startswith('peopleproject-access.log') else 'default'
        key = stream_name + ':' + _hash(lines[0])
        candidate = {'key': key, 'lines': lines, 'info': info}
        previous = segments.get(key)
        if previous:
            shortest = min(len(lines), len(previous['lines']))
            if lines[:shortest] != previous['lines'][:shortest]:
                raise ValueError('Нельзя однозначно сопоставить дубли журналов: '
                                 + previous['info']['file'] + ' и ' + str(path))
            info['duplicateSnapshot'] = True
            if len(lines) > len(previous['lines']):
                previous['info']['duplicateSnapshot'] = True
                info['duplicateSnapshot'] = False
                segments[key] = candidate
        else:
            segments[key] = candidate
    if not paths:
        warnings.append('Файлы access.log и peopleproject-access.log не найдены.')
    elif not segments:
        warnings.append('В доступных журналах пока нет завершённых строк.')
    if any(info['incompleteBytes'] for info in files):
        warnings.append('Незавершённые последние строки отложены до следующей проверки.')
    return segments, files, warnings


def _auth_event(row):
    return {'timeUtc': _iso(row['when']), 'ip': _clean(row['ip'], 80),
            'method': _clean(row['method'], 12), 'path': row['path'],
            'status': row['status'], 'userAgent': _clean(row['ua'])}


def _summary(records):
    statuses, metrics = collections.Counter(), dict.fromkeys(METRICS, 0)
    actions = dict.fromkeys(API_ACTIONS, 0)
    sources, automation_sources, other_sources = set(), set(), set()
    scans, auth, successful = collections.Counter(), [], []
    for row in records:
        method, path, code = row['method'], row['path'], row['status']
        source = (row['ip'], row['ua'])
        service_event = method == 'POST' and path == '/api/v1/max/webhook' and 200 <= code < 300
        if not service_event:
            sources.add(source)
        statuses[str(code)] += 1
        automation = not service_event and (row['scan'] is not None or row['declaredAutomation'])
        if automation:
            automation_sources.add(source)
            metrics['automationRequests'] += 1
        elif not service_event:
            other_sources.add(source)
        if row['scan'] is not None:
            metrics['scanRequests'] += 1
            scans[row['scan']] += 1
        if row['declaredAutomation'] and not service_event:
            metrics['declaredAutomationRequests'] += 1
        metrics['redirects'] += int(300 <= code < 400 and code != 304)
        metrics['notFound'] += int(code == 404)
        metrics['invalidRequests'] += int(code == 400)
        metrics['serverErrors'] += int(500 <= code < 600)
        metrics['pageLoads'] += int(method == 'GET' and path in ('/', '/index.php') and code == 200)
        metrics['assets'] += int(path.startswith('/assets/') and code in (200, 304))
        if path in AUTH_PATHS:
            auth.append(row)
        if method == 'POST' and path == '/api/v1/auth/login':
            metrics['loginSubmissions'] += 1
            for name, condition in (
                ('loginSuccess', code == 200), ('loginRejected', code == 401),
                ('loginValidationErrors', code in (400, 422)), ('loginRateLimited', code == 429),
                ('loginCsrfRejected', code == 403), ('loginServerErrors', 500 <= code < 600),
            ):
                metrics[name] += int(condition)
            if code == 200:
                successful.append(row)
        if method == 'POST' and path == '/api/v1/auth/access':
            metrics['accessSubmissions'] += 1
            metrics['accessSuccess'] += int(code == 200)
        metrics['sessionChecks'] += int(method == 'GET' and path == '/api/v1/auth/session')
        metrics['workspaceAuthorized'] += int(method == 'GET' and path == '/api/v1/workspace' and code == 200)
        metrics['workspaceAnonymous'] += int(method == 'GET' and path == '/api/v1/workspace' and code == 401)
        metrics['logoutSuccess'] += int(method == 'POST' and path == '/api/v1/auth/logout' and code == 200)
        if method in ('POST', 'PATCH', 'PUT', 'DELETE') and 200 <= code < 300:
            category = None
            for prefix, name in (('/api/v1/requests', 'requests'), ('/api/v1/invitations', 'invitations'),
                                 ('/api/v1/group-approvals', 'groupApprovals'), ('/api/v1/admin', 'admin'),
                                 ('/api/v1/profile', 'profile'), ('/api/v1/feedback', 'feedback')):
                if path == prefix or path.startswith(prefix + '/'):
                    category = name
                    break
            if path == '/api/v1/max/webhook':
                category = 'maxWebhook'
            if category:
                actions[category] += 1
    by_time = lambda row: row['when']
    return {'requests': len(records), 'statuses': dict(sorted(statuses.items())), 'metrics': metrics,
            'uniqueSources': len(sources), 'automationSources': len(automation_sources),
            'otherSources': len(other_sources - automation_sources),
            'lastSuccessfulLogin': _auth_event(max(successful, key=by_time)) if successful else None,
            'recentAuth': [_auth_event(row) for row in sorted(auth, key=by_time)[-10:]],
            'topScanTargets': [{'target': label, 'requests': count} for label, count in scans.most_common(8)],
            'apiActions': actions}


def collect(log_dir, checkpoint=None, hours=24, now_iso=None):
    previous = _checkpoint(checkpoint)
    if isinstance(hours, bool) or not isinstance(hours, (float, int)) or not math.isfinite(hours) or not 0 < hours <= 876000:
        raise ValueError('Число часов должно быть положительным и конечным.')
    now = _instant(now_iso) if now_iso is not None else dt.datetime.now(UTC)
    start = now - dt.timedelta(hours=hours)
    segments, files, warnings = _read_segments(log_dir)
    old_segments = previous['segments'] if previous else {}
    if set(old_segments) - set(segments):
        warnings.append('Часть прежних сегментов журнала больше недоступна. Сводка содержит только '
                        'доступную историю; между проверками могли исчезнуть неучтённые записи.')
    if previous and _instant(previous['capturedAtUtc']) > now:
        warnings.append('Часы проверки идут раньше предыдущей контрольной точки; новые строки учитываются по позиции.')
    all_records, old_records, new_records = [], [], []
    next_segments = {}
    for key, segment in sorted(segments.items()):
        lines, info = segment['lines'], segment['info']
        cursor = old_segments.get(key)
        offset = 0
        if cursor:
            count = cursor['lineCount']
            if count <= len(lines) and _hash(lines[count - 1]) == cursor['anchor']:
                offset = count
            else:
                warnings.append('Сегмент журнала был усечён или переписан: ' + info['file']
                                + '. Его доступные строки заново считаются новыми.')
        for index, line in enumerate(lines):
            row = _parse(line)
            if row is None:
                info['unparsedRows'] += 1
                continue
            info['parsedRows'] += 1
            all_records.append(row)
            (old_records if index < offset else new_records).append(row)
        next_segments[key] = {'lineCount': len(lines), 'anchor': _hash(lines[-1])}
    unparsed = sum(info['unparsedRows'] for info in files)
    if unparsed:
        warnings.append(str(unparsed) + ' завершённых строк не соответствуют поддерживаемому формату nginx и не включены в счётчики.')
    return {'checkedAtUtc': _iso(now), 'windowStartUtc': _iso(start),
            'newSinceUtc': previous['capturedAtUtc'] if previous else None,
            'firstRun': previous is None, 'total': _summary(all_records),
            'window': _summary([row for row in all_records if start <= row['when'] <= now]),
            'old': _summary(old_records) if previous else None,
            'new': _summary(new_records) if previous else None,
            'checkpoint': {'version': 1, 'capturedAtUtc': _iso(now), 'segments': next_segments},
            'files': files, 'warnings': warnings}


if __name__ == '__main__':
    try:
        request = json.load(sys.stdin)
        if not isinstance(request, dict):
            raise ValueError('Ожидался JSON-объект параметров.')
        result = collect(request.get('logDir', '/var/log/nginx'), request.get('checkpoint'),
                         request.get('hours', 24), request.get('nowIso'))
        print(json.dumps(result, ensure_ascii=False, separators=(',', ':')))
    except (OSError, ValueError, RuntimeError, EOFError) as error:
        print('Не удалось собрать статистику: ' + _clean(str(error), 400), file=sys.stderr)
        sys.exit(1)
