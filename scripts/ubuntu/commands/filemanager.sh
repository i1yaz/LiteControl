#!/usr/bin/env bash
# LiteControl CLI - File Manager operations (confined dir_fd + privilege-dropped)
# Copyright (c) 2026 LiteControl

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=../lib/common.sh
source "${SCRIPT_DIR}/../lib/common.sh"

HELPER_PY="${SCRIPT_DIR}/../lib/filemanager_helper.py"

emit_error() {
    local msg="$1"
    if [[ "${LC_JSON_OUTPUT:-0}" == "1" ]]; then
        json_response "error" "${msg}"
    else
        log_error "${msg}"
    fi
    exit 1
}

cmd_filemanager_main() {
    local sub="${1:-}"
    if [[ -z "${sub}" ]]; then
        emit_error "Usage: lc-cli filemanager <list|read|write|create|delete|chmod|mkdir|upload> <base_dir> [args...]"
    fi

    if [[ ! -f "${HELPER_PY}" ]]; then
        emit_error "File manager helper not found."
    fi

    local output=""
    local rc=0
    output=$(python3 "${HELPER_PY}" "$@" 2>&1) || rc=$?

    if [[ "${LC_JSON_OUTPUT:-0}" == "1" ]]; then
        if [[ -n "${output}" && "${output}" == \{* ]]; then
            printf '%s\n' "${output}"
        else
            json_response "error" "${output:-File manager operation failed.}"
        fi
        exit "${rc}"
    fi

    if [[ "${rc}" -ne 0 ]]; then
        local err_msg
        err_msg=$(python3 -c 'import json,sys
try:
    print(json.loads(sys.argv[1]).get("message", sys.argv[1]))
except Exception:
    print(sys.argv[1])' "${output}" 2>/dev/null || printf '%s' "${output}")
        log_error "${err_msg:-File manager operation failed.}"
        exit "${rc}"
    fi

    local ok_msg
    ok_msg=$(python3 -c 'import json,sys
try:
    print(json.loads(sys.argv[1]).get("message", "OK"))
except Exception:
    print("OK")' "${output}" 2>/dev/null || printf 'OK')
    log_ok "${ok_msg}"
}

cmd_filemanager_main "$@"
