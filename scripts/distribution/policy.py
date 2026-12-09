"""Явный source→archive allowlist. Не добавлять дерево проекта целиком или приватные артефакты."""
from pathlib import Path
from common import BundleError, safe_name

MIGRATION_COUNT = 18
SERVER_CONFIGS = [
    'config/sdo.example.php', 'config/integrations/sdo.example.php',
    'config/modules/svgu.example.php', 'config/modules/events.example.php',
    'config/certs/russian-trusted-root.pem', 'config/certs/README.md',
]
SERVER_SCRIPTS = [
    'scripts/migrate.php', 'scripts/email-worker.php', 'scripts/max-worker.php', 'scripts/php.sh',
    'scripts/sdo/portal-db-check.php', 'scripts/sdo/onec-bind.php', 'scripts/sdo/source-groups.php',
]
ONEC_TOOLS = [
    'build.py', 'verify_artifact.py', 'settings.py', 'runner.py', 'staging.py',
    'framebuffer.py', 'smoke.py', 'config.example.json', 'README.md',
]
DOCS = [
    'docs/sdo/DEPLOY-LK.md', 'docs/sdo/ONEC-WINDOWS-HANDOFF.md',
    'docs/sdo/ONEC-REGISTRATION.md',
    'docs/sdo/KOPCHENKO-BRIEF.md', 'docs/sdo/EXTERNAL-DATA-REFERENCE.md',
    'docs/sdo/SOURCE-GROUPS.md', 'docs/sdo/ONEC-PLUGIN-GUIDE.md', 'docs/sdo/NOTIFICATIONS-REFERENCE.md',
    'docs/sdo/database-schema.json', 'docs/sdo/reference/host-lk-schema.json',
    'docs/sdo/images/onec-request-card.png', 'docs/sdo/images/student-request-card.jpg',
]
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
OPTIONAL_DOCS = [
    'docs/sdo/SEND-TO-KOPCHENKO.txt', 'output/diagrams/svgu-module-flow.svg',
]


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
    for name in ['templates/SmokeFormModule.bsl', 'templates/SmokeForm.xml']:
        add(items, 'scripts/onec/' + name, 'onec/scripts/onec/' + name)
    for name in ['mock_model.py', 'mock_server.py', 'test_mock.py']:
        add(items, 'tests/onec/' + name, 'onec/tests/onec/' + name)
    for name in ['README.md', 'server/peopleproject-onec.example.json']:
        add(items, 'integrations/onec/plugin/' + name, 'onec/integrations/onec/plugin/' + name)
    add(items, 'output/onec/PeopleProject.epf', 'onec/output/onec/PeopleProject.epf')
    for name in DOCS:
        add(items, name, name)
    add(items, 'app/backend/max-ui/buttons.php', 'docs/code/max-buttons.php')
    for name in PDFS:
        add(items, name, 'docs/pdf/' + Path(name).name)
    for source, destination in SCREENSHOTS.items():
        add(items, source, destination)
    for name in OPTIONAL_DOCS:
        if (root / name).is_file():
            add(items, name, 'docs/' + Path(name).name)
    add(items, 'docs/sdo/ONEC-WINDOWS-HANDOFF.md', 'onec/docs/sdo/ONEC-WINDOWS-HANDOFF.md')
    for name in ['common.py', 'verify.py', 'install.py']:
        add(items, 'scripts/distribution/' + name, 'tools/' + name)
    add(items, 'scripts/distribution/fixture-native.php', 'verification/test-shim.php')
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
