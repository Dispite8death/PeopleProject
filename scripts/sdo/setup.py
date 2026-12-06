#!/usr/bin/env python3
"""Готовит отдельную локальную SDO-БД и одного администратора без рассылки.

Повторный запуск применяет новые миграции, но не удаляет данные и не меняет пароли.
Секреты сохраняются только в .local/sdo с правами 0600; в argv/stdout их нет.
"""
from pathlib import Path
import json
import os
import secrets
import sys

from _runtime import BASE, CONFIG, DATA, PORT, ROOT, ROOT_CLIENT, SOCKET, STATE
from _mariadb import resolve_programs, verify_programs
from _runtime import command, load_state, local_config, php, private_write, sql, start_database, stop_database


APP_USER = 'peopleproject_sdo'
DATABASES = ['peopleproject_sdo', 'peopleproject_sdo_test']
ADMIN_ACCESS = BASE / 'admin-access.json'
TEST_CONFIG = BASE / 'test-config.json'


def layout() -> None:
    """Создаёт только свои закрытые каталоги; выход void, чужие установки не затрагивает."""
    for path in [BASE, DATA, BASE / 'logs', BASE / 'run']:
        if path.is_symlink():
            raise RuntimeError('Каталог SDO не должен быть символической ссылкой.')
        path.mkdir(parents=True, exist_ok=True, mode=0o700)
        os.chmod(path, 0o700)
    verify_programs(resolve_programs(ROOT))


def prepare_state() -> dict:
    """Читает существующий state либо генерирует root/app-пароли один раз; возвращает manifest."""
    if STATE.exists():
        return load_state()
    if any(DATA.iterdir()):
        raise RuntimeError('Datadir не пуст, но manifest отсутствует; инициализация отменена без удаления данных.')
    state = {'version': 1, 'port': PORT, 'socket': SOCKET, 'datadir': str(DATA), 'rootPassword': secrets.token_hex(32), 'appPassword': secrets.token_hex(32), 'provisioned': False}
    private_write(STATE, json.dumps(state, indent=2) + '\n')
    return state


def initialize(state: dict) -> None:
    """Создаёт системные таблицы только в пустом своём datadir; повтор не переинициализирует его."""
    if (DATA / 'mysql').is_dir():
        return
    if any(DATA.iterdir()):
        raise RuntimeError('Частично заполненный datadir не очищается автоматически; проверьте закрытый журнал.')
    programs = resolve_programs(ROOT)
    aliases = []
    for suffix, target in [('runtime', programs.prefix), ('files', BASE)]:
        alias = Path('/tmp/peopleproject-sdo-' + suffix + '-' + Path(SOCKET).stem.rsplit('-', 1)[-1])
        if alias.exists() or alias.is_symlink():
            if not alias.is_symlink() or alias.resolve() != target.resolve():
                raise RuntimeError('Временный путь инициализации занят чужим файлом.')
        else:
            alias.symlink_to(target)
        aliases.append(alias)
    args = [str(aliases[0] / programs.installer.relative_to(programs.prefix)), '--no-defaults', '--basedir=' + str(aliases[0]), '--datadir=' + str(aliases[1] / 'data'), '--auth-root-authentication-method=normal', '--skip-test-db']
    command(args, timeout=90)


def root_options(state: dict) -> None:
    """Пишет root-client.cnf: пароль читается клиентом из файла, не из командной строки."""
    text = '# Только локальный root этой изолированной БД. Не публиковать.\n[client]\nuser=root\nprotocol=socket\nsocket=' + SOCKET + '\npassword=' + state['rootPassword'] + '\n'
    private_write(ROOT_CLIENT, text)


def literal(value: str) -> str:
    """Возвращает безопасный SQL-литерал для своих случайных значений и имён root-host."""
    return "'" + value.replace('\\', '\\\\').replace("'", "''") + "'"


def provision(state: dict) -> None:
    """Создаёт две свои БД и app-права только на них; bootstrap работает без TCP."""
    if state['provisioned']:
        return
    started = False
    try:
        started = start_database(bootstrap=True)
        authenticated = sql('SELECT 1;', check=False).returncode == 0
        root_query = lambda query: sql(query, bootstrap=not authenticated)
        accounts = root_query("SELECT User,Host FROM mysql.user WHERE User='root' OR User='';").stdout.splitlines()
        statements = [f'CREATE DATABASE IF NOT EXISTS `{name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;' for name in DATABASES]
        statements += [f"CREATE USER IF NOT EXISTS '{APP_USER}'@'127.0.0.1' IDENTIFIED BY {literal(state['appPassword'])};"]
        statements += [f"GRANT ALL PRIVILEGES ON `{name}`.* TO '{APP_USER}'@'127.0.0.1';" for name in DATABASES]
        for record in accounts:
            user, host = record.split('\t')
            account = literal(user) + '@' + literal(host)
            statements.append('ALTER USER ' + account + ' IDENTIFIED BY ' + literal(state['rootPassword']) + ';' if user == 'root' and host == 'localhost' else 'DROP USER IF EXISTS ' + account + ';')
        root_query('\n'.join(statements))
        state['provisioned'] = True
        private_write(STATE, json.dumps(state, indent=2) + '\n')
    finally:
        if started:
            stop_database()


def write_config(state: dict) -> None:
    """Копирует PHP-пример с комментариями при первом запуске; существующий конфиг не заменяет."""
    if CONFIG.exists():
        return
    source = (ROOT / 'config/sdo.example.php').read_text()
    marker = "'password' => getenv('POKEMON_DB_PASSWORD') ?: '',"
    if marker not in source:
        raise RuntimeError('Пример конфига изменился; приватные настройки не подставлены автоматически.')
    source = source.replace(marker, "'password' => '" + state['appPassword'] + "',", 1)
    private_write(CONFIG, source)


def test_configuration() -> None:
    """Создаёт private JSON для legacy-регрессий на peopleproject_sdo_test; исходный SDO-конфиг не меняет."""
    if TEST_CONFIG.exists():
        return
    config = local_config()
    config['database']['name'] = DATABASES[1]
    config['portal']['mode'] = 'legacy'
    config['mail']['enabled'] = False
    config['max']['enabled'] = False
    private_write(TEST_CONFIG, json.dumps(config, ensure_ascii=False, indent=2) + '\n')


def seed_admin() -> dict:
    """Создаёт только одного локального admin; повтор не меняет его пароль, роль и данные."""
    credential = json.loads(ADMIN_ACCESS.read_text()) if ADMIN_ACCESS.exists() else {'email': 'admin@sdo.local', 'password': secrets.token_urlsafe(24)}
    code = '''require 'app/database.php';require 'app/backend/support.php';
$db=database();$input=json_decode(stream_get_contents(STDIN),true,16,JSON_THROW_ON_ERROR);
$existing=row($db,'SELECT id FROM users WHERE email=?',[$input['email']]);
if($existing){echo json_encode(['created'=>false]);exit;}
$db->beginTransaction();row($db,'SELECT id FROM command_mutex WHERE id=1 FOR UPDATE');
$id=new_id();execute_sql($db,'INSERT INTO users(id,name,email,password_hash,active)VALUES(?,?,?,?,1)',[$id,'Локальный администратор SDO',$input['email'],password_hash($input['password'],PASSWORD_DEFAULT)]);
execute_sql($db,'INSERT INTO user_roles(user_id,role)VALUES(?,?)',[$id,'admin']);$db->commit();echo json_encode(['created'=>true]);'''
    result = json.loads(php(['-r', code], input_text=json.dumps(credential)).stdout)
    if result['created']:
        private_write(ADMIN_ACCESS, json.dumps(credential, indent=2) + '\n')
    elif not ADMIN_ACCESS.exists():
        raise RuntimeError('Локальный admin уже существует, но файл доступа отсутствует. Пароль не сбрасывался.')
    return result


def main() -> None:
    """Готовит runtime/config/миграции/admin и оставляет свою БД запущенной; ошибки не раскрывают секреты."""
    layout()
    state = prepare_state()
    initialize(state)
    root_options(state)
    provision(state)
    start_database()
    write_config(state)
    local_config()
    test_configuration()
    php(['scripts/migrate.php'])
    php(['scripts/migrate.php'], config=TEST_CONFIG)
    admin = seed_admin()
    print('SDO готово: MariaDB 127.0.0.1:13327; HTTP запускается отдельно на 18085.')
    print('Конфиг: .local/sdo/config.php; тесты: .local/sdo/test-config.json')
    print('Локальный admin: .local/sdo/admin-access.json (0600). Пароль в вывод не помещён.')
    print('Повторный запуск сохранил пароль.' if not admin['created'] else 'Создан один admin; реальные студенты и демонстрационные группы не импортировались.')


if __name__ == '__main__':
    try:
        main()
    except (RuntimeError, OSError, ValueError) as error:
        print(str(error), file=sys.stderr)
        raise SystemExit(1)
