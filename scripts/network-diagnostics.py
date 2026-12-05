#!/usr/bin/env python3
"""Collect a private Linux network report; never upload it or change networking.

Run manually on the intended connection. Comparing the observed public IPv4
with --expected-ip is a sanity check, not proof that every VPN is disabled.
"""
import argparse
import concurrent.futures
from datetime import datetime, timezone
import ipaddress
import json
import os
from pathlib import Path
import re
import shlex
import shutil
import signal
import socket
import ssl
import subprocess
import sys
import tempfile
import threading
import time
import urllib.error
import urllib.request


SOURCE_ENDPOINTS = ('https://api.ipify.org', 'https://ipv4.icanhazip.com')


def utc():
    return datetime.now(timezone.utc).isoformat()


def public_ipv4(value):
    try:
        address = ipaddress.IPv4Address(value)
        if not address.is_global or address.is_multicast or address.is_reserved:
            raise ValueError()
        return str(address)
    except (ValueError, ipaddress.AddressValueError):
        raise argparse.ArgumentTypeError('Нужен глобальный публичный IPv4-адрес.') from None


def commands(target, sudo_icmp=False):
    trace = ['-n', '-m', '30', '-q', '1', '-w', '1', target]
    return [
        ('mtr-300', ['mtr', '-n', '-c', '300', '-r', target], 360),
        ('ping-25', ['ping', '-c', '25', '-n', '-W', '2', target], 90),
        ('traceroute-udp', ['traceroute'] + trace, 45),
        ('traceroute-icmp', (['sudo', '-n'] if sudo_icmp else []) + ['traceroute', '-I'] + trace, 45),
        ('ssh-debug', ['ssh', '-vvv', '-F', '/dev/null', '-o', 'BatchMode=yes',
                       '-o', 'ConnectTimeout=15', '-o', 'ConnectionAttempts=1',
                       '-o', 'StrictHostKeyChecking=yes', '-o', 'PubkeyAuthentication=no',
                       '-o', 'PasswordAuthentication=no', '-o', 'KbdInteractiveAuthentication=no',
                       '-o', 'IdentityAgent=none', '-o', 'IdentityFile=none',
                       '-o', 'UpdateHostKeys=no', '-N', '-T', 'root@' + target], 25),
    ]


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, request, fp, code, message, headers, new_url):
        return None


def source_ip():
    opener = urllib.request.build_opener(
        urllib.request.ProxyHandler({}), NoRedirect(),
        urllib.request.HTTPSHandler(context=ssl.create_default_context()))
    attempts = []
    observed = []
    for endpoint in SOURCE_ENDPOINTS:
        attempt = {'url': endpoint, 'startedAtUtc': utc()}
        try:
            request = urllib.request.Request(endpoint, headers={
                'Accept': 'text/plain', 'User-Agent': 'PeopleProject network diagnostics'})
            with opener.open(request, timeout=10) as response:
                attempt['httpStatus'] = response.status
                body = response.read(129)
            if len(body) > 128:
                raise ValueError('SOURCE_RESPONSE_TOO_LONG')
            address = public_ipv4(body.decode('ascii').strip())
            attempt.update(status='ok', observedIp=address, finishedAtUtc=utc())
            attempts.append(attempt)
            observed.append(address)
        except (OSError, ValueError, argparse.ArgumentTypeError, urllib.error.URLError) as error:
            if isinstance(error, urllib.error.HTTPError):
                attempt['httpStatus'] = error.code
            attempt.update(status='failed', error=type(error).__name__ + ': ' + str(error),
                           finishedAtUtc=utc())
            attempts.append(attempt)
    return sorted(set(observed)), attempts


def private_directory(path, restrict_existing=True):
    if path.is_symlink():
        raise OSError('Refusing a symlink output directory')
    existed = path.exists()
    path.mkdir(mode=0o700, exist_ok=True)
    if not path.is_dir() or path.stat().st_uid != os.getuid():
        raise OSError('Output directory must belong to the current user')
    if restrict_existing or not existed:
        path.chmod(0o700)


def atomic_text(path, content):
    descriptor, temporary = tempfile.mkstemp(prefix='.' + path.name + '.', dir=path.parent)
    try:
        os.fchmod(descriptor, 0o600)
        with os.fdopen(descriptor, 'w', encoding='utf-8') as stream:
            stream.write(content)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(temporary, path)
        descriptor = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
        try:
            os.fsync(descriptor)
        finally:
            os.close(descriptor)
    finally:
        if os.path.exists(temporary):
            os.unlink(temporary)


def sanitise(text, home, hostname):
    # MTR may truncate the hostname, so matching its header is essential too.
    text = re.sub(r'(?m)^(HOST:\s*)\S+', r'\1[LOCAL_PC]', text)
    if home and home != '/':
        text = text.replace(home, '[HOME]')
    text = re.sub(r'/home/[^/\s\'"<>:]+', '[HOME]', text)
    if hostname:
        text = text.replace(hostname, '[LOCAL_PC]')
    # Do not publish credentials if a proxy URL happens to appear in an error.
    return re.sub(r'(https?://)[^/\s@]+@', r'\1[REDACTED]@', text)


def sudo_validation():
    result = {'requested': True, 'startedAtUtc': utc(), 'command': 'sudo -v'}
    if not shutil.which('sudo') or not shutil.which('traceroute'):
        result.update(status='unavailable', exitCode=None)
    else:
        print('Для ICMP traceroute sudo запросит пароль в терминале. Скрипт его не записывает.', flush=True)
        try:
            # Inherit the terminal: never capture, pipe or store the password.
            completed = subprocess.run(['sudo', '-v'], timeout=120, check=False)
            result.update(status='ok' if completed.returncode == 0 else 'failed',
                          exitCode=completed.returncode)
        except (OSError, subprocess.TimeoutExpired) as error:
            result.update(status='failed', exitCode=None, error=type(error).__name__)
    result['finishedAtUtc'] = utc()
    return result


def terminate(process, own_session=True):
    notices = []
    for sig in (signal.SIGTERM, signal.SIGKILL):
        if process.poll() is not None:
            return notices
        try:
            if own_session:
                os.killpg(process.pid, sig)
            elif sig == signal.SIGTERM:
                # sudo relays TERM to its command; never signal the parent's group.
                process.terminate()
            else:
                process.kill()
        except ProcessLookupError:
            pass
        except OSError as error:
            notices.append(sig.name + ': ' + type(error).__name__)
        try:
            process.wait(timeout=5)
            return notices
        except subprocess.TimeoutExpired:
            pass
    notices.append('Process did not exit within the bounded cleanup period')
    return notices


def run_command(spec, folder, stop, skip_reason=None):
    name, command, timeout = spec
    command = list(command)
    executable = shutil.which(command[0])
    # A new session loses the TTY-bound sudo timestamp created by sudo -v.
    own_session = Path(command[0]).name != 'sudo'
    result = {'name': name, 'command': shlex.join(command), 'timeoutSeconds': timeout,
              'startedAtUtc': utc(), 'exitCode': None, 'log': name + '.raw.txt',
              'newSession': own_session}
    tick = time.monotonic()
    path = folder / result['log']
    # The directory is private, and each command owns its distinct raw log.
    descriptor = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    with os.fdopen(descriptor, 'w', encoding='utf-8') as log:
        log.write('Command: ' + result['command'] + '\nUTC start: ' + result['startedAtUtc'] + '\n\n')
        log.flush()
        if skip_reason or stop.is_set():
            result.update(status='not-run', reason=skip_reason or 'Interrupted before launch')
        elif executable is None:
            result.update(status='missing-tool', reason='Executable not found: ' + command[0])
        else:
            try:
                # sudo -n retains the terminal for its cached timestamp; it cannot prompt.
                # Other commands have no stdin. No password or shell is captured.
                process = subprocess.Popen(command, executable=executable,
                                           stdin=subprocess.DEVNULL if own_session else None,
                                           stdout=log, stderr=subprocess.STDOUT, start_new_session=own_session)
                while process.poll() is None:
                    if stop.wait(0.2):
                        result['status'] = 'interrupted'
                        result['cleanupNotices'] = terminate(process, own_session)
                        break
                    if time.monotonic() - tick >= timeout:
                        result['status'] = 'timeout'
                        result['cleanupNotices'] = terminate(process, own_session)
                        break
                result['exitCode'] = process.poll()
                if result['exitCode'] is None:
                    result['reason'] = 'Collector cleanup deadline expired; process termination is not confirmed'
                result.setdefault('status', 'ok' if process.returncode == 0 else 'failed')
            except OSError as error:
                result.update(status='launch-failed', reason=type(error).__name__ + ': ' + str(error))
        result.update(finishedAtUtc=utc(), durationSeconds=round(time.monotonic() - tick, 3))
        if result.get('reason'):
            log.write('\nNotices: ' + result['reason'] + '\n')
        log.write('\nUTC end: ' + result['finishedAtUtc'] + '\nExit code: ' + str(result['exitCode'])
                  + '\nStatus: ' + result['status'] + '\n')
    return result


def collect(specs, folder, sudo, report):
    stop = threading.Event()
    results = []
    pool = concurrent.futures.ThreadPoolExecutor(max_workers=4)
    futures = {}
    try:
        for spec in specs:
            reason = None
            if spec[0] == 'traceroute-icmp' and sudo.get('requested') and sudo.get('status') != 'ok':
                reason = 'sudo -v did not succeed; privileged ICMP probe was not launched'
            future = pool.submit(run_command, spec, folder, stop, reason)
            futures[future] = spec[0]
        pending = set(futures)
        progress = time.monotonic()
        while pending:
            done, pending = concurrent.futures.wait(pending, timeout=1,
                                                    return_when=concurrent.futures.FIRST_COMPLETED)
            for future in done:
                result = future.result()
                results.append(result)
                print(result['name'] + ': ' + result['status'] + ', exit=' + str(result['exitCode']), flush=True)
            if time.monotonic() - progress >= 30:
                active = [futures[future] for future in pending]
                message = 'Ожидаются: ' + ', '.join(active) + '.'
                if 'mtr-300' in active:
                    message += ' MTR запрошен на 300 циклов; не прерывайте сбор.'
                print(message, flush=True)
                progress = time.monotonic()
    except KeyboardInterrupt:
        report.update(status='partial', reason='Interrupted by the user')
        print('\nОстановка диагностики; сохраняю частичный отчёт.', flush=True)
        stop.set()
    finally:
        pool.shutdown(wait=True)
        for future in futures:
            if future.done() and not any(item['name'] == futures[future] for item in results):
                results.append(future.result())
    return sorted(results, key=lambda item: next(i for i, spec in enumerate(specs) if spec[0] == item['name']))


def render(report, folder):
    text = [
        'Сетевая диагностика с пользовательского ПК',
        'Режим: ' + ('только ICMP traceroute' if report.get('mode') == 'icmp-only' else 'полный сбор'),
        'Статус отчёта: ' + report['status'],
        'UTC начало: ' + report['startedAtUtc'], 'UTC конец: ' + report['finishedAtUtc'],
        'Цель: ' + report['target'],
        'Ожидаемый исходящий IPv4: ' + (report['expectedIp'] or 'не задан'),
        'Наблюдаемые исходящие IPv4: ' + (', '.join(report['observedIps']) or 'не определены'),
        'Проверка источника: ' + report['sourceStatus'],
        'Это проверка соответствия источника, а не доказательство выключенного VPN.',
        'Источник HTTPS-запроса не доказывает совпадение маршрутов ICMP/SSH. HTTP_PROXY из среды не используется.',
        'Сеть, VPN, роутер и настройки системы скриптом не изменялись. Отчёт никуда не отправлялся.',
        'Traceroute: максимум 30 хопов, один запрос/хоп, ожидание 1 с (-m30 -q1 -w1).',
        'Промежуточные * и потери MTR сами по себе не доказывают фильтрацию или место обрыва.',
        'Сырьё хранится локально в приватных .raw.txt. Для передачи предназначен этот report.txt.',
    ]
    if report.get('mode') != 'icmp-only':
        text += ['MTR: запрошено 300 циклов; фактическое число смотрите в столбце Snt. Таймаут 360 с.',
                 'SSH: без пароля/ключей/агента/команд; неизвестный ключ хоста не принимается автоматически.']
    if report.get('reason'):
        text += ['Причина частичного отчёта: ' + report['reason']]
    if report.get('sourceNotice'):
        text += ['Примечание к источнику: ' + report['sourceNotice']]
    text += ['', 'Проверка исходящего адреса:', json.dumps(report['sourceLookups'], ensure_ascii=False, indent=2),
             '', 'Проверка sudo:', json.dumps(report['sudo'], ensure_ascii=False, indent=2)]
    for result in report['results']:
        text += ['', '=' * 64, json.dumps(result, ensure_ascii=False, indent=2),
                 '', (folder / result['log']).read_text(encoding='utf-8', errors='replace')]
    return sanitise('\n'.join(text) + '\n', str(Path.home()), socket.gethostname())


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--target', required=True, type=public_ipv4, help='Публичный IPv4 проверяемого сервера')
    parser.add_argument('--expected-ip', type=public_ipv4, help='Ожидаемый внешний IPv4 подключения без VPN')
    parser.add_argument('--sudo-icmp', action='store_true', help='После проверки источника запросить sudo для ICMP traceroute')
    parser.add_argument('--icmp-only', action='store_true', help='Только ICMP traceroute и проверка источника; сохранить отдельный latest-icmp-report.txt')
    parser.add_argument('--dry-run', action='store_true', help='Только показать план: без сети, sudo и файлов')
    args = parser.parse_args(argv)
    specs = commands(args.target, args.sudo_icmp)
    if args.icmp_only:
        specs = [spec for spec in specs if spec[0] == 'traceroute-icmp']
    latest_name = 'latest-icmp-report.txt' if args.icmp_only else 'latest-report.txt'
    if args.dry_run:
        print('DRY RUN: сеть, sudo и файловые операции не выполняются.')
        print('Сначала HTTPS-проверка источника: ' + ', '.join(SOURCE_ENDPOINTS))
        print('Ожидаемый IPv4: ' + (args.expected_ip or 'не задан; источник только фиксируется'))
        print('При конфликте наблюдаемых IPv4: частичный отчёт, долгие проверки не запускаются.')
        print('Если оба IP-сервиса недоступны: UNVERIFIED, диагностика продолжается без гарантии источника.')
        if args.sudo_icmp:
            print('Если нет конфликта источника: sudo -v с вводом в терминале, без записи пароля.')
        for name, command, timeout in specs:
            print(name + ' (timeout ' + str(timeout) + 's): ' + shlex.join(command))
        print('Вывод: <REPO>/.local/network-diagnostics/<UTCtimestamp>/report.txt и ' + latest_name + ' (0600).')
        return 0
    if not sys.platform.startswith('linux'):
        parser.error('Скрипт предназначен для Linux.')
    os.umask(0o077)
    started = utc()
    print('Проверяю исходящий публичный IPv4 перед долгой диагностикой…', flush=True)
    observed, lookups = source_ip()
    root = Path(__file__).resolve().parents[1]
    private_directory(root / '.local', restrict_existing=False)
    base = root / '.local' / 'network-diagnostics'
    private_directory(base)
    folder = base / datetime.now(timezone.utc).strftime('%Y%m%dT%H%M%S.%fZ')
    private_directory(folder)
    source_status = ('unverified' if not observed else 'conflict' if len(observed) > 1 else
                     'mismatch' if args.expected_ip and observed[0] != args.expected_ip else
                     'matched' if args.expected_ip else 'observed-only')
    report = {'status': 'complete', 'mode': 'icmp-only' if args.icmp_only else 'full',
              'startedAtUtc': started, 'target': args.target,
              'expectedIp': args.expected_ip, 'observedIps': observed, 'sourceStatus': source_status,
              'sourceLookups': lookups, 'sudo': {'requested': args.sudo_icmp, 'status': 'not-run'}, 'results': []}
    if source_status in ['conflict', 'mismatch']:
        report.update(status='partial', reason='Наблюдаемые исходящие IPv4 конфликтуют друг с другом' if
                      source_status == 'conflict' else 'Исходящий IPv4 отличается от ожидаемого; долгие проверки не запускались')
        print(report['reason'] + '.', flush=True)
    else:
        if not observed:
            report['sourceNotice'] = 'UNVERIFIED: IP-сервисы недоступны. Ожидаемый WAN, если указан, взят из аргумента пользователя; источник не подтверждён.'
            print(report['sourceNotice'], flush=True)
        else:
            print('Наблюдаемый исходящий IPv4: ' + observed[0], flush=True)
        print('Проверка ICMP займёт около минуты.' if args.icmp_only else 'Сбор займёт около 5–6 минут.', flush=True)
        try:
            if args.sudo_icmp:
                report['sudo'] = sudo_validation()
            report['results'] = collect(specs, folder, report['sudo'], report)
        except KeyboardInterrupt:
            report.update(status='partial', reason='Interrupted during sudo validation')
    report['finishedAtUtc'] = utc()
    shared = render(report, folder)
    atomic_text(folder / 'report.txt', shared)
    atomic_text(base / latest_name, shared)
    print('Отчёт: ' + str(folder / 'report.txt'), flush=True)
    print('Последний отчёт: ' + str(base / latest_name), flush=True)
    return 0


if __name__ == '__main__':
    try:
        raise SystemExit(main())
    except OSError as error:
        print('Не удалось сохранить диагностику: ' + type(error).__name__, file=sys.stderr)
        raise SystemExit(1)
