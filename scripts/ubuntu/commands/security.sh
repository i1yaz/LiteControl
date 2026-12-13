#!/usr/bin/env bash
# ==============================================================================
# LiteControl CLI Command: `lc-cli security`
# Subcommands:
#   ufw-status
#   ufw-allow <port> [proto] [source_ip]
#   ufw-deny <port> [proto] [source_ip]
#   ufw-delete <rule_num_or_spec>
#   panel-port <new_port>
#   ssh-port <new_port>
# ==============================================================================

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=../lib/common.sh
source "${SCRIPT_DIR}/../lib/common.sh"

UFW_MOCK_RULES="${LC_CONF_DIR}/mock_ufw_rules.conf"
SSHD_CONFIG_FILE="${SSHD_CONFIG_FILE:-/etc/ssh/sshd_config}"
UFW_BIN="${UFW_BIN:-ufw}"
SS_BIN="${SS_BIN:-ss}"
SSHD_BIN="${SSHD_BIN:-sshd}"
SYSTEMCTL_BIN="${SYSTEMCTL_BIN:-systemctl}"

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

validate_port() {
    local p="$1"
    local min="${2:-1}"
    local max="${3:-65535}"
    if ! [[ "${p}" =~ ^[0-9]+$ ]] || [[ "${p}" -lt "${min}" ]] || [[ "${p}" -gt "${max}" ]]; then
        emit_error "Invalid port '${p}'. Must be between ${min} and ${max}."
    fi
}

validate_protocol() {
    local proto="$1"
    case "${proto}" in
        tcp|udp)
            return 0
            ;;
        *)
            emit_error "Invalid protocol '${proto}'. Allowed protocols: tcp, udp."
            ;;
    esac
}

is_valid_ipv4() {
    local ip="$1"
    local IFS='.'
    local -a octets
    [[ "${ip}" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}$ ]] || return 1
    read -r -a octets <<< "${ip}"
    [[ "${#octets[@]}" -eq 4 ]] || return 1
    local o
    for o in "${octets[@]}"; do
        [[ "${o}" =~ ^(0|[1-9][0-9]*)$ ]] || return 1
        (( 10#${o} >= 0 && 10#${o} <= 255 )) || return 1
    done
    return 0
}

is_valid_ipv6() {
    local ip="$1"
    [[ "${ip}" == *:* ]] || return 1
    [[ "${ip}" =~ ^[0-9a-fA-F:]+$ ]] || return 1
    if command -v php >/dev/null 2>&1; then
        php -r 'exit(filter_var($argv[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? 0 : 1);' -- "${ip}" >/dev/null 2>&1
        return $?
    elif command -v python3 >/dev/null 2>&1; then
        python3 -c 'import ipaddress, sys; ipaddress.IPv6Address(sys.argv[1])' "${ip}" >/dev/null 2>&1
        return $?
    fi
    [[ "${ip}" != *:::* ]] || return 1
    local without_dc="${ip/::/}"
    [[ "${without_dc}" != *::* ]] || return 1
    return 0
}

validate_source_ip() {
    local src="$1"
    if [[ -z "${src}" ]] || [[ "${src}" == -* ]] || [[ "${src,,}" == "any" ]] || [[ "${src}" =~ [[:space:][:cntrl:]] ]] || ! [[ "${src}" =~ ^[0-9a-fA-F.:/]+$ ]]; then
        emit_error "Invalid source IP/CIDR '${src}'."
    fi

    if [[ "${src}" == */* ]]; then
        local ip="${src%%/*}"
        local prefix="${src#*/}"
        if [[ "${prefix}" == */* ]] || ! [[ "${prefix}" =~ ^(0|[1-9][0-9]*)$ ]]; then
            emit_error "Invalid source CIDR '${src}'."
        fi
        if is_valid_ipv4 "${ip}"; then
            if (( 10#${prefix} < 0 || 10#${prefix} > 32 )); then
                emit_error "Invalid IPv4 CIDR prefix in '${src}'. Must be between 0 and 32."
            fi
            return 0
        elif is_valid_ipv6 "${ip}"; then
            if (( 10#${prefix} < 0 || 10#${prefix} > 128 )); then
                emit_error "Invalid IPv6 CIDR prefix in '${src}'. Must be between 0 and 128."
            fi
            return 0
        else
            emit_error "Invalid source IP/CIDR '${src}'."
        fi
    else
        if is_valid_ipv4 "${src}" || is_valid_ipv6 "${src}"; then
            return 0
        fi
        emit_error "Invalid source IP '${src}'."
    fi
}

check_port_available() {
    local port="$1"
    local allowed_service="${2:-}"

    if [[ "${LC_TEST_MODE:-0}" == "1" && "${LC_FORCE_PORT_CHECK:-0}" != "1" ]]; then
        return 0
    fi

    if ! command -v "${SS_BIN}" >/dev/null 2>&1 && [[ ! -x "${SS_BIN}" ]]; then
        return 0
    fi

    local listeners
    listeners=$("${SS_BIN}" -tulnp 2>/dev/null || "${SS_BIN}" -tuln 2>/dev/null || true)
    local matching
    matching=$(printf '%s\n' "${listeners}" | grep -E "(:|])${port}([[:space:]]|$)" || true)
    if [[ -n "${matching}" ]]; then
        if [[ -n "${allowed_service}" ]] && ! printf '%s\n' "${matching}" | grep -vq "\"${allowed_service}\""; then
            return 0
        fi
        emit_error "Port ${port} is already in use by another service. Choose an unused port."
    fi
}

is_ufw_active() {
    if [[ "${LC_TEST_MODE:-0}" == "1" && "${LC_FORCE_UFW_CHECK:-0}" != "1" ]]; then
        return 1
    fi
    if ! command -v "${UFW_BIN}" >/dev/null 2>&1 && [[ ! -x "${UFW_BIN}" ]]; then
        return 1
    fi
    "${UFW_BIN}" status 2>/dev/null | grep -q "Status: active"
}

ensure_ufw_port_allowed() {
    local port="$1"
    local comment="$2"

    if ! is_ufw_active; then
        return 0
    fi

    if ! "${UFW_BIN}" allow "${port}/tcp" comment "${comment}" >/dev/null 2>&1; then
        emit_error "Failed to allow port ${port}/tcp in UFW. Aborting port change to prevent lockout."
    fi

    if ! "${UFW_BIN}" status 2>/dev/null | grep -qE "(^|[[:space:]])${port}(/tcp)?[[:space:]]+ALLOW"; then
        emit_error "Could not verify UFW allow rule for port ${port}/tcp. Aborting port change to prevent lockout."
    fi
}

# ------------------------------------------------------------------------------
# UFW Helpers
# ------------------------------------------------------------------------------

cmd_ufw_status() {
    local active=false
    local rules=()

    if [[ "${LC_TEST_MODE:-0}" == "1" ]]; then
        active=true
        if [[ -f "${UFW_MOCK_RULES}" ]]; then
            local idx=1
            while IFS='|' read -r to action from; do
                [[ -n "${to}" ]] || continue
                rules+=("$(printf '{"id":%d,"to":"%s","action":"%s","from":"%s"}' \
                    "${idx}" \
                    "$(json_escape "${to}")" \
                    "$(json_escape "${action}")" \
                    "$(json_escape "${from}")")")
                idx=$((idx + 1))
            done < "${UFW_MOCK_RULES}"
        fi
    else
        local raw
        raw=$(ufw status numbered 2>/dev/null || true)
        if echo "${raw}" | grep -q "Status: active"; then
            active=true
        fi

        # Parse numbered rules: [ 1] 80/tcp ALLOW IN Anywhere
        while IFS= read -r line; do
            if [[ "${line}" =~ ^\[[[:space:]]*([0-9]+)\][[:space:]]+([^[:space:]]+([[:space:]]+\(v6\))?)[[:space:]]+(ALLOW|DENY|REJECT)[[:space:]]+IN[[:space:]]+(.*)$ ]]; then
                local num="${BASH_REMATCH[1]}"
                local to="${BASH_REMATCH[2]}"
                local act="${BASH_REMATCH[4]} IN"
                local from="${BASH_REMATCH[5]}"
                rules+=("$(printf '{"id":%d,"to":"%s","action":"%s","from":"%s"}' \
                    "${num}" \
                    "$(json_escape "${to}")" \
                    "$(json_escape "${act}")" \
                    "$(json_escape "${from}")")")
            fi
        done <<< "${raw}"
    fi

    local rules_json
    local joined=""
    local sep=""
    for r in "${rules[@]}"; do
        joined+="${sep}${r}"
        sep=","
    done
    rules_json="[${joined}]"

    local data_json
    data_json=$(printf '{"active":%s,"rules":%s}' "${active}" "${rules_json}")

    if [[ "${LC_JSON_OUTPUT:-0}" == "1" ]]; then
        json_response "success" "UFW status retrieved." "${data_json}"
    else
        echo "UFW Firewall Status: $(if ${active}; then echo 'active'; else echo 'inactive'; fi)"
        echo "--------------------------------------------------------"
        if [[ "${LC_TEST_MODE:-0}" == "1" && -f "${UFW_MOCK_RULES}" ]]; then
            cat "${UFW_MOCK_RULES}"
        else
            ufw status numbered || true
        fi
    fi
}

cmd_ufw_allow() {
    local port="${1:-}"
    local proto="${2:-tcp}"
    local source_ip="${3:-}"
    local comment="${4:-}"

    [[ -n "${port}" ]] || emit_error "Missing firewall port."
    validate_port "${port}" 1 65535
    validate_protocol "${proto}"
    if [[ -n "${source_ip}" ]]; then
        validate_source_ip "${source_ip}"
    fi

    if [[ "${LC_TEST_MODE:-0}" == "1" ]]; then
        mkdir -p "$(dirname "${UFW_MOCK_RULES}")"
        echo "${port}/${proto}|ALLOW IN|${source_ip:-Anywhere}" >> "${UFW_MOCK_RULES}"
    else
        local comment_args=()
        if [[ -n "${comment}" ]]; then
            comment_args=(comment "${comment}")
        fi
        if [[ -n "${source_ip}" ]]; then
            "${UFW_BIN}" allow from "${source_ip}" to any port "${port}" proto "${proto}" "${comment_args[@]}"
        else
            "${UFW_BIN}" allow "${port}/${proto}" "${comment_args[@]}"
        fi
    fi

    local data_json
    data_json=$(printf '{"port":"%s","proto":"%s","action":"allow","source":"%s"}' \
        "$(json_escape "${port}")" \
        "$(json_escape "${proto}")" \
        "$(json_escape "${source_ip:-Anywhere}")")
    emit_success "Firewall rule added: ALLOW ${port}/${proto}." "${data_json}"
}

cmd_ufw_deny() {
    local port="${1:-}"
    local proto="${2:-tcp}"
    local source_ip="${3:-}"
    local comment="${4:-}"

    [[ -n "${port}" ]] || emit_error "Missing firewall port."
    validate_port "${port}" 1 65535
    validate_protocol "${proto}"
    if [[ -n "${source_ip}" ]]; then
        validate_source_ip "${source_ip}"
    fi

    if [[ "${LC_TEST_MODE:-0}" == "1" ]]; then
        mkdir -p "$(dirname "${UFW_MOCK_RULES}")"
        echo "${port}/${proto}|DENY IN|${source_ip:-Anywhere}" >> "${UFW_MOCK_RULES}"
    else
        local comment_args=()
        if [[ -n "${comment}" ]]; then
            comment_args=(comment "${comment}")
        fi
        if [[ -n "${source_ip}" ]]; then
            "${UFW_BIN}" deny from "${source_ip}" to any port "${port}" proto "${proto}" "${comment_args[@]}"
        else
            "${UFW_BIN}" deny "${port}/${proto}" "${comment_args[@]}"
        fi
    fi

    local data_json
    data_json=$(printf '{"port":"%s","proto":"%s","action":"deny","source":"%s"}' \
        "$(json_escape "${port}")" \
        "$(json_escape "${proto}")" \
        "$(json_escape "${source_ip:-Anywhere}")")
    emit_success "Firewall rule added: DENY ${port}/${proto}." "${data_json}"
}

cmd_ufw_delete() {
    local spec="${1:-}"

    if [[ -z "${spec}" ]] \
        || [[ "${spec}" == -* ]] \
        || [[ "${spec}" == *..* ]] \
        || [[ "${spec}" =~ [[:space:][:cntrl:]] ]] \
        || ! [[ "${spec}" =~ ^[0-9a-zA-Z.:/@]+$ ]]; then
        emit_error "Invalid firewall rule specification."
    fi

    local mode=""
    local del_port=""
    local del_proto=""
    local del_src=""

    if [[ "${spec}" =~ ^[1-9][0-9]*$ ]]; then
        mode="number"
    elif [[ "${spec}" =~ ^([0-9]+)/(tcp|udp)$ ]]; then
        mode="port_proto"
        del_port="${BASH_REMATCH[1]}"
        del_proto="${BASH_REMATCH[2]}"
        validate_port "${del_port}" 1 65535
    elif [[ "${spec}" =~ ^([0-9]+)/(tcp|udp)@(.+)$ ]]; then
        mode="port_proto_src"
        del_port="${BASH_REMATCH[1]}"
        del_proto="${BASH_REMATCH[2]}"
        del_src="${BASH_REMATCH[3]}"
        validate_port "${del_port}" 1 65535
        validate_source_ip "${del_src}"
    else
        emit_error "Invalid firewall rule specification '${spec}'."
    fi

    if [[ "${LC_TEST_MODE:-0}" == "1" ]]; then
        if [[ -f "${UFW_MOCK_RULES}" ]]; then
            local tmp_rules="${UFW_MOCK_RULES}.tmp.$$"
            case "${mode}" in
                number)
                    LC_DEL_LINE="${spec}" awk 'NR != ENVIRON["LC_DEL_LINE"] + 0 { print }' "${UFW_MOCK_RULES}" > "${tmp_rules}"
                    ;;
                port_proto)
                    LC_DEL_KEY="${del_port}/${del_proto}" awk -F'|' '$1 != ENVIRON["LC_DEL_KEY"] { print }' "${UFW_MOCK_RULES}" > "${tmp_rules}"
                    ;;
                port_proto_src)
                    LC_DEL_KEY="${del_port}/${del_proto}" LC_DEL_SRC="${del_src}" awk -F'|' '!($1 == ENVIRON["LC_DEL_KEY"] && $3 == ENVIRON["LC_DEL_SRC"]) { print }' "${UFW_MOCK_RULES}" > "${tmp_rules}"
                    ;;
            esac
            mv -f "${tmp_rules}" "${UFW_MOCK_RULES}"
        fi
    else
        case "${mode}" in
            number)
                echo "y" | "${UFW_BIN}" delete "${spec}"
                ;;
            port_proto)
                "${UFW_BIN}" delete allow "${del_port}/${del_proto}" 2>/dev/null \
                    || "${UFW_BIN}" delete deny "${del_port}/${del_proto}" 2>/dev/null
                ;;
            port_proto_src)
                "${UFW_BIN}" delete allow from "${del_src}" to any port "${del_port}" proto "${del_proto}" 2>/dev/null \
                    || "${UFW_BIN}" delete deny from "${del_src}" to any port "${del_port}" proto "${del_proto}" 2>/dev/null
                ;;
        esac
    fi

    emit_success "Firewall rule '${spec}' deleted successfully." "{\"deleted\":\"$(json_escape "${spec}")\"}"
}

# ------------------------------------------------------------------------------
# Panel Port Change
# ------------------------------------------------------------------------------

cmd_panel_port() {
    local new_port="${1:-}"
    [[ -n "${new_port}" ]] || emit_error "Missing new panel port."
    validate_port "${new_port}" 1024 65535

    local cur_port="${LC_DEFAULT_PORT}"
    if [[ -f "${LC_CONF_DIR}/port" ]]; then
        cur_port=$(tr -d ' \t\r\n' < "${LC_CONF_DIR}/port")
    fi

    if [[ "${cur_port}" == "${new_port}" ]]; then
        emit_success "Panel is already configured on port ${new_port}." "{\"port\":${new_port}}"
        return 0
    fi

    # 1. Verify target port is not already bound by another service
    check_port_available "${new_port}" "nginx"

    # 2. Open and verify new port in UFW BEFORE changing Nginx or removing old rule
    ensure_ufw_port_allowed "${new_port}" "LiteControl Panel"

    # 3. Update Dedicated Panel Nginx configuration
    if [[ -f "${PANEL_NGINX_CONF}" ]]; then
        panel_backup_config
        sed -i -E "s/(listen[[:space:]]+(\[::\]:)?)[0-9]+([[:space:]]+ssl[[:space:]]+http2;)/\1${new_port}\3/g" "${PANEL_NGINX_CONF}"
    fi

    # Update runtime state
    mkdir -p "${LC_CONF_DIR}"
    echo "${new_port}" > "${LC_CONF_DIR}/port"

    # Also update APP_URL in Laravel .env if present
    if [[ -f "${LC_PANEL_DIR}/.env" ]]; then
        sed -i -E "s|^(APP_URL=https?://[^:]+):[0-9]+|\1:${new_port}|" "${LC_PANEL_DIR}/.env"
    fi

    # Update WebAdmin notice if present
    if [[ -f "${LC_CONF_DIR}/webadmin_notice.html" ]]; then
        sed -i -E "s|:[0-9]+/|:${new_port}/|g" "${LC_CONF_DIR}/webadmin_notice.html" 2>/dev/null || true
    fi
    for notice_dir in "${OLS_DIR}/admin/html.open" "${OLS_DIR}/admin/html"; do
        if [[ -f "${notice_dir}/view/service/webAdminNotice.php" ]]; then
            sed -i -E "s|:[0-9]+/|:${new_port}/|g" "${notice_dir}/view/service/webAdminNotice.php" 2>/dev/null || true
        fi
    done

    # Keep OLS panel ACME/redirect vhost target port in sync if configured
    local panel_proxy_vhconf="${OLS_VHOSTS_DIR}/lc_panel_proxy/vhconf.conf"
    if [[ -f "${panel_proxy_vhconf}" ]]; then
        sed -i -E "s|(https://[^/:]+):[0-9]+|\1:${new_port}|g" "${panel_proxy_vhconf}"
        ols_safe_reload || true
    fi

    # 4. Validate and reload Panel Nginx safely with auto-rollback (keeping old UFW rule open on failure)
    if ! panel_safe_reload; then
        panel_restore_config
        echo "${cur_port}" > "${LC_CONF_DIR}/port"
        if [[ -f "${LC_PANEL_DIR}/.env" ]]; then
            sed -i -E "s|^(APP_URL=https?://[^:]+):[0-9]+|\1:${cur_port}|" "${LC_PANEL_DIR}/.env" || true
        fi
        emit_error "Failed to reload Panel Nginx with new port ${new_port}. Rolled back to ${cur_port}; old UFW rule kept open."
    fi

    # 5. Remove old port from UFW only after reload succeeds
    if is_ufw_active && [[ "${cur_port}" != "80" && "${cur_port}" != "443" && "${cur_port}" != "22" ]]; then
        "${UFW_BIN}" delete allow "${cur_port}/tcp" >/dev/null 2>&1 || true
    fi

    local data_json
    data_json=$(printf '{"old_port":%s,"new_port":%s}' "${cur_port}" "${new_port}")
    emit_success "Panel port changed successfully from ${cur_port} to ${new_port}." "${data_json}"
}

# ------------------------------------------------------------------------------
# SSH Port Change
# ------------------------------------------------------------------------------

cmd_ssh_port() {
    local new_port="${1:-}"
    [[ -n "${new_port}" ]] || emit_error "Missing new SSH port."
    validate_port "${new_port}" 1 65535

    local cur_port=22
    if [[ -f "${SSHD_CONFIG_FILE}" ]]; then
        local p
        p=$(grep -E '^[[:space:]]*Port[[:space:]]+[0-9]+' "${SSHD_CONFIG_FILE}" | awk '{print $2}' | tail -n 1 || true)
        [[ -n "${p}" ]] && cur_port="${p}"
    fi

    if [[ "${cur_port}" == "${new_port}" ]]; then
        emit_success "SSH is already configured on port ${new_port}." "{\"port\":${new_port}}"
        return 0
    fi

    # 1. Verify target port is not already bound by another service
    check_port_available "${new_port}" "sshd"

    # 2. Open and verify new SSH port in UFW BEFORE modifying sshd_config or removing old rule
    ensure_ufw_port_allowed "${new_port}" "SSH Port"

    # 3. Update sshd_config safely
    if [[ -f "${SSHD_CONFIG_FILE}" ]]; then
        local backup_sshd="${SSHD_CONFIG_FILE}.bak"
        cp -p "${SSHD_CONFIG_FILE}" "${backup_sshd}"

        if grep -qE '^[[:space:]]*Port[[:space:]]+' "${SSHD_CONFIG_FILE}"; then
            sed -i -E "s/^[[:space:]]*Port[[:space:]]+[0-9]+/Port ${new_port}/" "${SSHD_CONFIG_FILE}"
        else
            echo "Port ${new_port}" >> "${SSHD_CONFIG_FILE}"
        fi

        # Validate sshd syntax and reload cleanly if not in test mode
        if [[ "${LC_TEST_MODE:-0}" != "1" ]]; then
            if ! "${SSHD_BIN}" -t >/dev/null 2>&1; then
                mv -f "${backup_sshd}" "${SSHD_CONFIG_FILE}"
                emit_error "Invalid sshd configuration generated for port ${new_port}. Rolled back; old UFW rule kept open."
            fi

            if ! ("${SYSTEMCTL_BIN}" reload ssh >/dev/null 2>&1 \
                || "${SYSTEMCTL_BIN}" restart ssh >/dev/null 2>&1 \
                || "${SYSTEMCTL_BIN}" reload sshd >/dev/null 2>&1 \
                || "${SYSTEMCTL_BIN}" restart sshd >/dev/null 2>&1); then
                mv -f "${backup_sshd}" "${SSHD_CONFIG_FILE}"
                "${SYSTEMCTL_BIN}" restart ssh >/dev/null 2>&1 || "${SYSTEMCTL_BIN}" restart sshd >/dev/null 2>&1 || true
                emit_error "Failed to reload SSH service on port ${new_port}. Rolled back to ${cur_port}; old UFW rule kept open."
            fi

            rm -f "${backup_sshd}"

            if is_ufw_active && [[ "${cur_port}" != "22" ]]; then
                "${UFW_BIN}" delete allow "${cur_port}/tcp" >/dev/null 2>&1 || true
            fi
        else
            rm -f "${backup_sshd}"
        fi
    fi

    local data_json
    data_json=$(printf '{"old_port":%s,"new_port":%s}' "${cur_port}" "${new_port}")
    emit_success "SSH port changed successfully from ${cur_port} to ${new_port}." "${data_json}"
}

# ------------------------------------------------------------------------------
# Panel Direct IP Access Control
# ------------------------------------------------------------------------------

cmd_panel_ip_access() {
    local mode="${1:-status}"
    local panel_port
    panel_port=$(get_panel_port)
    local panel_domain=""
    if [[ -s "${LC_CONF_DIR}/panel_domain" ]]; then
        panel_domain=$(tr -d ' \t\r\n' < "${LC_CONF_DIR}/panel_domain")
    fi

    case "${mode}" in
        enable|allow|on)
            panel_backup_config
            apply_panel_ip_access_config "enabled"
            if ! panel_safe_reload; then
                emit_error "Failed to reload Panel Nginx after enabling direct IP access."
            fi
            if [[ "${LC_TEST_MODE:-0}" != "1" ]]; then
                ufw allow "${panel_port}/tcp" comment "LiteControl Panel" >/dev/null 2>&1 || true
            fi
            local data_json
            data_json=$(printf '{"ip_access":"enabled","panel_port":%s,"panel_domain":"%s"}' \
                "${panel_port}" \
                "$(json_escape "${panel_domain}")")
            emit_success "Direct IP access to LiteControl panel enabled on port ${panel_port}." "${data_json}"
            ;;
        disable|deny|off)
            if [[ -z "${panel_domain}" ]]; then
                emit_error "Cannot disable direct IP access because no panel domain is configured yet. Run 'lc-cli ssl panel-ssl issue <hostname>' first."
            fi
            panel_backup_config
            apply_panel_ip_access_config "disabled"
            if ! panel_safe_reload; then
                emit_error "Failed to reload Panel Nginx after disabling direct IP access."
            fi
            if [[ "${LC_TEST_MODE:-0}" != "1" ]]; then
                ufw allow "${panel_port}/tcp" comment "LiteControl Panel" >/dev/null 2>&1 || true
            fi
            local data_json
            data_json=$(printf '{"ip_access":"disabled","panel_port":%s,"panel_domain":"%s"}' \
                "${panel_port}" \
                "$(json_escape "${panel_domain}")")
            emit_success "Direct IP access to LiteControl panel disabled. Access panel via https://${panel_domain}:${panel_port}." "${data_json}"
            ;;
        status)
            local current_state
            current_state=$(get_panel_ip_access)
            local data_json
            data_json=$(printf '{"ip_access":"%s","panel_port":%s,"panel_domain":"%s"}' \
                "$(json_escape "${current_state}")" \
                "${panel_port}" \
                "$(json_escape "${panel_domain}")")
            emit_success "Panel direct IP access is ${current_state} (port ${panel_port})." "${data_json}"
            ;;
        *)
            emit_error "Usage: lc-cli security panel-ip-access <enable|disable|status>"
            ;;
    esac
}

# ------------------------------------------------------------------------------
# Dispatcher
# ------------------------------------------------------------------------------

ACTION="${1:-}"
shift || true

case "${ACTION}" in
    ufw-status)
        cmd_ufw_status "$@"
        ;;
    ufw-allow)
        cmd_ufw_allow "$@"
        ;;
    ufw-deny)
        cmd_ufw_deny "$@"
        ;;
    ufw-delete)
        cmd_ufw_delete "$@"
        ;;
    panel-port)
        cmd_panel_port "$@"
        ;;
    panel-ip-access)
        cmd_panel_ip_access "$@"
        ;;
    ssh-port)
        cmd_ssh_port "$@"
        ;;
    help|--help|-h|"")
        cat <<EOF
Usage: lc-cli security <command> [arguments...]

Commands:
  ufw-status                                   Get status and numbered list of firewall rules
  ufw-allow       <port> [proto] [ip]          Allow incoming traffic
  ufw-deny        <port> [proto] [ip]          Deny incoming traffic
  ufw-delete      <rule_num|rule_spec>         Delete a firewall rule
  panel-port      <new_port>                   Change LiteControl panel port (1024-65535)
  panel-ip-access <enable|disable|status>      Enable or disable direct IP/port access to panel
  ssh-port        <new_port>                   Change SSH server port (1-65535)
EOF
        ;;
    *)
        emit_error "Unknown security command '${ACTION}'."
        ;;
esac

