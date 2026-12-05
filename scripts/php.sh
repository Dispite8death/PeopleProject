#!/usr/bin/env bash
set -euo pipefail
project_root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
runtime="$project_root/.local/runtime/linux/usr"
if [[ -x "$runtime/bin/php8.3" ]]; then
  export LD_LIBRARY_PATH="$runtime/lib/x86_64-linux-gnu${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"
  exec "$runtime/bin/php8.3" -n \
    -d "extension_dir=$runtime/lib/php/20230831" \
    -d extension=mysqlnd -d extension=pdo -d extension=pdo_mysql -d extension=mbstring -d extension=ctype \
    -d "session.save_path=$project_root/.local/sessions" "$@"
fi
exec php "$@"
