"""Явный source→archive allowlist. Не добавлять дерево проекта целиком или приватные артефакты."""
from pathlib import Path
from common import BundleError, safe_name

MIGRATION_COUNT = 18
SERVER_CONFIGS = [
    'config/modules/svgu.example.php',
    'config/certs/russian-trusted-root.pem',
]
SERVER_SCRIPTS = [
    'scripts/migrate.php', 'scripts/email-worker.php', 'scripts/max-worker.php', 'scripts/php.sh',
    'scripts/sdo/portal-db-check.php', 'scripts/sdo/onec-bind.php', 'scripts/sdo/source-groups.php',
]
ONEC_TOOLS = [
    'build.py', 'verify_artifact.py', 'settings.py', 'runner.py', 'staging.py',
    'framebuffer.py', 'config.example.json',
]
RUNTIME_FILES = {'docs/sdo/reference/host-lk-schema.json': 'server/module/docs/sdo/reference/host-lk-schema.json'}
PDFS = [
    'output/pdf/Краткое описание модуля.pdf',
    'output/pdf/Подключения и персональные данные.pdf', 'output/pdf/Установка модуля в ЛК.pdf',
    'output/pdf/Обработка 1С - установка и работа.pdf', 'output/pdf/Уведомления и настройки.pdf',
]
SCREENSHOTS = {
    'docs/sdo/images/onec-request-card.png': 'Скриншоты/1С - карточка заявки.png',
    'docs/sdo/images/student-request-card.jpg': 'Скриншоты/Студент - приглашение.jpg',
    'docs/sdo/images/onec-cancelled-list.png': 'Скриншоты/1С - отменённая заявка.png',
    'docs/sdo/SCREENSHOTS.txt': 'Скриншоты/Подписи.txt',
}
PACK_INSTRUCTIONS = {
    'docs/sdo/INSTALL-PACK-01.txt': 'Установка 01 - только модуль.txt',
    'docs/sdo/INSTALL-PACK-02.txt': 'Установка 02 - ЛК с модулем.txt',
    'docs/sdo/SCHEDULE-CONNECTION.txt': 'Подключение расписания.txt',
    'docs/sdo/MODULE-DATABASE.txt': 'База данных модуля.txt',
    'database/install/module-schema.sql': 'Структура БД модуля.sql',
    'docs/sdo/FRONTEND-INTEGRATION.txt': 'Подключение модуля к интерфейсу личного кабинета.txt',
}


def plan(root):
    """root: проверенный проект; возвращает явные пары source path/archive path без чтения секретов."""
    items = []
    trees = [('app', 'server/module/app', {'.php'}), ('API', 'server/module/API', {'.php'}),
        ('integrations/portal/svgu/application', 'host-additions/application', {'.php'}),
        ('integrations/portal/svgu/bridge', 'host-additions/modules/peopleproject-events/bridge', {'.php'}),
        ('integrations/portal/svgu/public', 'host-additions/modules/peopleproject-events/public', {'.js'}),
        ('public/assets/js/portal-events', 'host-additions/assets/js/portal-events', {'.js'}),
        ('integrations/onec/plugin/src', 'onec/integrations/onec/plugin/src', {'.bsl', '.xml'})]
    for source, destination, suffixes in trees:
        add_tree(root, items, source, destination, suffixes)
    for name in ['autoload.php', 'bootstrap.php', 'config-location.php']:
        add(items, 'integrations/portal/svgu/' + name, 'host-additions/modules/peopleproject-events/' + name)
    add(items, 'public/assets/css/portal-events.css', 'host-additions/assets/css/portal-events.css')
    for name in SERVER_CONFIGS + SERVER_SCRIPTS:
        add(items, name, 'server/module/' + name)
    migrations = sorted((root / 'database/migrations').glob('*.sql'))
    if [int(p.name[:3]) for p in migrations] != list(range(1, MIGRATION_COUNT + 1)):
        raise BundleError('Нужна полная неизменённая последовательность миграций 001–018.')
    for file in migrations:
        add(items, file.relative_to(root).as_posix(), 'server/module/database/migrations/' + file.name)
    for name in ONEC_TOOLS:
        add(items, 'scripts/onec/' + name, 'onec/scripts/onec/' + name)
    add(items, 'integrations/onec/plugin/server/peopleproject-onec.example.json', 'onec/integrations/onec/plugin/server/peopleproject-onec.example.json')
    add(items, 'output/onec/PeopleProject.epf', 'onec/output/onec/PeopleProject.epf')
    for source, destination in RUNTIME_FILES.items():
        add(items, source, destination)
    for name in PDFS:
        add(items, name, 'Инструкции/' + Path(name).name)
    for source, destination in SCREENSHOTS.items():
        add(items, source, destination)
    add(items, 'output/diagrams/svgu-module-flow.svg', 'Инструкции/svgu-module-flow.svg')
    add(items, 'scripts/distribution/START.txt', 'START.txt')
    for source, destination in PACK_INSTRUCTIONS.items():
        add(items, source, destination)
    for name in ['common.py', 'verify.py', 'install.py']:
        add(items, 'scripts/distribution/' + name, 'tools/' + name)
    add(items, 'docs/sdo/ONEC-RUNTIME-PROOF.json', 'verification/onec-runtime-proof.json')
    add(items, 'docs/sdo/ONEC-E2E-PROOF.json', 'verification/onec-e2e-proof.json')
    add(items, 'scripts/distribution/examples/external-source.example.json', 'server/module/config/modules/external-source.example.json')
    add(items, 'scripts/distribution/examples/svgu-runtime.example.json', 'server/module/config/modules/svgu-runtime.example.json')
    add(items, 'integrations/portal/svgu/bridge/ModuleConfig.php', 'server/module/integrations/portal/svgu/bridge/ModuleConfig.php')
    return sorted(items)


def add_tree(root, items, source, destination, suffixes):
    """Добавляет только указанные расширения внутри разрешённого source дерева; symlink не принимаются сборщиком."""
    folder = root / source
    if not folder.is_dir():
        raise BundleError('Отсутствует разрешённый каталог: ' + source)
    for file in sorted(folder.rglob('*')):
        if file.is_file() and file.suffix.lower() in suffixes:
            add(items, file.relative_to(root).as_posix(), destination + '/' + file.relative_to(folder).as_posix())


def add(items, source, destination):
    """Проверяет каждый source/destination как относительный безопасный путь до включения в план."""
    safe_name(source)
    safe_name(destination)
    items.append((source, destination))
