#!/usr/bin/env bash
# ==============================================================================
# LiteControl CLI Command: `lc-cli ftp`
# Subcommands:
#   disconnect <username>   Terminate active Pure-FTPd sessions for an FTP account
# ==============================================================================

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=../lib/common.sh
source "${SCRIPT_DIR}/../lib/common.sh"

emit_error() {
    local msg="$1"
    if [[ "${LC_JSON_OUTPUT:-0}" == "1" ]]; then
        json_response "error" "${msg}"
    else
        log_error "${msg}"
    fi
    exit 1
}

emit_success() {
    local msg="$1"
    local data_json="${2:-null}"
    if [[ "${LC_JSON_OUTPUT:-0}" == "1" ]]; then
        json_response "success" "${msg}" "${data_json}"
    else
        log_ok "${msg}"
    fi
}

validate_ftp_username() {
    local username="$1"
    if ! [[ "${username}" =~ ^[a-z0-9][a-z0-9._-]{0,63}$ ]]; then
        emit_error "Invalid FTP username '${username}'."
    fi
}

cmd_ftp_disconnect() {
    local username="${1:-}"
    validate_ftp_username "${username}"

    if [[ "${LC_TEST_MODE:-0}" == "1" ]]; then
        local data_json
        data_json=$(printf '{"username":"%s","disconnected":0,"mode":"test"}' "$(json_escape "${username}")")
        emit_success "FTP disconnect completed in test mode for '${username}'." "${data_json}"
        return 0
    fi

    if ! command -v pure-ftpwho >/dev/null 2>&1; then
        local data_json
        data_json=$(printf '{"username":"%s","disconnected":0,"note":"pure-ftpd not installed"}' "$(json_escape "${username}")")
        emit_success "Pure-FTPd is not installed; no active sessions to disconnect for '${username}'." "${data_json}"
        return 0
    fi

    local disconnected=0
    local line pid acct comm
    while IFS='|' read -r pid acct _; do
        pid="$(printf '%s' "${pid}" | tr -d '[:space:]')"
        acct="$(printf '%s' "${acct}" | tr -d '[:space:]')"
        [[ "${acct}" == "${username}" ]] || continue
        [[ "${pid}" =~ ^[1-9][0-9]*$ ]] || continue

        # Verify target PID is actually a pure-ftpd worker before signaling.
        if [[ -r "/proc/${pid}/comm" ]]; then
            comm="$(tr -d '\r\n' < "/proc/${pid}/comm" 2>/dev/null || true)"
            [[ "${comm}" == pure-ftpd* ]] || continue
        else
            continue
        fi

        if kill -TERM "${pid}" 2>/dev/null; then
            disconnected=$((disconnected + 1))
        fi
    done < <(pure-ftpwho -n -s 2>/dev/null || true)

    local data_json
    data_json=$(printf '{"username":"%s","disconnected":%d}' "$(json_escape "${username}")" "${disconnected}")
    emit_success "Disconnected ${disconnected} active FTP session(s) for '${username}'." "${data_json}"
}

SUBCOMMAND="${1:-}"
shift || true

case "${SUBCOMMAND}" in
    disconnect)
        cmd_ftp_disconnect "${1:-}"
        ;;
    *)
        emit_error "Usage: lc-cli ftp <disconnect> <username>"
        ;;
esac
