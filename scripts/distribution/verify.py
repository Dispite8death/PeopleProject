#!/usr/bin/env python3
"""Проверяет ZIP/распакованную поставку по явному манифесту без исполнения кода/конфигов/БД."""
import argparse
import json
from pathlib import Path
import re
import stat
import sys
import zipfile
sys.dont_write_bytecode = True
from common import BundleError, MANIFEST, MAX_FILES, MAX_TOTAL_BYTES, assert_interactive_main, audit_text, manifest_entries, safe_name, sha, stable_read

ROOT_FILES = {'START.txt', 'Установка 01 - только модуль.txt', 'Установка 02 - ЛК с модулем.txt',
    'Подключение расписания.txt', 'База данных модуля.txt', 'Структура БД модуля.sql',
    'Подключение модуля к интерфейсу личного кабинета.txt'}


def verify_payload(payload):
    """payload: name→bytes только ограниченного пакета; возвращает безопасную сводку проверки."""
    if MANIFEST not in payload:
        raise BundleError('В поставке отсутствует MANIFEST.json.')
    manifest = json.loads(payload[MANIFEST])
    entries = manifest_entries(manifest)
    if set(payload) != set(entries) | {MANIFEST}:
        raise BundleError('Комплект файлов не совпадает с явным манифестом.')
    for name, entry in entries.items():
        data = payload[name]
        if len(data) != entry['bytes'] or sha(data) != entry['sha256']:
            raise BundleError('Размер/SHA не совпал: ' + name)
        audit_text(name, data)
    verify_recipient_paths(payload)
    verify_structure(payload)
    verify_epf(payload)
    return {'ok': True, 'files': len(entries), 'bytes': sum(e['bytes'] for e in entries.values()),
        'epfSha256': json.loads(payload['verification/epf-audit.json'])['artifactSha256']}


def verify_structure(payload):
    """Не разрешает случайный main index, оригинал движка или непроверенные конфиги в транспортном пакете."""
    allowed = ('host-additions/application/', 'host-additions/modules/peopleproject-events/', 'host-additions/assets/',
        'server/module/app/', 'server/module/API/', 'server/module/config/', 'server/module/database/migrations/',
        'server/module/scripts/', 'server/module/integrations/portal/svgu/bridge/', 'server/module/docs/sdo/reference/',
        'onec/', 'Инструкции/', 'tools/', 'verification/', 'Скриншоты/')
    for name in payload:
        safe_name(name)
        if name not in {MANIFEST, *ROOT_FILES} and not name.startswith(allowed):
            raise BundleError('Файл вне явных разделов поставки: ' + name)
    required = [*ROOT_FILES,
        'tools/install.py', 'host-additions/application/controllers/EventsController.php',
        'host-additions/application/controllers/OneceventsController.php', 'server/module/scripts/migrate.php',
        'server/module/docs/sdo/reference/host-lk-schema.json']
    if any(name not in payload for name in required):
        raise BundleError('Неполная поставка контроллеров/инструкции/миграций.')
    if any(name.endswith('/index.php') or '/original/' in name for name in payload):
        raise BundleError('В handoff не входит main index или оригинал ЛК.')
    host_config = payload.get('host-additions/modules/peopleproject-events/bridge/ModuleConfig.php')
    server_config = payload.get('server/module/integrations/portal/svgu/bridge/ModuleConfig.php')
    if host_config is None or host_config != server_config:
        raise BundleError('Два entrypoint должны иметь одинаковый обязательный ModuleConfig.')
    location = payload['host-additions/modules/peopleproject-events/config-location.php'].decode()
    if 'return null;' not in location:
        raise BundleError('Публичный config-location должен оставаться выключенным.')
    config = json.loads(payload['onec/integrations/onec/plugin/server/peopleproject-onec.example.json'])
    if config.get('enabled') is not False or config.get('testMode') is not False or config.get('token') != '' \
        or config.get('syntheticInstructorExternalId') is not None or config.get('syntheticInstructorName') is not None:
        raise BundleError('1С-конфиг должен быть публичным выключенным примером.')


def verify_recipient_paths(payload):
    """Только наша recipient-поставка: README/Markdown и личные mock/smoke памятки не возвращаются в ZIP случайно."""
    for path in payload:
        filename = Path(path).name.lower()
        if path.startswith('docs/'):
            raise BundleError('Верхний docs отсутствует; инструкции и runtime metadata размещаются отдельно.')
        if filename.endswith('.md') or filename.startswith('readme'):
            raise BundleError('В recipient-поставке нет наших Markdown/README-дублей.')
        if path.startswith('onec/tests/') or path.startswith('onec/scripts/onec/templates/') \
            or path in {'onec/scripts/onec/smoke.py', 'verification/test-shim.php'} or '/e2e' in path:
            raise BundleError('Личные mock/smoke/e2e инструменты в recipient-поставку не входят.')
    expected = {'Инструкции/' + name for name in ['Краткое описание модуля.pdf', 'Подключения и персональные данные.pdf',
        'Установка модуля в ЛК.pdf', 'Обработка 1С - установка и работа.pdf', 'Уведомления и настройки.pdf', 'svgu-module-flow.svg']}
    if {path for path in payload if path.startswith('Инструкции/')} != expected:
        raise BundleError('Инструкции содержат ровно пять операционных PDF и одну SVG-схему.')


def normalized(data):
    """Канонизирует только технические различия BSL, как при native round-trip audit."""
    return '\n'.join(s.rstrip() for s in data.decode('utf-8-sig').replace('\r\n', '\n').splitlines()).strip().encode()


def verify_epf(payload):
    """Связывает binary SHA с аудитом нативной XML/BSL выгрузки и исходниками, не сканируя только сжатые байты EPF."""
    audit = json.loads(payload['verification/epf-audit.json'])
    artifact = payload['onec/output/onec/PeopleProject.epf']
    if audit.get('nativeRoundtrip') is not True or audit.get('privatePathsAbsent') is not True or sha(artifact) != audit.get('artifactSha256'):
        raise BundleError('Не подтверждена именно распространяемая public EPF.')
    if audit.get('serverConfigDefault') != 'conf/peopleproject-onec.json':
        raise BundleError('Не подтверждён переносимый путь/комплект исходников EPF.')
    if audit.get('interactiveMainHasNoAutoExit') is not True:
        raise BundleError('Публичная Main не прошла проверку отсутствия auto-exit.')
    assert_interactive_main(payload['onec/integrations/onec/plugin/src/PeopleProject/Forms/Main/Ext/Form/Module.bsl'])
    verify_epf_inventory(payload, audit)
    for module in audit['modules']:
        name = 'onec/integrations/onec/plugin/src/' + str(safe_name(module['path']))
        if name not in payload or sha(normalized(payload[name])) != module['normalizedSha256']:
            raise BundleError('Публичный BSL расходится с нативным аудитом EPF.')
    verify_runtime_proof(payload, sha(artifact))
    verify_e2e_proof(payload, sha(artifact))


def verify_epf_inventory(payload, audit):
    """Точный комплект XML/BSL выводится из public source; добавленная форма не может остаться без native-аудита."""
    prefix = 'onec/integrations/onec/plugin/src/'
    expected = {name[len(prefix):] for name in payload if name.startswith(prefix) and name.endswith(('.xml', '.bsl'))}
    modules = {name for name in expected if name.endswith('.bsl')}
    native = audit.get('nativeFiles', [])
    audited = audit.get('modules', [])
    if not isinstance(native, list) or not isinstance(audited, list) \
        or any(not isinstance(item, dict) or not isinstance(item.get('path'), str) for item in native + audited):
        raise BundleError('Повреждён комплект native-аудита EPF.')
    if {item['path'] for item in native} != expected or len(native) != len(expected) \
        or {item['path'] for item in audited} != modules or len(audited) != len(modules):
        raise BundleError('Native-аудит не покрывает точный актуальный комплект XML/BSL.')
    if 'PeopleProject/Ext/ObjectModule.bsl' not in modules or len(modules) < 2:
        raise BundleError('Нужны ObjectModule и управляемая форма обработки.')


def verify_runtime_proof(payload, public_digest):
    """Связывает обезличенный private-smoke proof с public SHA/BSL, сохраняя явный отказ от public/Windows runtime claim."""
    name = 'verification/onec-runtime-proof.json'
    if name not in payload:
        raise BundleError('Отсутствует обезличенное доказательство области runtime smoke.')
    proof = json.loads(payload[name])
    if not isinstance(proof, dict) or proof.get('schemaVersion') != 1 \
        or proof.get('publicArtifactSha256') != public_digest:
        raise BundleError('Runtime proof относится к другой публичной EPF.')
    smoke_hash = proof.get('artifactSha256')
    if not isinstance(smoke_hash, str) or not re.fullmatch('[a-f0-9]{64}', smoke_hash) or smoke_hash == public_digest:
        raise BundleError('Нужно явно отличать private smoke от публичной EPF.')
    required = {'nativeRuntime': True, 'syntheticLoopbackOnly': True, 'mailOrMaxSent': False,
        'publicArtifactRuntimeVerified': False, 'windowsProfVerified': False,
        'objectModuleMatchesAfterOnlyConfigPathTransform': True}
    if any(proof.get(key) is not value for key, value in required.items()):
        raise BundleError('Неподтверждённая или расширенная область runtime smoke.')
    object_path = 'onec/integrations/onec/plugin/src/PeopleProject/Ext/ObjectModule.bsl'
    if object_path not in payload or sha(payload[object_path]) != proof.get('objectModuleSha256'):
        raise BundleError('Runtime proof расходится с текущим публичным ObjectModule.')
    if type(proof.get('checksCount')) is not int or proof['checksCount'] < 1:
        raise BundleError('Нет подтверждённых runtime-проверок.')


def verify_e2e_proof(payload, public_digest):
    """Проверяет обезличенную область ручного E2E: create→PHP→personalMVC; не объявляет полный runtime публичной EPF/ПРОФ."""
    name = 'verification/onec-e2e-proof.json'
    if name not in payload:
        raise BundleError('Отсутствует обезличенное доказательство ручного E2E.')
    proof = json.loads(payload[name])
    if not isinstance(proof, dict) or proof.get('schemaVersion') != 1 or proof.get('publicArtifactSha256') != public_digest:
        raise BundleError('Ручной E2E относится к другой публичной EPF.')
    private_hash = proof.get('privateE2eArtifactSha256')
    if not isinstance(private_hash, str) or not re.fullmatch('[a-f0-9]{64}', private_hash) or private_hash == public_digest:
        raise BundleError('Ручная проверка обязана различать private E2E и public EPF.')
    expected = {'actualOnecFormUserConfirmed': True, 'realPhpTeacherApi': True, 'nativeStudentMvc': True,
        'authorDisplayNameVerified': True, 'authorPlatformIdExposed': False, 'syntheticLoopbackOnly': True,
        'externalUniversitySystemsUsed': False, 'objectModuleMatchesAfterOnlyConfigPathTransform': True,
        'privateArtifactNativeRoundtrip': True, 'publicArtifactRuntimeVerified': False, 'windowsProfVerified': False}
    if any(proof.get(key) is not value for key, value in expected.items()) or proof.get('workflow') != 'direct' \
        or proof.get('scope') != 'manual-create-to-student-card':
        raise BundleError('Неподтверждённая или расширенная область ручного E2E.')
    for key in ['personalInvitationCount', 'distinctRecipientCount', 'unchangedOriginalFiles']:
        if type(proof.get(key)) is not int or proof[key] < 1:
            raise BundleError('Нет фактических счётчиков ручного E2E.')
    if proof['personalInvitationCount'] != proof['distinctRecipientCount']:
        raise BundleError('Счётчики персональных адресатов ручного E2E не совпадают.')
    if any(type(proof.get(key)) is not int or proof[key] != 0 for key in ['emailJobs', 'maxJobs']):
        raise BundleError('Ручной E2E не должен отправлять внешние уведомления.')
    allowed = {'schemaVersion', 'asOfUtc', 'scope', 'workflow', 'personalInvitationCount', 'distinctRecipientCount',
        'unchangedOriginalFiles', 'emailJobs', 'maxJobs', 'privateE2eArtifactSha256', 'publicArtifactSha256', 'objectModuleSha256', *expected}
    if set(proof) - {'manualCancelAfterFix'} != allowed:
        raise BundleError('E2E proof содержит лишние или пропущенные поля; ID/названия/пути в него не входят.')
    source = payload.get('onec/integrations/onec/plugin/src/PeopleProject/Ext/ObjectModule.bsl')
    if source is None or sha(source) != proof.get('objectModuleSha256'):
        raise BundleError('Ручной E2E не связан с текущим публичным ObjectModule.')
    if 'manualCancelAfterFix' in proof:
        prefix = 'onec/integrations/onec/plugin/src/'
        count = sum(name.startswith(prefix) and name.endswith('.bsl') for name in payload)
        verify_e2e_cancel_stage(proof['manualCancelAfterFix'], public_digest, count)


def verify_e2e_cancel_stage(stage, public_digest, module_count):
    """Отдельный ручной cancel не стирает исторический create; complete остаётся явно непроверенным вручную."""
    fields = {'asOfUtc', 'userConfirmed', 'privateE2eArtifactSha256', 'publicArtifactSha256', 'realPhpLifecycle',
        'nativeStudentMvcState', 'studentActionsVisible', 'allBslModulesMatchAfterOnlyConfigPathTransform',
        'matchingPublicBslModuleCount', 'emailJobs', 'maxJobs', 'manualCompleteVerified'}
    if not isinstance(stage, dict) or set(stage) != fields or stage.get('publicArtifactSha256') != public_digest:
        raise BundleError('Неверная обезличенная область ручной отмены.')
    private_hash = stage.get('privateE2eArtifactSha256')
    if not isinstance(private_hash, str) or not re.fullmatch('[a-f0-9]{64}', private_hash) or private_hash == public_digest:
        raise BundleError('Ручная отмена обязана различать private/public артефакты.')
    expected = {'userConfirmed': True, 'studentActionsVisible': False,
        'allBslModulesMatchAfterOnlyConfigPathTransform': True, 'manualCompleteVerified': False}
    if any(stage.get(key) is not value for key, value in expected.items()) \
        or stage.get('realPhpLifecycle') != 'cancelled' or stage.get('nativeStudentMvcState') != 'cancelled':
        raise BundleError('Ручная отмена не подтверждена или объявляет непроверенные действия.')
    if type(stage.get('matchingPublicBslModuleCount')) is not int or stage['matchingPublicBslModuleCount'] != module_count:
        raise BundleError('Ручная отмена относится к другому комплекту BSL.')
    if any(type(stage.get(key)) is not int or stage[key] != 0 for key in ['emailJobs', 'maxJobs']):
        raise BundleError('Ручная отмена не должна отправлять внешние уведомления.')


def verify_zip(path):
    """Читает ZIP с ограничениями имён, числа/размера/ratio; не распаковывает и не выполняет файлы."""
    payload = {}
    with zipfile.ZipFile(path) as archive:
        info = archive.infolist()
        if len(info) > MAX_FILES + 1 or sum(item.file_size for item in info) > MAX_TOTAL_BYTES:
            raise BundleError('Пределы ZIP превышены.')
        seen = set()
        for item in info:
            name = str(safe_name(item.filename))
            mode = item.external_attr >> 16
            if item.is_dir() or stat.S_ISLNK(mode) or name.casefold() in seen or item.flag_bits & 1:
                raise BundleError('Дубликат, symlink, каталог или шифрованный файл в ZIP запрещён.')
            if item.file_size > 0 and item.file_size / max(1, item.compress_size) > 150:
                raise BundleError('Подозрительное сжатие ZIP.')
            seen.add(name.casefold())
            payload[name] = archive.read(item)
    return verify_payload(payload)


def verify_directory(root):
    """Проверяет распакованный комплект, отказывая при лишнем файле, symlink или изменении SHA."""
    payload = {}
    for file in root.rglob('*'):
        if file.is_symlink():
            raise BundleError('Symlink в распакованном комплекте запрещён.')
        if file.is_file():
            name = file.relative_to(root).as_posix()
            safe_name(name)
            payload[name] = stable_read(file)
    return verify_payload(payload)


def main():
    """CLI выполняет только проверку, без установки или автоматической правки файлов."""
    parser = argparse.ArgumentParser(description=__doc__)
    group = parser.add_mutually_exclusive_group(required=True)
    group.add_argument('--zip', type=Path)
    group.add_argument('--bundle-root', type=Path)
    args = parser.parse_args()
    try:
        result = verify_zip(args.zip) if args.zip else verify_directory(args.bundle_root)
        print(json.dumps(result, ensure_ascii=False, indent=2))
        return 0
    except (BundleError, OSError, ValueError, zipfile.BadZipFile) as error:
        print('Проверка не пройдена: ' + str(error), file=sys.stderr)
        return 1


if __name__ == '__main__':
    raise SystemExit(main())
