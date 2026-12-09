"""Конечная recipient-проекция: понятные shared-папки, обязательный runtime и отсутствие developer-материалов."""
import json
import unittest
from common import BundleError
from recipient_projection import FIRST, SECOND, START, CHECKSUMS, PACK_INSTRUCTIONS, verify_layout


def fixture():
    """Безвредный словарь файлов для проверки только правил проекции; никаких engine/DB/сети."""
    files = {START: b'fixture', CHECKSUMS: b'{}', 'PeopleProject.epf': b'fixture artifact',
        'peopleproject-onec.example.json': json.dumps({'enabled': False, 'testMode': False, 'token': ''}).encode(),
        'Исходники 1С/PeopleProject.xml': b'<fixture/>', 'Исходники 1С/PeopleProject/Ext/ObjectModule.bsl': b'fixture'}
    for variant in [FIRST, SECOND]:
        root = variant + '/'
        files[root + 'ЛК/application/controllers/EventsController.php'] = b'fixture'
        files[root + 'Серверная часть/app/bootstrap.php'] = b'fixture'
        files[root + 'ЛК/modules/peopleproject-events/bridge/ModuleConfig.php'] = b'fixture module config'
        files[root + 'Серверная часть/integrations/portal/svgu/bridge/ModuleConfig.php'] = b'fixture module config'
        files[root + 'ЛК/modules/peopleproject-events/config-location.php'] = b'<?php return null;'
        files[root + 'Серверная часть/docs/sdo/reference/host-lk-schema.json'] = b'{}'
    files[SECOND + '/ЛК/index.php'] = b'fixture original'
    for filename in ['Краткое описание модуля.pdf', 'Подключения и персональные данные.pdf', 'Установка модуля в ЛК.pdf',
        'Обработка 1С - установка и работа.pdf', 'Уведомления и настройки.pdf', 'svgu-module-flow.svg', *PACK_INSTRUCTIONS]:
        files[filename] = b'fixture instruction'
    for filename in ['1С - карточка заявки.png', 'Студент - приглашение.jpg', '1С - отменённая заявка.png', 'Подписи.txt']:
        files['Скриншоты/' + filename] = b'fixture image'
    return files


class RecipientTests(unittest.TestCase):
    """Защита от повторного смешивания dev workspace с передачей владельцу."""
    def test_clean_projection_and_original_licence(self):
        """Два варианта обязательны, native vendor README из предоставленного original допустим."""
        files = fixture()
        files[SECOND + '/ЛК/vendor/README.md'] = b'original licence'
        verify_layout(files)
        self.assertEqual(len([path for path in files if '/' not in path and path.endswith('.txt')]), 6)

    def test_developer_materials_rejected(self):
        """Нет tools/verification/scripts1С/tests/README или дублирующихся инструкций в вариантах."""
        for path in ['tools/verify.py', 'verification/proof.json', '1С/scripts/build.py', '1С/tests/mock.py',
            FIRST + '/Серверная часть/README.md', FIRST + '/Инструкции/личная памятка.pdf']:
            with self.subTest(path=path), self.assertRaises(BundleError):
                verify_layout(fixture() | {path: b'not for recipient'})

    def test_runtime_metadata_and_module_config_required(self):
        """Без runtime reference либо с расходящимися web/CLI конфигами передача не принимается."""
        files = fixture()
        del files[FIRST + '/Серверная часть/docs/sdo/reference/host-lk-schema.json']
        with self.assertRaises(BundleError):
            verify_layout(files)
        files = fixture()
        files[FIRST + '/Серверная часть/integrations/portal/svgu/bridge/ModuleConfig.php'] = b'different'
        with self.assertRaises(BundleError):
            verify_layout(files)

    def test_single_shared_instructions_and_disabled_onec(self):
        """Общие инструкции ровно по списку, JSON1С выключен и не содержит Bearer."""
        files = fixture()
        files['лишний файл.txt'] = b'unneeded'
        with self.assertRaises(BundleError):
            verify_layout(files)
        files = fixture()
        files['peopleproject-onec.example.json'] = b'{"enabled":true,"testMode":false,"token":""}'
        with self.assertRaises(BundleError):
            verify_layout(files)

    def test_documents_and_plugin_are_root_files(self):
        """Старые папки Инструкции/1С и дубли PDF/EPF внутри устанавливаемых вариантов запрещены."""
        for path in ['Инструкции/Установка модуля в ЛК.pdf', '1С/PeopleProject.epf',
            FIRST + '/Серверная часть/Установка модуля в ЛК.pdf', FIRST + '/ЛК/PeopleProject.epf',
            'Исходники 1С/PeopleProject.epf']:
            with self.subTest(path=path), self.assertRaises(BundleError):
                verify_layout(fixture() | {path: b'no duplicate'})

    def test_obsolete_runtime_configs_are_excluded(self):
        """Старые standalone/legacy examples не путают владельца native-раздела; инструкции обоих паков обязательны."""
        for filename in ['config/sdo.example.php', 'config/integrations/sdo.example.php', 'config/modules/events.example.php']:
            with self.subTest(filename=filename), self.assertRaises(BundleError):
                verify_layout(fixture() | {FIRST + '/Серверная часть/' + filename: b'old example'})
        files = fixture()
        del files[PACK_INSTRUCTIONS[0]]
        with self.assertRaises(BundleError):
            verify_layout(files)


if __name__ == '__main__':
    unittest.main()
