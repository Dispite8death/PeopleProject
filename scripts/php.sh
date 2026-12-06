#!/usr/bin/env bash
# Запускает PHP 8.5 для локального профиля sdo. Данные и системные пакеты не меняет.
# POKEMON_PHP_BIN позволяет явно выбрать другую установленную PHP 8.5.
# Локальная сборка из .local/runtime-php85 имеет приоритет перед системным PHP.
set -euo pipefail
project_root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
prepared="$project_root/.local/runtime-php85/install/bin/php"
php_binary="${POKEMON_PHP_BIN:-}"
if [[ -z "$php_binary" && -x "$prepared" ]]; then
    php_binary="$prepared"
fi
if [[ -z "$php_binary" ]]; then
    php_binary="$(command -v php8.5 || command -v php || true)"
fi
if [[ -z "$php_binary" || ! -x "$php_binary" ]]; then
    printf '%s\n' 'PHP 8.5 не найден. Установка и стандартные расширения: docs/sdo/runtime.md.' >&2
    exit 1
fi
if [[ "$php_binary" == "$prepared" ]]; then
    export LD_LIBRARY_PATH="$project_root/.local/runtime-php85/build-deps/usr/lib/x86_64-linux-gnu${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"
fi
if ! "$php_binary" -n -r 'exit(PHP_VERSION_ID >= 80500 && PHP_VERSION_ID < 80600 ? 0 : 1);'; then
    printf '%s\n' 'Для ветки sdo требуется PHP 8.5.x; автоматического отката на PHP 8.3 нет.' >&2
    exit 1
fi
mkdir -p -m 0700 "$project_root/.local/sessions"
# У локальной сборки расширения встроены; системной PHP нужны её штатные ini.
ini_options=()
if [[ "$php_binary" == "$prepared" ]]; then
    export LD_LIBRARY_PATH="$project_root/.local/runtime-php85/build-deps/usr/lib/x86_64-linux-gnu${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"
    ini_options=(-n)
fi
exec "$php_binary" "${ini_options[@]}" -d "session.save_path=$project_root/.local/sessions" "$@"
