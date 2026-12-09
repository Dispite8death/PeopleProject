"""Копия исходников для закрытой тестовой EPF: в артефакт попадает путь, но никогда не содержимое секрета."""
from pathlib import Path
import re
import shutil
import uuid
from settings import ROOT, BuildError, inside, project_path


def test_copy(config, config_file):
    """Меняет единственный server-only путь в приватной копии, не трогая опубликованный src/EPF."""
    service_file = project_path(str(config_file))
    if not inside(service_file, ROOT / '.local') or not service_file.is_file() or any(ord(char) < 32 for char in str(service_file)):
        raise BuildError('Тестовый конфиг должен быть существующим обычным файлом внутри .local проекта.')
    stage = config['privateDirectory'] / ('source-test-' + uuid.uuid4().hex)
    shutil.copytree(config['source'].parent, stage)
    module = stage / config['source'].stem / 'Ext/ObjectModule.bsl'
    source = module.read_text(encoding='utf-8-sig')
    pattern = r'(Функция ФайлНастроек\(\)\s*\n)\s*Возврат КаталогПрограммы\(\) \+ "conf/peopleproject-onec\.json";'
    replacement = '\\1    Возврат "' + str(service_file).replace('"', '""') + '";'
    source, count = re.subn(pattern, lambda match: match[1] + '    Возврат "' + str(service_file).replace('"', '""') + '";', source)
    if count != 1:
        raise BuildError('Не найдено единственное подтверждённое выражение server config path; исходник не изменён.')
    module.write_text(source, encoding='utf-8')
    result = config.copy()
    result.update(source=stage / config['source'].name, output=config['privateDirectory'] / 'PeopleProject.test.epf', testArtifact=True)
    return result
