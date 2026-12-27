#!/usr/bin/env bash
set -euo pipefail

if [[ "$(id -u)" -eq 0 ]]; then
    LC_PANEL_DIR="/usr/local/litecontrol/panel"
else
    LC_PANEL_DIR="${LC_PANEL_DIR:-/usr/local/litecontrol/panel}"
fi

if [[ -L "${LC_PANEL_DIR}" || ! -d "${LC_PANEL_DIR}" || -L "${LC_PANEL_DIR}/artisan" || ! -f "${LC_PANEL_DIR}/artisan" ]]; then
    echo "Invalid or symlinked LiteControl panel path: ${LC_PANEL_DIR}" >&2
    exit 1
fi

PANEL_PHP_BIN=""
for candidate in /usr/bin/php8.6 /usr/bin/php8.5 /usr/bin/php8.4 /usr/bin/php8.3 /usr/bin/php8.2 /usr/bin/php; do
    if [[ -x "${candidate}" ]]; then
        PANEL_PHP_BIN="${candidate}"
        break
    fi
done

if [[ -z "${PANEL_PHP_BIN}" ]]; then
    echo "Pinned panel PHP binary not found under /usr/bin." >&2
    exit 1
fi

if [[ "$(id -u)" -eq 0 ]]; then
    exec runuser -u litecontrol -- "${PANEL_PHP_BIN}" "${LC_PANEL_DIR}/artisan" imunify:integration-data panel_info
fi

exec "${PANEL_PHP_BIN}" "${LC_PANEL_DIR}/artisan" imunify:integration-data panel_info
