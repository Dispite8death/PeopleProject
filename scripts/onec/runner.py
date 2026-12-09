"""Официальные batch-команды платформы; таймаут завершает только собственную группу процессов."""
from pathlib import Path
import json
import os
import signal
import shutil
import subprocess
import time
import tempfile
import uuid
from settings import BuildError
from framebuffer import png_from_xwd


def stop(process):
    """Завершает только запущенный этим инструментом процесс/группу после таймаута, без UI-автоматизации."""
    if process.poll() is not None:
        return
    if os.name == 'nt':
        subprocess.run(['taskkill', '/PID', str(process.pid), '/T', '/F'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=10)
    else:
        os.killpg(process.pid, signal.SIGTERM)
    try:
        process.wait(timeout=5)
    except subprocess.TimeoutExpired:
        if os.name == 'nt':
            process.kill()
        else:
            os.killpg(process.pid, signal.SIGKILL)
        process.wait(timeout=5)


def run(config, phase, arguments, expect_result=True):
    """Запускает одну собственную команду, требует свежий DumpResult=0; секреты через argv не передаются."""
    logs = config['privateDirectory'] / 'logs'
    logs.mkdir(parents=True, mode=0o700, exist_ok=True)
    unique = phase + '-' + time.strftime('%Y%m%d-%H%M%S') + '-' + uuid.uuid4().hex[:8]
    prefix = logs / unique
    result = prefix.with_suffix('.result')
    command = [str(config['executable']), *map(str, arguments), '/DisableStartupDialogs', '/Out', str(prefix.with_suffix('.log')), '/L', 'ru']
    if expect_result:
        command += ['/DumpResult', str(result)]
    command, framebuffer = headless(config, phase, command, prefix)
    start = time.monotonic()
    timed_out = False
    with prefix.with_suffix('.console.log').open('wb') as console:
        process = subprocess.Popen(command, stdout=console, stderr=console, start_new_session=os.name != 'nt')
        try:
            process.wait(timeout=config['timeoutSeconds'])
        except subprocess.TimeoutExpired:
            timed_out = True
            capture(framebuffer, prefix)
            stop(process)
    if framebuffer is not None:
        shutil.rmtree(framebuffer)
    platform_result = read_result(result)
    record = {'phase': phase, 'processExit': process.returncode, 'platformResult': platform_result,
              'timedOut': timed_out, 'seconds': round(time.monotonic() - start, 3), 'log': str(prefix.with_suffix('.log'))}
    prefix.with_suffix('.json').write_text(json.dumps(record, indent=2) + '\n', encoding='utf-8')
    for file in logs.glob(unique + '*'):
        if os.name != 'nt':
            file.chmod(0o600)
    if timed_out:
        raise BuildError('Истёк таймаут batch. Возможен диалог/ограничение среды; ввод не выполнялся. Лог: ' + record['log'])
    if process.returncode != 0 or expect_result and platform_result != 0:
        raise BuildError('Платформа отвергла операцию ' + phase + '; диагностический лог: ' + record['log'])
    return record


def read_result(path):
    """Читает свежий небольшой числовой DumpResult в UTF-8 BOM/UTF-16, не подменяя exit code успехом."""
    if not path.is_file() or path.stat().st_size > 128:
        return None
    raw = path.read_bytes()
    encoding = 'utf-16' if raw.startswith((b'\xff\xfe', b'\xfe\xff')) else 'utf-8-sig'
    try:
        return int(raw.decode(encoding).strip())
    except (ValueError, UnicodeError):
        return None


def headless(config, phase, command, prefix):
    """Создаёт только свой Xvfb; runtime framebuffer нужен для неподвижной диагностики собственного CI-дисплея."""
    framebuffer = None
    if config['headless'] and os.name != 'nt':
        options = ['xvfb-run', '-a']
        if phase == 'runtime':
            framebuffer = Path(tempfile.mkdtemp(prefix='peopleproject-onec-fb-', dir='/tmp'))
            options += ['-s', '-screen 0 1280x900x24 -fbdir ' + str(framebuffer)]
        command = options + command
    return command, framebuffer


def capture(framebuffer, prefix):
    """Копирует статический framebuffer только своего Xvfb; не нажимает клавиши, не читает чужой desktop."""
    if framebuffer is None or not (framebuffer / 'Xvfb_screen0').is_file():
        return
    snapshot = prefix.with_suffix('.xwd')
    shutil.copyfile(framebuffer / 'Xvfb_screen0', snapshot)
    png_from_xwd(snapshot, prefix.with_suffix('.png'))
