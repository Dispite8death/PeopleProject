#!/usr/bin/env python3
"""Unit-проверки границ сборщика без запуска 1С, сокетов или чужих информационных баз."""
from pathlib import Path
import json
import tempfile
import unittest
import xml.etree.ElementTree as ET
from unittest.mock import patch
from build import form_data_paths, form_reserved_writes
from smoke import prepare
from settings import ROOT, OWNER, MARKER, BuildError, load, validate_paths, filebase
from runner import read_result
from staging import test_copy


class ToolTests(unittest.TestCase):
    """Проверяет private-only staging, marker ownership и честные числовые результаты платформы."""
    def setUp(self):
        """Создаёт только новый свой временный каталог внутри .local проекта."""
        self.temp = tempfile.TemporaryDirectory(prefix='onec-tools-unit-', dir=ROOT / '.local')
        self.folder = Path(self.temp.name)
        self.config = load()
        self.config['filebase'] = self.folder / 'fresh_test'
        self.config['privateDirectory'] = self.folder

    def tearDown(self):
        """Удаляет только каталог, созданный конкретным тестом; настоящий runtime не затрагивает."""
        self.temp.cleanup()

    def test_marker_ownership(self):
        """Новая своя база получает marker; непустая чужая не изменяется."""
        base = filebase(self.config)
        self.assertEqual(json.loads((base / MARKER).read_text()), OWNER)
        self.assertEqual(filebase(self.config), base)
        (base / MARKER).write_text('{}')
        with self.assertRaises(BuildError):
            filebase(self.config)
        self.assertEqual((base / MARKER).read_text(), '{}')

    def test_unsafe_paths(self):
        """Рабочая база и публичный test artifact запрещаются до запуска платформы."""
        for key, value in [('filebase', ROOT / '.local/real'), ('filebase', ROOT / 'output/demo_test'),
                           ('output', ROOT / 'public/unsafe.epf'), ('source', ROOT / 'docs/unknown.xml')]:
            candidate = self.config | {key: value}
            with self.assertRaises(BuildError):
                validate_paths(candidate)

    def test_test_artifact_boundary(self):
        """testArtifact разрешён только с private source/output, не меняет public output."""
        service = self.folder / 'service.json'
        service.write_text('{"notReadByBuilder":"sentinel"}')
        staged = test_copy(self.config, service)
        validate_paths(staged)
        module = staged['source'].parent / 'PeopleProject/Ext/ObjectModule.bsl'
        self.assertIn(str(service), module.read_text())
        original = self.config['source'].parent / 'PeopleProject/Ext/ObjectModule.bsl'
        self.assertNotIn(str(service), original.read_text())
        self.assertEqual(json.loads(service.read_text())['notReadByBuilder'], 'sentinel')

    def test_result_codes(self):
        """Нет результата/нечисловой/слишком большой файл не становится успехом."""
        result = self.folder / 'result'
        self.assertIsNone(read_result(result))
        for content, expected in [(b'\xef\xbb\xbf0', 0), ('1'.encode('utf-16'), 1), (b'not-number', None), (b'0' * 129, None)]:
            result.write_bytes(content)
            self.assertEqual(read_result(result), expected)

    def test_unknown_config_fields(self):
        """Неизвестные/секретные настройки не разрешаются в build JSON."""
        value = json.loads(Path(__file__).with_name('config.example.json').read_text())
        value['password'] = 'synthetic-not-a-real-password'
        path = self.folder / 'config.json'
        path.write_text(json.dumps(value))
        with self.assertRaises(BuildError):
            load(path)

    def test_table_binding_requires_declared_column(self):
        """Утраченная Columns при сохранённых видимых полях отклоняется до долгой нативной сборки."""
        form = ET.fromstring('''<Form xmlns="http://v8.1c.ru/8.3/xcf/logform">
          <ChildItems><Table name="Table"><DataPath>Rows</DataPath><ChildItems>
            <CheckBoxField><DataPath>Rows.Selected</DataPath></CheckBoxField>
          </ChildItems></Table></ChildItems>
          <Attributes><Attribute name="Rows"><Columns><Column name="Selected"/></Columns></Attribute></Attributes>
        </Form>''')
        form_data_paths(form)
        attribute = form.find('{http://v8.1c.ru/8.3/xcf/logform}Attributes')[0]
        attribute.remove(attribute[0])
        with self.assertRaises(BuildError):
            form_data_paths(form)

    def test_smoke_cannot_overwrite_interactive_artifact(self):
        """Автозавершающаяся тестовая форма получает другой файл, чем интерактивный просмотр."""
        (self.folder / 'peopleproject-onec.json').write_text('{}')
        with patch('smoke.build', return_value={'sha256': 'synthetic-build-proof'}):
            staged, report = prepare(self.config, self.folder)
        self.assertEqual(staged['output'], self.folder / 'PeopleProject.smoke.epf')
        self.assertNotEqual(staged['output'], self.folder / 'PeopleProject.test.epf')
        self.assertTrue(report.is_relative_to(self.folder))

    def test_readonly_form_parameters_are_not_local_storage(self):
        """Ошибка отмены/завершения обнаруживается до Designer; одноимённые слова в сообщениях допустимы."""
        for source in ['Параметры = Новый Структура();', 'ThisObject.Parameters = Value;', 'ЭтотОбъект.Параметры = Данные;']:
            with self.assertRaises(BuildError):
                form_reserved_writes(source)
        form_reserved_writes('// Параметры = запрещено\nСообщить("Параметры = текст");\nДанныеДействия = Новый Структура();')

    def test_no_persistent_package_storage(self):
        """Обработка/пример/smoke не возвращают удалённое файловое сохранение заявок."""
        source = self.config['source'].parent / 'PeopleProject/Ext/ObjectModule.bsl'
        module = source.read_text()
        for removed in ('journalDirectory', 'СохранитьЧерновик', 'ПрочитатьЧерновик', 'ПутьЧерновика'):
            self.assertNotIn(removed, module)
        example = ROOT / 'integrations/onec/plugin/server/peopleproject-onec.example.json'
        self.assertNotIn('journalDirectory', json.loads(example.read_text()))
        smoke = Path(__file__).with_name('templates') / 'SmokeFormModule.bsl'
        self.assertNotIn('ПроверитьЖурнал', smoke.read_text())


if __name__ == '__main__':
    unittest.main()
