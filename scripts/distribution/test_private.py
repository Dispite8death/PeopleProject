"""Файловые negative-тесты private-передачи: original не исполняется, credential/PII fixtures отсутствуют."""
import hashlib
import json
from pathlib import Path
import tempfile
import unittest
from common import BundleError
from install import installation_plan
from private_bundle import copy_original, original_entries, verify_original, write_archive
from private_verify import verify_zip


def fixture(base):
    """Три безвредных файла: engine index, vendor library и исключаемая metadata; только собственный temp."""
    original = base / 'original'
    files = {'index.php': b'<?php // never execute fixture', 'vendor/lib.php': b'<?php // synthetic library',
        'vendor/README.md': b'original vendor licence and instructions', '.DS_Store': b'fixture metadata'}
    records = []
    for name, data in files.items():
        path = original / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(data)
        records.append({'path': name, 'bytes': len(data), 'sha256': hashlib.sha256(data).hexdigest()})
    manifest = base / 'manifest.json'
    manifest.write_text(json.dumps({'files': records}))
    review = {'schemaVersion': 1, 'originalManifestSha256': hashlib.sha256(manifest.read_bytes()).hexdigest(),
        'reviewedFileCount': len(records), 'safeForReturnToSourceOwner': True, 'unresolvedCandidates': 0,
        'credentialsClassification': 'placeholders-only', 'excludedFiles': ['.DS_Store']}
    audit = base / 'audit.json'
    audit.write_text(json.dumps(review))
    return original, manifest, audit, review


class PrivateReturnTests(unittest.TestCase):
    """Приватная передача разрешает только reviewed original и неизменяющий overlay новых файлов."""
    def test_unreviewed_original_is_blocked(self):
        """Потенциально рабочие credentials или неизвестные кандидаты не проходят автоматически."""
        with tempfile.TemporaryDirectory() as folder:
            original, manifest, audit, review = fixture(Path(folder))
            for change in [{'safeForReturnToSourceOwner': False}, {'unresolvedCandidates': 1}, {'credentialsClassification': 'unknown'}]:
                audit.write_text(json.dumps(review | change))
                with self.subTest(change=change), self.assertRaises(BundleError):
                    original_entries(original, manifest, audit)

    def test_original_changes_invalidate_audit(self):
        """Изменённый исходный файл не копируется на основании старого SHA-аудита."""
        with tempfile.TemporaryDirectory() as folder:
            original, manifest, audit, review = fixture(Path(folder))
            (original / 'index.php').write_text('changed source')
            with self.assertRaises(BundleError):
                original_entries(original, manifest, audit)

    def test_vendor_copy_and_no_engine_overwrite(self):
        """Vendor нужен полному ЛК, metadata исключена, совпадающий index остаётся неприкосновенным."""
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            original, manifest, audit, review = fixture(root)
            entries, excluded = original_entries(original, manifest, audit)
            host = root / 'host'
            self.assertEqual(copy_original(original, host, entries, excluded), 3)
            self.assertTrue((host / 'vendor/lib.php').is_file())
            self.assertEqual((host / 'vendor/README.md').read_bytes(), (original / 'vendor/README.md').read_bytes())
            self.assertFalse((host / '.DS_Store').exists())
            additions = root / 'module/host-additions'
            additions.mkdir(parents=True)
            (additions / 'index.php').write_text('attempted overwrite')
            with self.assertRaises(BundleError):
                installation_plan(root / 'module', host)
            verify_original(original, entries)

    def test_private_zip_covers_every_byte(self):
        """Vendor и русские пути разрешены; изменённые байты после публикации SHA отвергаются."""
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder) / 'content'
            file = root / '02 - ЛК с модулем/lk/vendor/lib.php'
            file.parent.mkdir(parents=True)
            file.write_text('<?php // synthetic only')
            output = Path(folder) / 'private.zip'
            result = write_archive(root, output, {'originalEngineExecuted': False})
            self.assertEqual(result['files'], 1)
            self.assertTrue(verify_zip(output)['ok'])
            import zipfile
            with zipfile.ZipFile(output, 'a') as archive:
                archive.writestr('extra.txt', b'not in manifest')
            with self.assertRaises(ValueError):
                verify_zip(output)


if __name__ == '__main__':
    unittest.main()
