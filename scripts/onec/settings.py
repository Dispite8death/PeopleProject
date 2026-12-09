"""Настройки собственной сборки 1С: только пути/таймаут, без университетских реквизитов."""
from pathlib import Path
import json
import os
import shutil

ROOT = Path(__file__).resolve().parents[2]
MARKER = '.peopleproject-onec-test.json'
OWNER = {'owner': 'PeopleProject', 'purpose': 'onec-build-test', 'version': 1}


class BuildError(RuntimeError):
    """Безопасная ошибка инструмента; чужую базу или процессы не исправляет."""


def inside(path, parent):
    """Проверяет каноническую границу каталога с учётом symlink; отсутствующий файл допустим."""
    try:
        path.resolve().relative_to(parent.resolve())
        return True
    except ValueError:
        return False


def project_path(value):
    """Возвращает абсолютный путь из JSON, разрешая относительные пути только от корня проекта."""
    if not isinstance(value, str) or not value or '\x00' in value:
        raise BuildError('Нужен непустой локальный путь настройки.')
    path = Path(value)
    return (ROOT / path).resolve() if not path.is_absolute() else path.resolve()


def designer(value):
    """Находит только установленный executable; установка/скачивание/приём лицензии не выполняются."""
    if value is not None:
        path = project_path(value)
        if not path.is_file():
            raise BuildError('Заданный исполняемый файл 1С отсутствует.')
        return path
    candidates = [Path('/opt/1cv8t/x86_64/8.5.4.2072/1cv8t')]
    if os.name == 'nt':
        for base in ('ProgramFiles', 'ProgramFiles(x86)'):
            folder = Path(os.environ.get(base, 'C:/Program Files'))
            for product in ('1cv8', '1cv8t'):
                candidates.extend(sorted((folder / product).glob('*/bin/1cv8*.exe'), reverse=True))
        candidates = [path for path in candidates if path.name.lower() in ('1cv8.exe', '1cv8t.exe')]
    for path in candidates:
        if path.is_file():
            return path.resolve()
    raise BuildError('Укажите executable установленного толстого клиента с Конфигуратором.')


def load(path=None):
    """Читает только build JSON v1; SourceConfig/токены API в этот формат не входят."""
    path = Path(path) if path else Path(__file__).with_name('config.example.json')
    try:
        value = json.loads(path.read_text(encoding='utf-8'))
    except (OSError, ValueError) as error:
        raise BuildError('Не удалось прочитать JSON настроек сборки.') from error
    expected = {'schemaVersion', 'executable', 'filebase', 'source', 'output', 'privateDirectory', 'headless', 'timeoutSeconds', 'testArtifact'}
    if not isinstance(value, dict) or set(value) != expected or value['schemaVersion'] != 1:
        raise BuildError('Нужен полный build JSON schemaVersion=1 без неизвестных полей.')
    if type(value['headless']) is not bool or type(value['testArtifact']) is not bool:
        raise BuildError('headless/testArtifact должны быть логическими значениями.')
    if type(value['timeoutSeconds']) is not int or not 5 <= value['timeoutSeconds'] <= 300:
        raise BuildError('Таймаут должен быть целым числом от 5 до 300 секунд.')
    for key in ('filebase', 'source', 'output', 'privateDirectory'):
        value[key] = project_path(value[key])
    value['executable'] = designer(value['executable'])
    validate_paths(value)
    return value


def validate_paths(value):
    """Запрещает рабочие базы/выход за проект; тестовый артефакт разрешён только внутри .local."""
    local = ROOT / '.local'
    if not inside(value['privateDirectory'], local) or not inside(value['filebase'], local) or not value['filebase'].name.endswith('_test'):
        raise BuildError('База *_test и журналы должны находиться в отдельной .local проекта.')
    destination = local if value['testArtifact'] else ROOT / 'output/onec'
    if not inside(value['output'], destination) or value['output'].suffix.lower() != '.epf':
        raise BuildError('EPF допускается только в output/onec либо .local для testArtifact=true.')
    allowed_source = local if value['testArtifact'] else ROOT / 'integrations/onec/plugin'
    if not inside(value['source'], allowed_source) or value['source'].suffix.lower() != '.xml' or not value['source'].is_file():
        raise BuildError('Нужен собственный XML обработки; тестовый исходник допустим только в .local.')
    if os.name != 'nt' and not value['headless']:
        raise BuildError('Linux batch запускается только headless, без пользовательского рабочего стола.')
    if value['headless'] and os.name != 'nt' and shutil.which('xvfb-run') is None:
        raise BuildError('Для Linux batch нужен установленный xvfb-run; автоматически не устанавливается.')


def filebase(value):
    """Создаёт только новый own-marker *_test; непустой чужой каталог отвергается до запуска платформы."""
    base = value['filebase']
    if base.exists():
        marker = base / MARKER
        try:
            owned = marker.is_file() and json.loads(marker.read_text(encoding='utf-8')) == OWNER
        except (OSError, ValueError):
            owned = False
        if not owned:
            raise BuildError('Существующая база не имеет нашего точного тестового marker; она не изменена.')
    else:
        base.mkdir(parents=True, mode=0o700)
        (base / MARKER).write_text(json.dumps(OWNER), encoding='utf-8')
    if not (base / '1Cv8.1CD').exists() and set(item.name for item in base.iterdir()) != {MARKER}:
        raise BuildError('В незавершённом тестовом каталоге есть посторонние файлы; автоматического удаления нет.')
    return base
