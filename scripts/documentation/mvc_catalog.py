"""Безопасные metadata MVC-среза: только публичный код, без конфигов и выполнения приложения."""
import json
from pathlib import Path


def institutional_status():
    """Возвращает подтверждения 7 декабря отдельно от неподтверждённых параметров движка."""
    return {
        'asOf': '2026-12-07', 'sourceKind': 'user_report',
        'source': 'Уточнения пользователя после разговора с Копченко; реальных подключений к вузу не было.',
        'target': 'MVC-контроллер раздела существующего ЛК, открываемый как Рейтинг/Портфолио',
        'confirmed': {'ssoTechnology': 'CAS', 'requestSystem': '1С:Университет ПРОФ',
                      'invitationsOrigin': 'отдельный плагин 1С без изменения типовой конфигурации',
                      'externalStudentTable': 'lkstudent', 'studentVisibility': 'только персональные приглашения'},
        'unknown': ['Обезличенный движок настоящего ЛК', 'Регистрация контроллера/меню/шаблонов и lifecycle',
                    'Серверная личность, роли и CSRF движка', 'Связь host identity, local users.id, lkstudent.id/guid',
                    'Версия/релиз и метаданные 1С; форма и пакет приглашений; транспорт/аутентификация/подпись',
                    'Сетевой адрес, read-only доступ и политика хранения персональных данных внешней MySQL'],
        'adapterDefaults': {'casEnabled': False, 'onecEnabled': False, 'externalSourceEnabled': False,
                            'externalSourceAllowedHosts': [], 'automaticImports': False},
        'boundaries': ['CAS адаптер прежней платформы не включается модулем: используется вход и CSRF движка ЛК.',
                       'Прежний HTTP POST создания заявки не является согласованным приёмником приглашений 1С.',
                       'Предложение ID+группа не принято как миграция; текущие users/роли/данные не изменены.',
                       'iup.svgu.local.zip - образец MVC ИУП, не настоящий контракт ЛК.',
                       'tests/portal/serve.php - локальный синтетический стенд, не API или движок университета.']}


def module_metadata():
    """Описывает явные порты и доверенные входы framework-independent композиции."""
    return {
        'root': 'app/modules/events', 'namespace': 'PeopleProject\\Events',
        'entry': 'ModuleFactory::compose(EventsGateway, HostContext, SourceSettings, basePath, ?Renderer)',
        'dispatch': 'EventsModule::handle(path, Request): Response',
        'manifest': 'app/modules/events/manifest.php', 'exampleBasePath': '/events',
        'compositionExample': 'examples/portal/compose.php',
        'hostIntegrationKnown': False, 'shellOwnedBy': 'host', 'loginOwnedBy': 'host',
        'ports': ['HostContext', 'EventsGateway', 'SourceSettings', 'Renderer'],
        'viewerFlags': {'active': 'strict true required', 'directoryEnabled': 'absent=true; present must be true; null rejected'},
        'permissions': ['events.view', 'events.manageSettings'],
        'sourceSettingsPublicFields': ['enabled', 'host', 'port', 'database', 'username', 'tls', 'hasPassword'],
        'sourceSettingsInputFields': ['enabled', 'host', 'port', 'database', 'username', 'tls', 'password', 'clearPassword'],
        'privateOnly': ['source password', 'allowlist', 'CA file', 'settings file path'],
        'schemaChanged': False, 'externalReferenceDdl': 'docs/sdo/reference/lkstudent.schema.sql',
        'personalDataCopied': False,
        'legacyBridge': 'WorkspaceGateway -> WorkspaceService; явная локальная users/user_roles проекция',
        'browser': {'entry': 'public/assets/js/portal-events/index.js',
                    'api': 'mount(root, {fetch?, navigate?}) -> cleanup; unmount(root)',
                    'css': 'public/assets/css/portal-events.css', 'autoMount': False}}


def update_backend_map(root: Path, php: list):
    """Обновляет MVC-символы и точные исходные координаты, сохраняя прежние подробные доменные карты."""
    path = root / 'docs/sdo/backend-map.json'
    existing = json.loads(path.read_text())
    legacy = [item for item in existing['symbols'] if not item['file'].startswith('app/modules/events/')]
    lookup = {(item['file'], item['name']): item for item in php}
    for item in legacy:
        source = lookup.get((item['file'], item['symbol'].split('::')[-1]))
        if source:
            item.update(line=source['line'], endLine=source['endLine'], signature=source['signature'])
    modules = []
    for item in php:
        if not item['file'].startswith('app/modules/events/'):
            continue
        modules.append({'symbol': item['symbol'], 'file': item['file'], 'line': item['line'],
                        'endLine': item['endLine'], 'signature': item['signature'],
                        'purpose': item['summary'], 'parametersRaw': item['params'],
                        'returns': item['returns'], 'throws': item['throws'], 'tables': item['tables'],
                        'calls': item['calls'], 'lines': item['lines'], 'scope': 'localMvcScaffold'})
    result = {'version': 2, 'profile': 'sdo', 'asOf': '2026-12-07', 'metadataOnly': True,
              'description': 'Доменные карты прежней платформы и отдельный локальный MVC-срез; не контракт движка ЛК.',
              'institutionalStatus': institutional_status(), 'mvc': module_metadata(), 'symbols': legacy + modules}
    path.write_text(json.dumps(result, ensure_ascii=False, indent=2) + '\n')
    return result
