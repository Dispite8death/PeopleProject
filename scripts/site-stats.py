#!/usr/bin/env python3
"""Read nginx statistics locally or through SSH, retaining a private baseline."""
import argparse
import contextlib
import datetime as dt
import fcntl
import hashlib
import json
import math
import os
from pathlib import Path
import re
import shlex
import shutil
import stat
import subprocess
import sys
import tempfile

import site_stats_core


ROOT = Path(__file__).resolve().parent.parent
MAGADAN = dt.timezone(dt.timedelta(hours=11), 'Магадан')
STATE_VERSION = 1


def arguments(argv=None):
    parser = argparse.ArgumentParser(description='Статистика ПОКЕМОН: входы, боты и новые записи nginx.')
    parser.add_argument('--host', default='root@89.125.117.87', help='SSH-пользователь и сервер (по умолчанию root@89.125.117.87).')
    parser.add_argument('--port', type=int, default=22, help='Порт SSH, по умолчанию 22.')
    parser.add_argument('--identity', type=Path, help='SSH-ключ; без параметра SSH сам выбирает ключ.')
    parser.add_argument('--known-hosts', type=Path, help='Проверенный файл известных SSH-хостов.')
    parser.add_argument('--local', action='store_true', help='Читать журналы на этом компьютере, без SSH.')
    parser.add_argument('--log-dir', default='/var/log/nginx', help='Каталог журналов на сервере.')
    parser.add_argument('--hours', type=float, default=24, help='Период дополнительной сводки в часах, по умолчанию 24.')
    parser.add_argument('--state-dir', type=Path, help='Отдельный каталог состояния вместо .local/site-stats/<сервер>.')
    parser.add_argument('--no-save', action='store_true', help='Показать сводку, не отмечая новые записи просмотренными.')
    parser.add_argument('--reset-baseline', action='store_true', help='Начать новую точку отсчёта; прежнее состояние сохраняется отдельно.')
    parser.add_argument('--json', action='store_true', help='Вывести JSON вместо таблицы.')
    args = parser.parse_args(argv)
    if not math.isfinite(args.hours) or not 0 < args.hours <= 87600:
        parser.error('--hours должен быть положительным числом не больше 87600.')
    if not 1 <= args.port <= 65535:
        parser.error('--port должен быть в диапазоне 1–65535.')
    if not re.fullmatch(r'[A-Za-z0-9_][A-Za-z0-9_.@:\[\]-]*', args.host):
        parser.error('Недопустимый SSH-хост. Пример: root@89.125.117.87.')
    if not Path(args.log_dir).is_absolute():
        parser.error('--log-dir должен быть абсолютным путём.')
    return args


def private_directory(path):
    path = path.expanduser().absolute()
    if any(part.is_symlink() for part in [path, *path.parents]):
        raise ValueError('Каталог состояния не должен проходить через символическую ссылку.')
    path.mkdir(parents=True, mode=0o700, exist_ok=True)
    if not path.is_dir() or path.stat().st_uid != os.getuid():
        raise ValueError('Каталог состояния должен принадлежать текущему пользователю.')
    path.chmod(0o700)
    return path


@contextlib.contextmanager
def state_lock(directory):
    descriptor = os.open(directory / '.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    try:
        if not stat.S_ISREG(os.fstat(descriptor).st_mode) or os.fstat(descriptor).st_uid != os.getuid():
            raise ValueError('Небезопасный файл блокировки состояния.')
        os.fchmod(descriptor, 0o600)
        try:
            fcntl.flock(descriptor, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise ValueError('Другая проверка этого сервера уже выполняется. Дождитесь её завершения.') from None
        yield
    finally:
        os.close(descriptor)


def atomic_bytes(path, data):
    descriptor, name = tempfile.mkstemp(prefix='.' + path.name + '.', dir=path.parent)
    try:
        os.fchmod(descriptor, 0o600)
        with os.fdopen(descriptor, 'wb') as stream:
            stream.write(data)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(name, path)
    finally:
        if os.path.exists(name):
            os.unlink(name)


def json_bytes(data):
    return (json.dumps(data, ensure_ascii=False, indent=2) + '\n').encode('utf-8')


def read_private(path):
    if path.is_symlink() or not path.is_file() or path.stat().st_uid != os.getuid():
        raise ValueError('Небезопасный файл состояния: ' + str(path))
    return path.read_bytes()


def load_state(path, target):
    if not path.exists() and not path.is_symlink():
        return None
    try:
        state = json.loads(read_private(path))
    except json.JSONDecodeError:
        raise ValueError('Файл состояния повреждён. Сохраните его и используйте --reset-baseline для новой точки отсчёта.') from None
    if not isinstance(state, dict) or state.get('version') != STATE_VERSION or state.get('target') != target or not isinstance(state.get('collector'), dict):
        raise ValueError('Состояние относится к другому серверу или имеет неподдерживаемый формат. Используйте отдельный --state-dir.')
    return state


def clean(value, limit=180):
    # Treat access-log strings as data, never terminal escape sequences.
    return ''.join(c if c.isprintable() else ' ' for c in str(value))[:limit]


def local_time(value):
    if not value:
        return 'нет записей'
    when = dt.datetime.fromisoformat(value.replace('Z', '+00:00'))
    return when.astimezone(MAGADAN).strftime('%d.%m.%Y %H:%M:%S')


def remote_collect(args, checkpoint):
    request = {'logDir': args.log_dir, 'checkpoint': checkpoint, 'hours': args.hours}
    source = Path(site_stats_core.__file__).read_text(encoding='utf-8')
    with tempfile.TemporaryDirectory(prefix='peopleproject-stats-') as temporary:
        command = ['ssh', '-T', '-p', str(args.port), '-o', 'BatchMode=yes',
                   '-o', 'ConnectTimeout=10', '-o', 'ConnectionAttempts=1',
                   '-o', 'ServerAliveInterval=10', '-o', 'ServerAliveCountMax=2',
                   '-o', 'StrictHostKeyChecking=yes', '-o', 'ClearAllForwardings=yes',
                   '-o', 'LogLevel=ERROR']
        known = args.known_hosts
        if known is None:
            bundled_known = ROOT / '.local/deploy/adminvps-402820/known_hosts'
            known = bundled_known if bundled_known.is_file() else None
        if known is not None:
            # OpenSSH re-parses this option internally. Keep its path free of spaces.
            copied = Path(temporary) / 'known_hosts'
            shutil.copyfile(known.expanduser(), copied)
            copied.chmod(0o600)
            command += ['-o', 'UserKnownHostsFile=' + str(copied)]
        if args.identity is not None:
            key = args.identity.expanduser()
            if not key.is_file():
                raise ValueError('SSH-ключ не найден: ' + str(key))
            command += ['-i', str(key), '-o', 'IdentitiesOnly=yes']
        command += [args.host, 'python3 -c ' + shlex.quote(source)]
        try:
            response = subprocess.run(command, input=json.dumps(request), text=True,
                                      capture_output=True, timeout=60, check=False)
        except subprocess.TimeoutExpired:
            raise ValueError('Сервер не ответил за 60 секунд. Точка отсчёта не изменена.') from None
    if response.returncode:
        detail = clean(response.stderr.strip(), 500) or 'код выхода ' + str(response.returncode)
        raise ValueError('Не удалось прочитать журналы по SSH: ' + detail + '\nПроверь обычный SSH-вход; при необходимости укажи --identity. Точка отсчёта не изменена.')
    try:
        result = json.loads(response.stdout)
    except json.JSONDecodeError:
        raise ValueError('Сервер вернул некорректную сводку. Точка отсчёта не изменена.') from None
    return result


def validate_report(report):
    if not isinstance(report, dict) or not isinstance(report.get('checkpoint'), dict):
        raise ValueError('Некорректное состояние в ответе сборщика.')
    for key in ['total', 'window']:
        if not isinstance(report.get(key), dict) or not isinstance(report[key].get('metrics'), dict):
            raise ValueError('Некорректная сводка: ' + key)
    if report.get('new') is not None and not isinstance(report['new'], dict):
        raise ValueError('Некорректная сводка новых записей.')
    for key in ['checkedAtUtc', 'windowStartUtc']:
        local_time(report.get(key))


def render(report, target, saved):
    columns = [report.get('old'), report.get('new'), report['total'], report['window']]
    labels = [('Всего запросов', None), ('Открытия главной страницы', 'pageLoads'),
              ('Загрузки ресурсов: CSS / JS / изображения', 'assets'),
              ('Отправки формы входа', 'loginSubmissions'), ('Успешные входы', 'loginSuccess'),
              ('Неверные данные входа / неактивная учётка', 'loginRejected'),
              ('Ошибки заполнения формы', 'loginValidationErrors'),
              ('Вход: отклонено защитой CSRF', 'loginCsrfRejected'),
              ('Вход: превышен лимит попыток', 'loginRateLimited'),
              ('Вход: ошибки сервера', 'loginServerErrors'),
              ('Вход: прочие ответы, включая редиректы', 'loginOtherResponses'),
              ('Кабинет с авторизацией', 'workspaceAuthorized'),
              ('Кабинет без авторизации', 'workspaceAnonymous'),
              ('Проверки сессии / получение CSRF', 'sessionChecks'),
              ('Успешные выходы из учётки', 'logoutSuccess'),
              ('Отправки формы установки пароля', 'accessSubmissions'),
              ('Установка пароля по ссылке: успешно', 'accessSuccess'),
              ('Запросы ботов / сканеров по признакам', 'automationRequests'),
              ('Из них поиск служебных адресов', 'scanRequests'),
              ('Перенаправления', 'redirects'), ('Не найдено: 404', 'notFound'),
              ('Некорректные запросы: 400', 'invalidRequests'), ('Ошибки сервера: 5xx', 'serverErrors')]
    lines = ['ПОКЕМОН — статистика сайта',
             'Источник: ' + ('журналы на этом компьютере' if target['mode'] == 'local' else clean(target['host'])),
             'Проверено: ' + local_time(report['checkedAtUtc']) + ' · Магадан, UTC+11']
    if report.get('firstRun'):
        lines += ['Первый запуск: сравнения пока нет.' + (' Эта сводка станет точкой отсчёта следующего запуска.' if saved else ' Режим просмотра не создаёт точку отсчёта.')]
    else:
        lines += ['Новые записи — после проверки ' + local_time(report.get('newSinceUtc')) + '.']
    lines += ['Период справа: с ' + local_time(report['windowStartUtc']) + '.', '',
              f"{'Показатель':<43} {'Ранее':>8} {'Новое':>8} {'Всего':>9} {'За период':>10}", '-' * 83]
    for label, metric in labels:
        values = []
        for summary in columns:
            value = None if summary is None else summary.get('requests', 0) if metric is None else summary['metrics'].get(metric, 0)
            if summary is not None and metric == 'loginOtherResponses':
                metrics = summary['metrics']
                value = metrics.get('loginSubmissions', 0) - sum(metrics.get(key, 0) for key in (
                    'loginSuccess', 'loginRejected', 'loginValidationErrors',
                    'loginCsrfRejected', 'loginRateLimited', 'loginServerErrors'))
            values.append('—' if value is None else str(value))
        lines.append(f'{label:<43} {values[0]:>8} {values[1]:>8} {values[2]:>9} {values[3]:>10}')
    lines += ['', 'Ответы HTTP за период: ' + ', '.join(str(code) + ': ' + str(count) for code, count in report['window'].get('statuses', {}).items()),
              'Источники за период: IP + User-Agent, не количество людей.',
              '  С признаками бота/сканера: ' + str(report['window'].get('automationSources', 0)),
              '  Без явных признаков автоматизации: ' + str(report['window'].get('otherSources', 0)),
              '  Всего различных источников: ' + str(report['window'].get('uniqueSources', 0))]
    latest = report['total'].get('lastSuccessfulLogin')
    lines += ['', 'Последний успешный вход: ' + (local_time(latest.get('timeUtc')) + ' · ' + clean(latest.get('ip', '')) if latest else 'в доступных логах нет.')]
    recent = (report.get('new') or report['window']).get('recentAuth', [])
    lines += ['', 'Последние события входа и доступа ' + ('за период:' if report.get('firstRun') else 'с прошлой проверки:')]
    if not recent:
        lines += ['  Новых событий входа и установки пароля нет.']
    for event in recent:
        lines += ['  ' + local_time(event.get('timeUtc')) + ' · ' + clean(event.get('ip', '')) +
                  ' · ' + clean(event.get('method', '')) + ' ' + clean(event.get('path', '')) + ' → ' + str(event.get('status', ''))]
    scans = report['window'].get('topScanTargets', [])
    if scans:
        lines += ['', 'Чаще всего сканировали за период:']
        lines += ['  ' + clean(item['target']) + ': ' + str(item['requests']) for item in scans]
    actions = {key: value for key, value in report['window'].get('apiActions', {}).items() if value}
    if actions:
        names = {'requests': 'Заявки', 'invitations': 'Ответы студентов', 'groupApprovals': 'Согласования групп',
                 'admin': 'Управление пользователями и группами', 'profile': 'Профиль и уведомления',
                 'feedback': 'Обратная связь', 'maxWebhook': 'События MAX'}
        lines += ['', 'Успешные изменяющие запросы API за период (не уникальные действия):']
        lines += ['  ' + names.get(key, clean(key)) + ': ' + str(value) for key, value in sorted(actions.items())]
    for warning in report.get('warnings', []):
        lines += ['Примечание: ' + clean(warning, 700)]
    lines += ['', '«Всего» — доступные журналы, включая ротацию. Это не вечная история после удаления старых логов.',
              'Боты определяются приблизительно по User-Agent и адресам запросов; остальные источники не считаются доказанными людьми.',
              'Один человек может дать много запросов. Учётки и полную историю переходов access log не раскрывает.',
              'Точка отсчёта ' + ('будет сохранена после вывода.' if saved else 'не изменяется (--no-save).')]
    return '\n'.join(lines) + '\n'


def main(argv=None):
    args = arguments(argv)
    target = {'mode': 'local' if args.local else 'ssh', 'host': '' if args.local else args.host,
              'port': None if args.local else args.port, 'logDir': args.log_dir}
    tag = hashlib.sha256(json.dumps(target, sort_keys=True).encode()).hexdigest()[:16]
    directory = private_directory(args.state_dir or ROOT / '.local/site-stats' / tag)
    state_path = directory / 'state.json'
    with state_lock(directory):
        if args.reset_baseline:
            previous = None
        else:
            previous = load_state(state_path, target)
        checkpoint = previous['collector'] if previous else None
        if args.local:
            report = site_stats_core.collect(args.log_dir, checkpoint, args.hours)
        else:
            report = remote_collect(args, checkpoint)
        validate_report(report)
        visible = {key: value for key, value in report.items() if key != 'checkpoint'}
        visible['target'] = target
        visible['stateSaved'] = not args.no_save
        output = json_bytes(visible).decode() if args.json else render(report, target, not args.no_save)
        sys.stdout.write(output)
        sys.stdout.flush()
        if not args.no_save:
            latest = directory / 'last-report.json'
            if latest.exists() or latest.is_symlink():
                atomic_bytes(directory / 'previous-report.json', read_private(latest))
            if args.reset_baseline and (state_path.exists() or state_path.is_symlink()):
                atomic_bytes(directory / 'previous-state.json', read_private(state_path))
            atomic_bytes(latest, json_bytes(visible))
            atomic_bytes(state_path, json_bytes({'version': STATE_VERSION, 'target': target, 'collector': report['checkpoint']}))
    return 0


if __name__ == '__main__':
    try:
        raise SystemExit(main())
    except KeyboardInterrupt:
        print('\nПроверка прервана.', file=sys.stderr)
        raise SystemExit(130)
    except BrokenPipeError:
        raise SystemExit(1)
    except (OSError, ValueError, TypeError, KeyError) as error:
        print('Статистика не обновлена: ' + clean(error, 900), file=sys.stderr)
        raise SystemExit(1)
