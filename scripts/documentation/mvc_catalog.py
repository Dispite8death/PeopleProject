"""Безопасные metadata MVC-среза: только публичный код, без конфигов и выполнения приложения."""
import json
from pathlib import Path


def institutional_status():
    """Отделяет аудит полученного 9 декабря движка от неизвестных производственных контрактов."""
    return {
        'asOf': '2026-12-09', 'sourceKind': 'user_report_and_private_source_audit',
        'source': 'Уточнения пользователя и приватный аудит полученного движка/DDL; реальных подключений к вузу не было.',
        'target': 'MVC-контроллер раздела существующего ЛК, открываемый как Рейтинг/Портфолио',
        'confirmed': {'ssoTechnology': 'CAS', 'requestSystem': '1С:Университет ПРОФ',
                      'invitationsOrigin': 'отдельный плагин 1С без изменения типовой конфигурации',
                      'externalStudentTable': 'lkstudent', 'studentVisibility': 'только персональные приглашения',
                      'hostSourcesReceived': True, 'hostTables': 18, 'nativeRouterViewVerified': True,
                      'studentMappingKey': 'lkstudent.zachetka, только из подтверждённого контекста ЛК',
                      'newRequestWorkflow': 'direct; без старост/кураторов',
                      'teacherContract': 'POST /events/service/onec/v1; source+UUID+FullName',
                      'nativeMenu': 'hardcoded; owner adds link; existing layout unchanged'},
        'unknown': ['Доверенный callback личности/полномочий и механизм административных прав',
                    'Серверная личность и права движка; безопасный источник подтверждённого номера',
                    'Версия/релиз 1С и проверка обработок в Windows ПРОФ; схема внешнего расписания',
                    'Сетевой адрес, read-only доступ и политика хранения персональных данных внешней MySQL'],
        'adapterDefaults': {'casEnabled': False, 'onecEnabled': False, 'externalSourceEnabled': False,
                            'externalSourceAllowedHosts': [], 'automaticImports': False},
        'boundaries': ['CAS адаптер не включается: сессия принадлежит ЛК, собственный CSRF изолирован в peopleproject_events.',
                       'Новый teacherAPI отделён от прежнего unversioned POST; все адаптеры default-disabled.',
                       '018 хранит минимальную локальную проекцию; телефон/образовательные поля не импортируются.',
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
        'hostIntegrationKnown': True, 'shellOwnedBy': 'host', 'loginOwnedBy': 'host',
        'nativeBridge': 'integrations/portal/svgu', 'nativeRouterViewVerified': True,
        'hostIdentityContractKnown': False, 'nativeAdminRoutesEnabled': False,
        'sourceCheckCli': 'scripts/sdo/portal-db-check.php',
        'ports': ['HostContext', 'EventsGateway', 'SourceSettings', 'Renderer'],
        'viewerFlags': {'active': 'strict true required', 'directoryEnabled': 'absent=true; present must be true; null rejected'},
        'permissions': ['events.view', 'events.manageSettings'],
        'sourceSettingsPublicFields': ['enabled', 'host', 'port', 'database', 'username', 'tls', 'hasPassword'],
        'sourceSettingsInputFields': ['enabled', 'host', 'port', 'database', 'username', 'tls', 'password', 'clearPassword'],
        'privateOnly': ['source password', 'allowlist', 'CA file', 'settings file path'],
        'schemaChanged': True, 'newMigrations': ['015', '016', '017', '018'],
        'externalReferenceDdl': 'docs/sdo/reference/lkstudent.schema.sql',
        'personalDataCopied': False, 'minimalProjectionImplemented': True,
        'legacyBridge': 'WorkspaceGateway -> WorkspaceService; явная локальная users/user_roles проекция',
        'browser': {'entry': 'public/assets/js/portal-events/index.js',
                    'api': 'mount(root, {fetch?, navigate?}) -> cleanup; unmount(root)',
                    'css': 'public/assets/css/portal-events.css', 'autoMount': False}}


def update_backend_map(root: Path, php: list):
    """Обновляет MVC-символы и точные исходные координаты, сохраняя прежние подробные доменные карты."""
    path = root / 'docs/sdo/backend-map.json'
    existing = json.loads(path.read_text())
    prefixes = ('app/modules/events/', 'integrations/portal/svgu/', 'app/integrations/portal/', 'app/integrations/onec/')
    legacy = [item for item in existing['symbols'] if not item['file'].startswith(prefixes)]
    lookup = {(item['file'], item['name']): item for item in php}
    for item in legacy:
        source = lookup.get((item['file'], item['symbol'].split('::')[-1]))
        if source:
            item.update(line=source['line'], endLine=source['endLine'], signature=source['signature'])
    modules = []
    for item in php:
        if not item['file'].startswith(prefixes):
            continue
        modules.append({'symbol': item['symbol'], 'file': item['file'], 'line': item['line'],
                        'endLine': item['endLine'], 'signature': item['signature'],
                        'purpose': item['summary'], 'parametersRaw': item['params'],
                        'returns': item['returns'], 'throws': item['throws'], 'tables': item['tables'],
                        'calls': item['calls'], 'lines': item['lines'], 'scope': 'localMvcAndNativeBridge'})
    result = {'version': 3, 'profile': 'sdo', 'asOf': '2026-12-09', 'metadataOnly': True,
              'description': 'Доменные карты, независимый MVC-срез и нативный мост по полученному движку; доверенная личность требует согласования.',
              'institutionalStatus': institutional_status(), 'mvc': module_metadata(), 'symbols': legacy + modules}
    path.write_text(json.dumps(result, ensure_ascii=False, indent=2) + '\n')
    return result
