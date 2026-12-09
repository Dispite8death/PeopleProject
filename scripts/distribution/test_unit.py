"""Негативные проверки allowlist/ZIP/установщика: никаких исходных БД и сетевых процессов."""
from pathlib import Path
import os
import stat
import subprocess
import tempfile
import unittest
import zipfile
from common import BundleError, assert_interactive_main, audit_config_values, manifest_entries, safe_name, sha
import json
from install import apply_new, installation_plan
from verify import verify_e2e_proof, verify_epf_inventory, verify_recipient_paths, verify_runtime_proof, verify_zip
from policy import plan


class DistributionPolicyTests(unittest.TestCase):
    """Подмена путей/архива/конфига не должна превратить поставку в произвольное копирование."""
    def test_unsafe_paths(self):
        """Unix/Windows traversal, приватные каталоги и управляющие символы отвергаются."""
        for path in ['/root/file', '../file', 'a/../file', 'a\\b', 'C:/file', 'a//b', '.local/config.php',
            'server/module/vendor/x', 'tools/__pycache__/x', 'a\nfile']:
            with self.subTest(path=path), self.assertRaises(BundleError):
                safe_name(path)

    def test_manifest_duplicate_case(self):
        """Разные регистры нельзя использовать как два destination на Windows."""
        entries = [{'path': path, 'bytes': 0, 'sha256': '0' * 64, 'source': 'public/example.php'}
            for path in ['tools/File.py', 'tools/file.py']]
        with self.assertRaises(BundleError):
            manifest_entries({'schemaVersion': 1, 'files': entries})

    def test_manifest_wrong_types(self):
        """Неверные JSON-типы дают контролируемый отказ, до записи/копирования файлов."""
        for manifest in [[], None, {'schemaVersion': True, 'files': []}, {'schemaVersion': 1, 'files': [
            {'path': 'tools/a', 'source': 'scripts/a', 'bytes': 0, 'sha256': 123}]}]:
            with self.subTest(value=type(manifest).__name__), self.assertRaises(BundleError):
                manifest_entries(manifest)

    def test_public_credentials(self):
        """Публичные JSON допускают только пустые секреты/явный placeholder, включая неверные типы."""
        for value in ['not-a-public-secret', {'hidden': True}, ['nested'], 123, False]:
            with self.subTest(value=type(value).__name__), self.assertRaises(BundleError):
                audit_config_values({'token': value}, 'public/example.json')
        audit_config_values({'token': '', 'password': 'REPLACE_LOCALLY'}, 'public/example.json')

    def test_zip_unsafe_member(self):
        """Небезопасный путь отвергается ещё до попытки чтения manifest."""
        with tempfile.TemporaryDirectory() as temporary:
            archive = Path(temporary) / 'bad.zip'
            with zipfile.ZipFile(archive, 'w') as output:
                output.writestr('../private', b'not extracted')
            with self.assertRaises(BundleError):
                verify_zip(archive)

    def test_zip_symlink(self):
        """Symlink не становится ссылкой на приватный файл при извлечении."""
        with tempfile.TemporaryDirectory() as temporary:
            archive = Path(temporary) / 'bad.zip'
            item = zipfile.ZipInfo('tools/link')
            item.external_attr = (stat.S_IFLNK | 0o777) << 16
            with zipfile.ZipFile(archive, 'w') as output:
                output.writestr(item, b'/private/config')
            with self.assertRaises(BundleError):
                verify_zip(archive)

    def test_zip_ratio(self):
        """Подозрительный коэффициент сжатия отвергается до распаковки."""
        with tempfile.TemporaryDirectory() as temporary:
            archive = Path(temporary) / 'bad.zip'
            with zipfile.ZipFile(archive, 'w', compression=zipfile.ZIP_DEFLATED) as output:
                output.writestr('tools/high-ratio', b'0' * 1000000)
            with self.assertRaises(BundleError):
                verify_zip(archive)

    def test_new_files_only(self):
        """План не меняет исходник, apply создаёт новый файл, повтор никогда не перезаписывает."""
        with tempfile.TemporaryDirectory() as temporary:
            base = Path(temporary)
            host, bundle = base / 'host', base / 'bundle'
            host.mkdir()
            (host / 'index.php').write_text('unchanged original')
            additions = bundle / 'host-additions/application'
            additions.mkdir(parents=True)
            (additions / 'own.php').write_text('own addition')
            plan = installation_plan(bundle, host)
            self.assertFalse((host / 'application/own.php').exists())
            apply_new(plan)
            self.assertEqual((host / 'index.php').read_text(), 'unchanged original')
            with self.assertRaises(BundleError):
                installation_plan(bundle, host)

    def test_parent_symlink(self):
        """Существующий symlink в целевом пути не позволяет выйти за HTTP-root."""
        with tempfile.TemporaryDirectory() as temporary:
            base = Path(temporary)
            host, bundle, outside = base / 'host', base / 'bundle', base / 'outside'
            host.mkdir()
            outside.mkdir()
            (host / 'index.php').write_text('unchanged')
            (host / 'application').symlink_to(outside, target_is_directory=True)
            additions = bundle / 'host-additions/application'
            additions.mkdir(parents=True)
            (additions / 'own.php').write_text('new file')
            with self.assertRaises(BundleError):
                installation_plan(bundle, host)
            self.assertEqual(list(outside.iterdir()), [])

    def test_examples_match_readers(self):
        """Публичные шаблоны проходят настоящие PHP readers через fake PDO, без сети и БД."""
        root = Path(__file__).resolve().parents[2]
        result = subprocess.run(['bash', str(root / 'scripts/php.sh'), str(root / 'scripts/distribution/check_examples.php')],
            capture_output=True, text=True, cwd=root)
        self.assertEqual(result.returncode, 0, 'Public examples do not match SourceConfig/PrivateSettings/Destination')
        self.assertIn('PASS public source wrapper', result.stdout)

    def test_smoke_scope_cannot_expand(self):
        """Private smoke не становится проверкой public EPF/Windows; чужой SHA/BSL даёт отказ."""
        module = b'synthetic module only'
        proof = {'schemaVersion': 1, 'publicArtifactSha256': 'a' * 64, 'artifactSha256': 'b' * 64,
            'nativeRuntime': True, 'syntheticLoopbackOnly': True, 'mailOrMaxSent': False,
            'publicArtifactRuntimeVerified': False, 'windowsProfVerified': False,
            'objectModuleMatchesAfterOnlyConfigPathTransform': True, 'objectModuleSha256': sha(module), 'checksCount': 15}
        payload = {'onec/integrations/onec/plugin/src/PeopleProject/Ext/ObjectModule.bsl': module,
            'verification/onec-runtime-proof.json': json.dumps(proof).encode()}
        verify_runtime_proof(payload, 'a' * 64)
        for key, value in [('publicArtifactSha256', 'c' * 64), ('publicArtifactRuntimeVerified', True),
            ('windowsProfVerified', True), ('objectModuleSha256', 'd' * 64)]:
            payload['verification/onec-runtime-proof.json'] = json.dumps(proof | {key: value}).encode()
            with self.subTest(key=key), self.assertRaises(BundleError):
                verify_runtime_proof(payload, 'a' * 64)

    def test_epf_inventory_tracks_added_forms(self):
        """Число форм не зашито: новый исходник требует matching native XML и модуль в аудите."""
        paths = ['PeopleProject.xml', 'PeopleProject/Ext/ObjectModule.bsl',
            'PeopleProject/Forms/Main.xml', 'PeopleProject/Forms/Main/Ext/Form/Module.bsl']
        prefix = 'onec/integrations/onec/plugin/src/'
        payload = {prefix + path: b'synthetic only' for path in paths}
        proof = {'nativeFiles': [{'path': path} for path in paths],
            'modules': [{'path': path} for path in paths if path.endswith('.bsl')]}
        verify_epf_inventory(payload, proof)
        payload[prefix + 'PeopleProject/Forms/NewCard.xml'] = b'new synthetic form'
        with self.assertRaises(BundleError):
            verify_epf_inventory(payload, proof)
        proof['nativeFiles'].append({'path': 'PeopleProject/Forms/NewCard.xml'})
        verify_epf_inventory(payload, proof)
        payload[prefix + 'PeopleProject/Forms/NewCard/Ext/Form/Module.bsl'] = b'new synthetic module'
        with self.assertRaises(BundleError):
            verify_epf_inventory(payload, proof)

    def test_interactive_form_cannot_auto_exit(self):
        """Реальные RU/EN вызовы блокируются, комментарии/строки/похожие имена не принимаются за вызов."""
        for source in ['ЗавершитьРаботуСистемы();', 'Exit (0);', '// comment\nExit();',
            'завершитьработусистемы\n();', 'Текст = "Exit()";\nExit();']:
            with self.subTest(source=source[:12]), self.assertRaises(BundleError):
                assert_interactive_main(source.encode())
        for source in ['// ЗавершитьРаботуСистемы();\nСообщить("Exit()");',
            'Текст = "цитата ""Exit()"" // внутри строки";', 'ExitCode();', 'Текст = "Exit()\n|ещё строка";']:
            assert_interactive_main(source.encode())

    def test_manual_e2e_scope_is_private_and_minimal(self):
        """Manual create-проверку нельзя расширить до public/ПРОФ или добавить requestId/private path в proof."""
        module = b'synthetic only'
        proof = {'schemaVersion': 1, 'asOfUtc': '2026-12-10T00:00:00Z', 'scope': 'manual-create-to-student-card', 'workflow': 'direct',
            'actualOnecFormUserConfirmed': True, 'realPhpTeacherApi': True, 'nativeStudentMvc': True,
            'authorDisplayNameVerified': True, 'authorPlatformIdExposed': False, 'syntheticLoopbackOnly': True,
            'externalUniversitySystemsUsed': False, 'objectModuleMatchesAfterOnlyConfigPathTransform': True,
            'privateArtifactNativeRoundtrip': True, 'publicArtifactRuntimeVerified': False, 'windowsProfVerified': False,
            'personalInvitationCount': 3, 'distinctRecipientCount': 3, 'unchangedOriginalFiles': 1256,
            'emailJobs': 0, 'maxJobs': 0, 'privateE2eArtifactSha256': 'b' * 64, 'publicArtifactSha256': 'a' * 64,
            'objectModuleSha256': sha(module)}
        payload = {'verification/onec-e2e-proof.json': json.dumps(proof).encode(),
            'onec/integrations/onec/plugin/src/PeopleProject/Ext/ObjectModule.bsl': module}
        verify_e2e_proof(payload, 'a' * 64)
        for changes in [{'requestId': 'must-not-publish'}, {'publicArtifactRuntimeVerified': True},
            {'emailJobs': 1}, {'publicArtifactSha256': 'c' * 64}]:
            payload['verification/onec-e2e-proof.json'] = json.dumps(proof | changes).encode()
            with self.subTest(fields=list(changes)), self.assertRaises(BundleError):
                verify_e2e_proof(payload, 'a' * 64)
        stage = {'asOfUtc': '2026-12-10T00:00:00Z', 'userConfirmed': True, 'privateE2eArtifactSha256': 'c' * 64,
            'publicArtifactSha256': 'a' * 64, 'realPhpLifecycle': 'cancelled', 'nativeStudentMvcState': 'cancelled',
            'studentActionsVisible': False, 'allBslModulesMatchAfterOnlyConfigPathTransform': True,
            'matchingPublicBslModuleCount': 1, 'emailJobs': 0, 'maxJobs': 0, 'manualCompleteVerified': False}
        payload['verification/onec-e2e-proof.json'] = json.dumps(proof | {'manualCancelAfterFix': stage}).encode()
        verify_e2e_proof(payload, 'a' * 64)
        payload['verification/onec-e2e-proof.json'] = json.dumps(proof | {'manualCancelAfterFix': stage | {'manualCompleteVerified': True}}).encode()
        with self.assertRaises(BundleError):
            verify_e2e_proof(payload, 'a' * 64)

    def test_recipient_payload_excludes_personal_handoff(self):
        """Наш teacher ZIP не содержит Markdown/README/тестов; родной original в этой проверке не участвует."""
        for path in ['docs/sdo/ONEC-WINDOWS-HANDOFF.md', 'onec/README.txt', 'onec/tests/onec/mock_server.py',
            'onec/scripts/onec/templates/SmokeForm.xml', 'onec/scripts/onec/smoke.py', 'verification/test-shim.php']:
            with self.subTest(path=path), self.assertRaises(BundleError):
                verify_recipient_paths({path: b'do not send'})
        root = Path(__file__).resolve().parents[2]
        destinations = {destination: b'' for source, destination in plan(root)}
        verify_recipient_paths(destinations)
        self.assertIn('START.txt', destinations)
        self.assertEqual(len([path for path in destinations if path.startswith('Инструкции/') and path.endswith('.pdf')]), 5)
        self.assertFalse(any(path.startswith('docs/') for path in destinations))
        self.assertIn('server/module/docs/sdo/reference/host-lk-schema.json', destinations)


if __name__ == '__main__':
    unittest.main()
