#!/usr/bin/env python3
"""Открывает настоящие Main/Reports/Edit на синтетическом loopback-сервисе; UI управляет пользователь."""
import argparse
from datetime import datetime, timedelta, timezone
import json
import os
import urllib.request
import uuid
from build import build
from runner import run, stop
from settings import BuildError, load
from smoke import mock
from staging import test_copy


def seed(directory):
    """Создаёт только две вымышленные заявки mock; не соединяется с PHP/университетом и не отправляет почту."""
    settings = json.loads((directory / 'peopleproject-onec.json').read_text())
    base = f"http://127.0.0.1:{settings['port']}" + settings['basePath']
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
    start = datetime.now(timezone.utc) + timedelta(days=1)
    for index, title in enumerate(['[ТЕСТ] Подготовка книжной ярмарки', '[ТЕСТ] Помощь в компьютерном классе']):
        packet = {'schemaVersion': 1, 'instructorExternalId': settings['syntheticInstructorExternalId'],
                  'instructorName': settings['syntheticInstructorName'], 'externalId': 'preview-' + str(index),
                  'request': {'title': title, 'description': 'Вымышленные данные локальной проверки интерфейса.',
                              'type': 'event' if index == 0 else 'help', 'location': 'Тестовая аудитория',
                              'startsAt': start.isoformat(), 'endsAt': (start + timedelta(hours=2)).isoformat(),
                              'audience': 'selected', 'groupExternalIds': ['fixture-group-1'], 'limit': 2}}
        request = urllib.request.Request(base + '/requests', json.dumps(packet).encode(),
            {'Authorization': 'Bearer ' + settings['token'], 'Idempotency-Key': str(uuid.uuid4()), 'Content-Type': 'application/json'})
        with opener.open(request, timeout=5) as response:
            if response.status != 201:
                raise BuildError('Не удалось подготовить синтетические заявки интерфейса.')


def preview(config):
    """Собирает приватную EPF с неизменными формами; секрет остаётся в JSON, пользователь подтверждает открытие."""
    if os.name != 'nt' and not os.environ.get('DISPLAY'):
        raise BuildError('Нужен пользовательский DISPLAY; обход предупреждений/автоматизация ввода не используются.')
    process, directory = mock(config)
    try:
        seed(directory)
        staged = test_copy(config, directory / 'peopleproject-onec.json')
        compiled = build(staged)
        evidence = {'variant': 'private-service-path-only', 'artifactSha256': compiled['sha256'],
                    'nativeXmlImport': True, 'nativeRoundtrip': True, 'managedFormOpenedByUser': False,
                    'stageSource': str(staged['source']), 'fixtureDirectory': str(directory)}
        (config['privateDirectory'] / 'preview-last.json').write_text(json.dumps(evidence, ensure_ascii=False, indent=2) + '\n')
        staged.update(headless=False, timeoutSeconds=900)
        print('Открывается настоящая форма обработки. Подтвердите её вручную; после проверки закройте клиент 1С.', flush=True)
        run(staged, 'preview', ['ENTERPRISE', '/F', staged['filebase'], '/RunModeManagedApplication',
            '/Execute', staged['output'], '/DisableStartupMessages'], expect_result=False)
        print(json.dumps({'closed': True, 'fixtureOnly': True, 'realUniversitySystemsUsed': False,
                          'evidenceDirectory': str(directory)}, ensure_ascii=False), flush=True)
    finally:
        stop(process)


def main():
    """Принимает только собственный build-конфиг; публикуемая EPF и реальная БД не меняются."""
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--config')
    args = parser.parse_args()
    if os.name != 'nt':
        os.umask(0o077)
    try:
        preview(load(args.config))
        return 0
    except (BuildError, OSError, ValueError) as error:
        print(json.dumps({'ok': False, 'message': str(error)}, ensure_ascii=False), flush=True)
        return 1


if __name__ == '__main__':
    raise SystemExit(main())
