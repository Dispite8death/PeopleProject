"""Финальная передача владельцу: два варианта размещения + общие1С/инструкции/скрины, без developer-обвязки."""
import json
import os
from pathlib import Path
import shutil
import stat
import zipfile
from common import BundleError, sha, stable_read
from install import apply_new, installation_plan
from private_bundle import copy_original, original_entries, verify_original
from private_verify import MANIFEST as INTERNAL_MANIFEST, MAX_BYTES, MAX_FILES, verify_payload

FIRST = '01 - Только модуль'
SECOND = '02 - ЛК с модулем'
CHECKSUMS = 'Контрольные суммы.json'
START = 'С ЧЕГО НАЧАТЬ.txt'
PDF_NAMES = ['Краткое описание модуля.pdf', 'Подключения и персональные данные.pdf', 'Установка модуля в ЛК.pdf',
    'Обработка 1С - установка и работа.pdf', 'Уведомления и настройки.pdf']
PACK_INSTRUCTIONS = ['Установка 01 - только модуль.txt', 'Установка 02 - ЛК с модулем.txt', 'Подключение расписания.txt',
    'База данных модуля.txt', 'Структура БД модуля.sql', 'Подключение модуля к интерфейсу личного кабинета.txt']
SHARED_FILES = {*PDF_NAMES, *PACK_INSTRUCTIONS, 'svgu-module-flow.svg', 'PeopleProject.epf', 'peopleproject-onec.example.json'}


def copy_tree(source, target):
    """Копирует только обычные файлы нового собственного дерева; перезапись/symlink не допускаются."""
    for file in sorted(source.rglob('*')):
        if file.is_symlink():
            raise BundleError('Symlink в recipient projection запрещён.')
        if file.is_file():
            destination = target / file.relative_to(source)
            destination.parent.mkdir(parents=True, exist_ok=True)
            with destination.open('xb') as output:
                output.write(stable_read(file))


def project(root, bundle, original, manifest, audit):
    """Проецирует только нужные компоненты проверенного internal bundle; старый original не исполняет и не заменяет."""
    entries, excluded = original_entries(original, manifest, audit)
    first, second = root / FIRST, root / SECOND
    copy_tree(bundle / 'host-additions', first / 'ЛК')
    copy_tree(bundle / 'server/module', first / 'Серверная часть')
    copied = copy_original(original, second / 'ЛК', entries, excluded)
    apply_new(installation_plan(bundle, second / 'ЛК'))
    copy_tree(bundle / 'server/module', second / 'Серверная часть')
    shutil.copy2(bundle / 'onec/output/onec/PeopleProject.epf', root / 'PeopleProject.epf')
    shutil.copy2(bundle / 'onec/integrations/onec/plugin/server/peopleproject-onec.example.json', root / 'peopleproject-onec.example.json')
    copy_tree(bundle / 'onec/integrations/onec/plugin/src', root / 'Исходники 1С')
    for filename in PDF_NAMES + ['svgu-module-flow.svg']:
        shutil.copy2(bundle / 'Инструкции' / filename, root / filename)
    for filename in PACK_INSTRUCTIONS:
        shutil.copy2(bundle / filename, root / filename)
    copy_tree(bundle / 'Скриншоты', root / 'Скриншоты')
    (root / START).write_text(start_text(), encoding='utf-8')
    for item in entries:
        if item['path'] not in excluded and sha(stable_read(second / 'ЛК' / item['path'])) != item['sha256']:
            raise BundleError('Recipient overlay изменил исходный файл ЛК.')
    verify_original(original, entries)
    return {'originalFilesUnchanged': len(entries), 'originalFilesCopied': copied, 'excludedSourceFiles': len(excluded),
        'originalEngineExecuted': False, 'productionSettingsEnabled': False,
        'epfSha256': sha(stable_read(root / 'PeopleProject.epf'))}


def start_text():
    """Одна краткая инструкция владельцу; никаких личных задач, обратной связи в чат или продолжения разработки."""
    return ('ПОКЕМОН — модуль мероприятий ЛК СВГУ\nТекст подготовлен агентом Codex.\n\n'
        'ДЛЯ ВЫБРАННОГО ВАРИАНТА НАЧНИТЕ С ФАЙЛА В КОРНЕ:\n'
        '«Установка 01 - только модуль.txt» или «Установка 02 - ЛК с модулем.txt».\n\n'
        'Общая памятка об источнике расписания — «Подключение расписания.txt».\n\n'
        'Включение раздела в ЛК — «Подключение модуля к интерфейсу личного кабинета.txt».\n\n'
        'Собственная БД: «База данных модуля.txt». «Структура БД модуля.sql» — общий вариант\n'
        'для новой отдельной БД как альтернатива мигратору; оба способа вместе не применяются.\n\n'
        'Сначала откройте «Скриншоты». Все пять PDF и схема находятся прямо в корне архива.\n'
        'Порядок установки каждого варианта — отдельными разделами в «Установка модуля в ЛК.pdf».\n\n'
        'ВЫБЕРИТЕ ОДИН ВАРИАНТ:\n'
        '01 — только наш модуль для добавления в существующий ЛК.\n'
        '02 — предоставленная очищенная копия ЛК с уже добавленными файлами модуля.\n'
        'Служебные файлы и прежние документы исключены; нужные бланки берутся владельцем из своего ЛК.\n\n'
        'ВНУТРИ ВЫБРАННОГО ВАРИАНТА ОБЯЗАТЕЛЬНЫ ОБЕ ПАПКИ:\n'
        '«ЛК» — содержимое в HTTP-корень, например /srv/lk.\n'
        '«Серверная часть» — целиком вне HTTP-корня, например /srv/pokemon-module.\n'
        'Без второй части модуль не работает. projectRoot=/srv/pokemon-module и documentRoot=/srv/lk\n'
        'задаются в закрытом конфиге. Во втором варианте первая часть уже добавлена в очищенный движок;\n'
        'серверную часть размещают отдельно либо указывают её текущий непубличный путь как projectRoot.\n\n'
        'Готовый плагин PeopleProject.epf и peopleproject-onec.example.json находятся в корне архива.\n'
        'Общие native XML/BSL находятся в «Исходники 1С».\n'
        'Регистрация и путь закрытого JSON описаны в «Обработка 1С - установка и работа.pdf».\n'
        'Владелец создаёт отдельную БД модуля, задаёт подключения, доверенную личность/права ЛК,\n'
        'контекст шаблона и пункт меню. До настройки модуль и сервисы выключены.\n'
        'Все серверные файлы и служебные JSON переносятся целиком.\n')


def manifest_files(folder):
    """Возвращает прозрачный SHA snapshot всех recipient-файлов, без абсолютных source путей и секретов."""
    result = []
    for file in sorted(folder.rglob('*')):
        if file.is_symlink():
            raise BundleError('Symlink в конечной передаче запрещён.')
        if file.is_file():
            data = stable_read(file)
            result.append({'path': file.relative_to(folder).as_posix(), 'bytes': len(data), 'sha256': sha(data)})
    return result


def write_zip(folder, target, report):
    """Пишет только финальную recipient-проекцию: без tools/verification/internal manifest или developer-файлов."""
    manifest = {'schemaVersion': 1, 'purpose': 'Передача владельцу ЛК', 'review': report, 'files': manifest_files(folder)}
    (folder / CHECKSUMS).write_text(json.dumps(manifest, ensure_ascii=False, indent=2) + '\n')
    temporary = target.with_suffix('.building.zip')
    if temporary.exists():
        raise BundleError('Незавершённый recipient ZIP не удаляется автоматически.')
    try:
        with zipfile.ZipFile(temporary, 'x', compression=zipfile.ZIP_DEFLATED, compresslevel=8) as archive:
            for file in sorted(folder.rglob('*')):
                if file.is_file():
                    archive.write(file, file.relative_to(folder).as_posix())
        verify(temporary)
        temporary.chmod(0o600)
        temporary.replace(target)
    finally:
        if temporary.exists():
            temporary.unlink()
    return verify(target)


def verify(path):
    """Проверяет SHA и конечную структуру; README/лицензии разрешены только у переданного original во втором варианте."""
    with zipfile.ZipFile(path) as archive:
        entries = archive.infolist()
        if len(entries) > MAX_FILES or sum(item.file_size for item in entries) > MAX_BYTES \
            or any(item.is_dir() or item.flag_bits & 1 or stat.S_ISLNK(item.external_attr >> 16) for item in entries):
            raise BundleError('Недопустимые пределы/типы recipient ZIP.')
        payload = {item.filename: archive.read(item) for item in entries}
        if len(payload) != len(entries):
            raise BundleError('Recipient ZIP не содержит directory entries или дубликаты.')
    if CHECKSUMS not in payload or INTERNAL_MANIFEST in payload:
        raise BundleError('Нужен один прозрачный recipient SHA-манифест.')
    normalized = {key: value for key, value in payload.items() if key != CHECKSUMS}
    normalized[INTERNAL_MANIFEST] = payload[CHECKSUMS]
    result = verify_payload(normalized)
    verify_layout(payload)
    return result


def verify_layout(payload):
    """Строгие top-level категории и правила собственных файлов; родной vendor-код ЛК не фильтруется как наш workspace."""
    allowed = {FIRST, SECOND, 'Исходники 1С', 'Скриншоты', START, CHECKSUMS, *SHARED_FILES}
    if {path.split('/')[0] for path in payload} != allowed:
        raise BundleError('PDF/SVG/EPF/JSON должны лежать прямо в корне; в вариантах только устанавливаемые файлы.')
    for path in payload:
        if path.startswith(SECOND + '/ЛК/'):
            continue
        parts = path.lower().split('/')
        if any(part in {'tools', 'verification', 'tests', 'test', 'mock', 'smoke'} for part in parts) \
            or Path(path).name.lower().startswith('readme') or path.endswith(('.md', '.map', '.py')) or 'e2e' in parts:
            raise BundleError('Developer-файлы не входят в конечную recipient-проекцию.')
        if path.startswith((FIRST + '/', SECOND + '/Серверная часть/')) and path.endswith(('.pdf', '.epf')):
            raise BundleError('PDF и файл плагина находятся только в корне, не в устанавливаемых частях.')
        if path.startswith(('01 - Только модуль/', '02 - ЛК с модулем/')) and not path.startswith(
            (FIRST + '/ЛК/', FIRST + '/Серверная часть/', SECOND + '/Серверная часть/')):
            raise BundleError('Внутри варианта только ЛК и Серверная часть.')
    sources = {path for path in payload if path.startswith('Исходники 1С/')}
    if 'Исходники 1С/PeopleProject.xml' not in sources or any(not path.endswith(('.xml', '.bsl')) for path in sources):
        raise BundleError('В общих исходниках1С только native XML/BSL, без дублей EPF/инструкций.')
    required = [FIRST + '/ЛК/application/controllers/EventsController.php', FIRST + '/Серверная часть/app/bootstrap.php',
        SECOND + '/ЛК/index.php', SECOND + '/Серверная часть/app/bootstrap.php']
    if any(path not in payload for path in required):
        raise BundleError('Отсутствуют обязательные web/runtime части recipient-вариантов.')
    verify_shared(payload)


def verify_shared(payload):
    """Общие папки не дублируются, выключенные настройки/две необходимые ModuleConfig-копии сохранены."""
    root_files = {name for name in payload if '/' not in name and name not in {START, CHECKSUMS}}
    if root_files != SHARED_FILES:
        raise BundleError('В корне только согласованные PDF/TXT/SQL, SVG, EPF и выключенный JSON-пример.')
    screens = ['1С - карточка заявки.png', 'Студент - приглашение.jpg', '1С - отменённая заявка.png', 'Подписи.txt']
    if {name for name in payload if name.startswith('Скриншоты/')} != {'Скриншоты/' + name for name in screens}:
        raise BundleError('Общие скриншоты содержат только три изображения и подписи.')
    config = json.loads(payload['peopleproject-onec.example.json'])
    if config.get('enabled') is not False or config.get('testMode') is not False or config.get('token') != '':
        raise BundleError('В recipient1С только выключенный пример без секрета.')
    for variant in [FIRST, SECOND]:
        web = variant + '/ЛК/modules/peopleproject-events/'
        server = variant + '/Серверная часть/'
        if payload.get(web + 'bridge/ModuleConfig.php') is None or payload[web + 'bridge/ModuleConfig.php'] \
            != payload.get(server + 'integrations/portal/svgu/bridge/ModuleConfig.php'):
            raise BundleError('Нужны одинаковые ModuleConfig для web/CLI entrypoints.')
        if 'return null;' not in payload.get(web + 'config-location.php', b'').decode():
            raise BundleError('Recipient bridge должен оставаться выключенным до настройки.')
        if server + 'docs/sdo/reference/host-lk-schema.json' not in payload:
            raise BundleError('Runtime metadata LK-schema обязательна внутри серверной части.')
        old = ['config/sdo.example.php', 'config/integrations/sdo.example.php', 'config/modules/events.example.php']
        if any(server + filename in payload for filename in old):
            raise BundleError('Устаревшие альтернативные конфиги не входят в recipient native-runtime.')
