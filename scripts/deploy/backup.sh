#!/bin/bash
# Root's MariaDB socket authentication; no database password in argv or output.
set -euo pipefail
umask 0077

if [[ ${EUID} -ne 0 ]]; then
    printf '%s\n' 'Run the PeopleProject backup as root.' >&2
    exit 1
fi

backup_dir=/var/backups/peopleproject
if [[ -L "$backup_dir" ]]; then
    printf '%s\n' 'Backup directory must not be a symbolic link.' >&2
    exit 1
fi
/usr/bin/install -d -o root -g root -m 0700 "$backup_dir"

stamp=$(/usr/bin/date -u +%Y%m%dT%H%M%SZ)
temporary=$(/usr/bin/mktemp "$backup_dir/.backup-UTC-${stamp}-XXXXXXXX.sql.gz.tmp")
diagnostic="$backup_dir/last-error.log"

cleanup() {
    if [[ -n "${temporary:-}" && -f "$temporary" ]]; then
        /usr/bin/rm -- "$temporary"
    fi
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# pipefail prevents a successful gzip from concealing a failed database dump.
if ! {
    /usr/bin/mariadb-dump --no-defaults --user=root --protocol=socket \
        --socket=/run/mysqld/mysqld.sock --default-character-set=utf8mb4 \
        --single-transaction --skip-lock-tables --databases peopleproject \
        | /usr/bin/gzip -c > "$temporary"
} 2> "$diagnostic"; then
    printf '%s\n' 'PeopleProject backup failed. See the protected last-error.log; no completed archive was published.' >&2
    exit 1
fi

if ! /usr/bin/gzip -t "$temporary" 2>> "$diagnostic"; then
    printf '%s\n' 'PeopleProject backup archive validation failed. No completed archive was published.' >&2
    exit 1
fi
/usr/bin/chmod 0600 "$temporary"

name=${temporary##*/}
archive="$backup_dir/${name#.}"
archive=${archive%.tmp}
# Both paths are on the same filesystem. Refuse to replace another archive.
/usr/bin/mv -T --no-clobber -- "$temporary" "$archive"
if [[ -e "$temporary" ]]; then
    printf '%s\n' 'PeopleProject backup archive name collision; existing archive preserved.' >&2
    exit 1
fi
temporary=''

# Only completed archives produced by this script, in this one directory.
# find rounds down complete days: +13 means at least 14 full days old.
/usr/bin/find "$backup_dir" -maxdepth 1 -type f \
    -name 'backup-UTC-????????T??????Z-????????.sql.gz' -mtime +13 -delete

printf 'PeopleProject backup complete: %s\n' "$archive"
