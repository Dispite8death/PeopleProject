#!/usr/bin/env python3
"""Restore one production archive into a fresh, socket-only MariaDB instance.

Run on the deployment host as root, after reviewing this script and its archive.
Production is queried with SELECT only; its datadir/service/config are untouched.
No SQL dump, email, password hash, MAX identifier or database credential is printed.
"""
import argparse
import gzip
import hashlib
import json
import os
from pathlib import Path
import pwd
import re
import secrets
import shutil
import signal
import stat
import subprocess
import sys
import time


PRODUCTION_SOCKET = Path('/run/mysqld/mysqld.sock')
DATABASE = 'peopleproject'
TABLES = [
    'users', 'study_groups', 'requests', 'max_links', 'user_roles',
    'group_memberships', 'group_approvals', 'invitations', 'feedback',
    'notification_preferences', 'schema_migrations',
]
EXPECTED = {'users': 4, 'study_groups': 1, 'requests': 2, 'max_links': 1, 'schema_migrations': 9}


def require(condition, label):
    if not condition:
        raise RuntimeError(label)


def identifier(name):
    require(re.fullmatch(r'[A-Za-z0-9_]+', name) is not None, 'UNEXPECTED_SQL_IDENTIFIER')
    return '`' + name + '`'


def query(socket, sql, database=DATABASE):
    # --no-defaults prevents loading the production option files or credentials.
    result = subprocess.run([
        shutil.which('mariadb'), '--no-defaults', '--protocol=socket',
        '--socket=' + str(socket), '--user=root', '--batch', '--raw',
        '--skip-column-names', '--default-character-set=utf8mb4',
        '--database=' + database, '--execute=' + sql,
    ], capture_output=True, text=True, timeout=20)
    require(result.returncode == 0, 'READ_ONLY_SQL_QUERY_FAILED')
    return [line.split('\t') for line in result.stdout.splitlines()]


def snapshot(socket):
    sql = ['SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', 'SET TRANSACTION READ ONLY', 'START TRANSACTION WITH CONSISTENT SNAPSHOT']
    sql += ["SELECT 'COUNT', '" + table + "', COUNT(*) FROM " + identifier(table) for table in TABLES]
    sql += [
        "SELECT 'MIGRATION', version, checksum FROM schema_migrations ORDER BY version",
        "SELECT 'FK', TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME, ORDINAL_POSITION FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA = 'peopleproject' AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION",
        "SELECT 'NON_SYNTHETIC_EMAILS', COUNT(*) FROM users WHERE email NOT LIKE '%@example.test'",
        'COMMIT',
    ]
    records = query(socket, ';\n'.join(sql) + ';')
    return {
        'counts': {record[1]: int(record[2]) for record in records if record[0] == 'COUNT'},
        'migrations': {record[1]: record[2] for record in records if record[0] == 'MIGRATION'},
        'foreignKeys': [record[1:] for record in records if record[0] == 'FK'],
        'nonSyntheticEmails': next(int(record[1]) for record in records if record[0] == 'NON_SYNTHETIC_EMAILS'),
    }


def verify_foreign_links(socket, definitions):
    constraints = {}
    for table, constraint, column, parent, parent_column, _position in definitions:
        constraints.setdefault((table, constraint, parent), []).append((column, parent_column))
    for (table, _constraint, parent), columns in constraints.items():
        not_null = ' AND '.join('c.' + identifier(column) + ' IS NOT NULL' for column, _ in columns)
        matches = ' AND '.join('p.' + identifier(reference) + ' = c.' + identifier(column) for column, reference in columns)
        sql = 'SELECT COUNT(*) FROM ' + identifier(table) + ' c WHERE ' + not_null + ' AND NOT EXISTS (SELECT 1 FROM ' + identifier(parent) + ' p WHERE ' + matches + ')'
        require(query(socket, sql)[0][0] == '0', 'RESTORED_FOREIGN_KEY_ORPHAN')
    return len(constraints)


def own_identity(socket, datadir, pidfile, process):
    require(process.poll() is None, 'ISOLATED_SERVER_EXITED')
    require(pidfile.is_file() and int(pidfile.read_text().strip()) == process.pid, 'ISOLATED_PID_MISMATCH')
    record = query(socket, 'SELECT @@datadir, @@socket, @@pid_file, @@skip_networking', database='mysql')[0]
    require(Path(record[0]).resolve() == datadir.resolve(), 'ISOLATED_DATADIR_MISMATCH')
    require(Path(record[1]) == socket and Path(record[2]) == pidfile, 'ISOLATED_SOCKET_OR_PIDFILE_MISMATCH')
    require(record[3] == '1', 'ISOLATED_SERVER_NETWORKING_NOT_DISABLED')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--backup', required=True, help='Completed /var/backups/peopleproject/*.sql.gz archive')
    parser.add_argument('--migrations-dir', default='/srv/peopleproject/app/database/migrations')
    parser.add_argument('--run-isolated-restore', action='store_true', help='Required explicit opt-in; creates and removes its own disposable instance')
    args = parser.parse_args()
    require(args.run_isolated_restore, 'EXPLICIT_RESTORE_TEST_OPT_IN_REQUIRED')
    require(os.geteuid() == 0, 'RESTORE_TEST_REQUIRES_ROOT')
    for binary in ['mariadb', 'mariadbd', 'mariadb-admin', 'mariadb-install-db']:
        require(shutil.which(binary) is not None, 'MISSING_REQUIRED_MARIADB_BINARY')
    archive = Path(args.backup)
    require(archive.is_absolute() and not archive.is_symlink() and archive.is_file(), 'BACKUP_MUST_BE_AN_ABSOLUTE_REGULAR_FILE')
    require(archive.resolve().parent == Path('/var/backups/peopleproject'), 'BACKUP_OUTSIDE_PROJECT_BACKUP_DIRECTORY')
    require(re.fullmatch(r'backup-UTC-\d{8}T\d{6}Z-[A-Za-z0-9]{8}\.sql\.gz', archive.name) is not None, 'UNEXPECTED_BACKUP_FILENAME')
    archive_stat = archive.stat()
    require(archive_stat.st_uid == 0 and stat.S_IMODE(archive_stat.st_mode) & 0o022 == 0, 'BACKUP_OWNERSHIP_OR_MODE_UNSAFE')
    require(PRODUCTION_SOCKET.is_socket(), 'PRODUCTION_SOCKET_NOT_FOUND')
    require(Path('/run/mysqld').is_dir() and not Path('/run/mysqld').is_symlink(), 'MYSQL_RUNTIME_DIRECTORY_UNSAFE')
    migration_files = sorted(Path(args.migrations_dir).glob('*.sql'))
    expected_migrations = {path.name: hashlib.sha256(path.read_bytes()).hexdigest() for path in migration_files}
    require(len(expected_migrations) == 9, 'EXPECTED_NINE_DEPLOYED_MIGRATIONS')

    os.umask(0o077)
    started = time.monotonic()
    production = snapshot(PRODUCTION_SOCKET)
    require(all(production['counts'][table] == count for table, count in EXPECTED.items()), 'PRODUCTION_COUNTS_DIFFER_FROM_APPROVED_SNAPSHOT')
    require(production['nonSyntheticEmails'] == 0, 'PRODUCTION_HAS_NON_SYNTHETIC_ADDRESSES_ABORT_TEST')
    require(production['migrations'] == expected_migrations, 'PRODUCTION_MIGRATION_CHECKSUM_MISMATCH')
    token = secrets.token_hex(12)
    datadir = Path('/var/lib/peopleproject-restore-test-' + token)
    socket = Path('/run/mysqld/peopleproject-restore-' + token + '.sock')
    pidfile = datadir / 'restore.pid'
    require(datadir != Path('/var/lib/mysql') and socket != PRODUCTION_SOCKET, 'ISOLATION_PATH_COLLISION')
    require(not datadir.exists() and not socket.exists(), 'ISOLATION_PATH_ALREADY_EXISTS')
    process = None
    launcher = None
    created = False
    report = {'success': False, 'archive': archive.name, 'archiveSha256': hashlib.sha256(archive.read_bytes()).hexdigest(), 'productionReadOnly': True, 'isolatedNetworkingDisabled': True}
    failure = None
    try:
        datadir.mkdir(mode=0o700)
        created = True
        mysql = pwd.getpwnam('mysql')
        os.chown(datadir, mysql.pw_uid, mysql.pw_gid)
        initializer = subprocess.Popen([
            shutil.which('mariadb-install-db'), '--no-defaults', '--datadir=' + str(datadir),
            '--user=mysql', '--auth-root-authentication-method=socket', '--skip-test-db',
        ], stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, start_new_session=True)
        try:
            initializer.communicate(timeout=90)
        except BaseException:
            # The installer starts a bootstrap server. Its private process group
            # must also stop before cleanup; never use killall/systemctl here.
            if initializer.poll() is None:
                os.killpg(initializer.pid, signal.SIGTERM)
                try:
                    initializer.communicate(timeout=10)
                except subprocess.TimeoutExpired:
                    os.killpg(initializer.pid, signal.SIGKILL)
                    initializer.communicate(timeout=10)
            raise
        require(initializer.returncode == 0, 'ISOLATED_DATABASE_INITIALIZATION_FAILED')
        temporary = datadir / 'tmp'
        temporary.mkdir(mode=0o700)
        os.chown(temporary, mysql.pw_uid, mysql.pw_gid)
        launcher = (datadir / 'launcher.log').open('xb')
        process = subprocess.Popen([
            shutil.which('mariadbd'), '--no-defaults', '--user=mysql', '--datadir=' + str(datadir),
            '--socket=' + str(socket), '--pid-file=' + str(pidfile), '--skip-networking',
            '--skip-log-bin', '--skip-name-resolve', '--event-scheduler=OFF', '--local-infile=0',
            '--innodb-buffer-pool-size=64M', '--innodb-log-file-size=16M',
            '--key-buffer-size=8M', '--aria-pagecache-buffer-size=8M', '--max-connections=8',
            '--thread-cache-size=0', '--performance-schema=OFF', '--max-allowed-packet=64M',
            '--tmpdir=' + str(temporary), '--secure-file-priv=' + str(temporary),
            '--log-error=' + str(datadir / 'server.err'),
        ], stdin=subprocess.DEVNULL, stdout=launcher, stderr=subprocess.STDOUT, start_new_session=True)
        for _ in range(200):
            require(process.poll() is None, 'ISOLATED_DATABASE_STARTUP_FAILED')
            if socket.is_socket() and pidfile.is_file():
                try:
                    own_identity(socket, datadir, pidfile, process)
                    break
                except (RuntimeError, subprocess.TimeoutExpired):
                    pass
            time.sleep(0.1)
        else:
            raise RuntimeError('ISOLATED_DATABASE_READINESS_TIMEOUT')

        # Decompression validates gzip CRC. This private, bounded file is removed
        # with this instance and is never passed to the production socket.
        sql_file = datadir / 'input.sql'
        size = 0
        with gzip.open(archive, 'rb') as source, sql_file.open('xb') as target:
            while block := source.read(1024 * 1024):
                size += len(block)
                require(size <= 128 * 1024 * 1024, 'BACKUP_EXCEEDS_APPROVED_RESTORE_TEST_LIMIT')
                target.write(block)
        own_identity(socket, datadir, pidfile, process)
        with sql_file.open('rb') as source, (datadir / 'import-errors.log').open('xb') as diagnostic:
            imported = subprocess.run([
                shutil.which('mariadb'), '--no-defaults', '--protocol=socket', '--socket=' + str(socket),
                '--user=root', '--default-character-set=utf8mb4', '--binary-mode', '--local-infile=0',
            ], stdin=source, stdout=subprocess.DEVNULL, stderr=diagnostic, timeout=120)
        require(imported.returncode == 0, 'ISOLATED_ARCHIVE_IMPORT_FAILED')
        restored = snapshot(socket)
        require(restored['counts'] == production['counts'], 'RESTORED_ENTITY_COUNTS_DIFFER')
        require(restored['migrations'] == production['migrations'], 'RESTORED_MIGRATION_CHECKSUMS_DIFFER')
        require(restored['foreignKeys'] == production['foreignKeys'], 'RESTORED_FOREIGN_KEY_DEFINITIONS_DIFFER')
        require(restored['nonSyntheticEmails'] == 0, 'RESTORED_ADDRESS_CLASSIFICATION_DIFFERS')
        foreign_count = verify_foreign_links(socket, restored['foreignKeys'])
        own_identity(socket, datadir, pidfile, process)
        unchanged = snapshot(PRODUCTION_SOCKET)
        require(unchanged == production, 'PRODUCTION_CHANGED_DURING_RESTORE_TEST')
        report.update(success=True, restoredCounts=restored['counts'], migrationChecksumsMatched=len(restored['migrations']), foreignConstraintsChecked=foreign_count, orphanRows=0, productionSnapshotUnchanged=True, uncompressedBytes=size)
    except BaseException as error:
        failure = error
        report['error'] = str(error) if isinstance(error, RuntimeError) else type(error).__name__
    finally:
        # Never signal a PID read from a file. Popen owns the one process created
        # here; its unique socket/datadir/PID are checked before graceful shutdown.
        if process is not None and process.poll() is None:
            try:
                own_identity(socket, datadir, pidfile, process)
                subprocess.run([shutil.which('mariadb-admin'), '--no-defaults', '--protocol=socket', '--socket=' + str(socket), '--user=root', 'shutdown'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=20)
                process.wait(timeout=20)
            except (RuntimeError, subprocess.TimeoutExpired, OSError):
                process.terminate()
                try:
                    process.wait(timeout=15)
                except subprocess.TimeoutExpired:
                    process.kill()
                    process.wait(timeout=10)
        stopped = process is None or process.poll() is not None
        if launcher is not None:
            launcher.close()
        if created and stopped:
            require(datadir.parent == Path('/var/lib') and datadir.name == 'peopleproject-restore-test-' + token and not datadir.is_symlink(), 'REFUSING_UNSAFE_CLEANUP_PATH')
            shutil.rmtree(datadir)
            if socket.exists() and socket.is_socket():
                socket.unlink()
        report['isolatedProcessStopped'] = stopped
        report['isolatedFilesRemoved'] = not datadir.exists() and not socket.exists()
        report['elapsedSeconds'] = round(time.monotonic() - started, 2)
    print(json.dumps(report, sort_keys=True))
    return 1 if failure is not None or not report['isolatedFilesRemoved'] else 0


if __name__ == '__main__':
    def interrupted(signum, _frame):
        raise SystemExit(128 + signum)
    for signum in [signal.SIGINT, signal.SIGTERM, signal.SIGHUP]:
        signal.signal(signum, interrupted)
    try:
        raise SystemExit(main())
    except (RuntimeError, OSError, ValueError, subprocess.TimeoutExpired) as error:
        # SQL stderr is deliberately withheld because it may include an INSERT.
        print(json.dumps({'success': False, 'error': str(error) if isinstance(error, RuntimeError) else type(error).__name__}))
        raise SystemExit(1)
