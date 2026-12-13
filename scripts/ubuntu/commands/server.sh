#!/usr/bin/env bash
# ==============================================================================
# LiteControl CLI Command: `lc-cli server`
# Powers Dashboard Metrics, Server Menu (Services, Process Manager, Time Zone,
# Restart, Change Hostname, System Statistics) & Configuration -> Error Logs.
# ==============================================================================

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/../../.." && pwd)"
# shellcheck source=../lib/common.sh
source "${SCRIPT_DIR}/../lib/common.sh"

_resolve_go_cli_bin() {
    local candidate="${LC_GO_CLI_BIN:-}"
    if [[ -n "${candidate}" && -x "${candidate}" ]]; then
        printf "%s" "${candidate}"
        return 0
    fi
    if [[ -x "${LC_BASE_DIR}/bin/lc-cli-go" ]]; then
        printf "%s" "${LC_BASE_DIR}/bin/lc-cli-go"
        return 0
    fi
    if [[ -x "${REPO_ROOT}/bin/lc-cli-go" ]]; then
        printf "%s" "${REPO_ROOT}/bin/lc-cli-go"
        return 0
    fi
    local go_bin
    go_bin="$(command -v go 2>/dev/null || true)"
    if [[ -z "${go_bin}" && -x /usr/local/go/bin/go ]]; then
        go_bin="/usr/local/go/bin/go"
    fi
    if [[ -n "${go_bin}" && -d "${REPO_ROOT}/cli" ]]; then
        local out_bin="${LC_GO_CLI_BIN:-${REPO_ROOT}/bin/lc-cli-go}"
        mkdir -p "$(dirname "${out_bin}")"
        if (cd "${REPO_ROOT}/cli" && CGO_ENABLED=0 "${go_bin}" build -ldflags="-s -w" -o "${out_bin}.tmp" . >/dev/null 2>&1); then
            chmod 0750 "${out_bin}.tmp" 2>/dev/null || true
            mv -f "${out_bin}.tmp" "${out_bin}"
            printf "%s" "${out_bin}"
            return 0
        else
            rm -f "${out_bin}.tmp" 2>/dev/null || true
        fi
    fi
    return 1
}

_is_valid_ipv4() {
    local ip="$1"
    if ! [[ "${ip}" =~ ^([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})$ ]]; then
        return 1
    fi
    local octets=("${BASH_REMATCH[1]}" "${BASH_REMATCH[2]}" "${BASH_REMATCH[3]}" "${BASH_REMATCH[4]}")
    local oct
    for oct in "${octets[@]}"; do
        # Reject leading zeros (e.g. 01, 001)
        if [[ "${#oct}" -gt 1 && "${oct}" == 0* ]]; then
            return 1
        fi
        if (( 10#${oct} > 255 )); then
            return 1
        fi
    done
    return 0
}

_is_valid_ipv6() {
    local ip="$1"
    # Must contain only hex digits and colons, and at least one colon
    if ! [[ "${ip}" =~ ^[0-9a-fA-F:]+$ ]] || [[ "${ip}" != *:* ]]; then
        return 1
    fi
    # Reject triple colon
    if [[ "${ip}" == *:::* ]]; then
        return 1
    fi
    # Reject leading/trailing single colon (:: is allowed)
    if [[ "${ip}" == :* && "${ip}" != ::* ]]; then
        return 1
    fi
    if [[ "${ip}" == *: && "${ip}" != *:: ]]; then
        return 1
    fi

    local has_double=0
    local left="${ip}"
    local right=""
    if [[ "${ip}" == *::* ]]; then
        has_double=1
        left="${ip%%::*}"
        right="${ip#*::}"
        # At most one "::" allowed
        if [[ "${right}" == *::* ]]; then
            return 1
        fi
    fi

    local group_count=0
    local side grp
    for side in "${left}" "${right}"; do
        [[ -n "${side}" ]] || continue
        local -a groups=()
        IFS=':' read -r -a groups <<< "${side}"
        for grp in "${groups[@]}"; do
            if ! [[ "${grp}" =~ ^[0-9a-fA-F]{1,4}$ ]]; then
                return 1
            fi
            group_count=$((group_count + 1))
        done
    done

    if [[ "${has_double}" -eq 1 ]]; then
        (( group_count < 8 )) || return 1
    else
        (( group_count == 8 )) || return 1
    fi
    return 0
}

_is_valid_ip_or_cidr() {
    local token="$1"
    [[ -n "${token}" ]] || return 1
    # Reject flag-like values or whitespace
    if [[ "${token}" == -* || "${token}" =~ [[:space:]] ]]; then
        return 1
    fi

    if [[ "${token}" == */* ]]; then
        # Reject multiple slashes
        if [[ "${token}" == */*/* ]]; then
            return 1
        fi
        local ip="${token%/*}"
        local prefix="${token#*/}"
        # Strict decimal prefix without leading zeros (except "0")
        if ! [[ "${prefix}" =~ ^(0|[1-9][0-9]*)$ ]]; then
            return 1
        fi
        if _is_valid_ipv4 "${ip}"; then
            (( 10#${prefix} <= 32 )) || return 1
            return 0
        fi
        if _is_valid_ipv6 "${ip}"; then
            (( 10#${prefix} <= 128 )) || return 1
            return 0
        fi
        return 1
    fi

    _is_valid_ipv4 "${token}" || _is_valid_ipv6 "${token}"
}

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

cmd_server_stats() {
    local host_name
    host_name=$(cat "${LC_CONF_DIR}/hostname" 2>/dev/null || hostname 2>/dev/null || echo "localhost")
    local srv_ip
    srv_ip=$(get_server_ip)
    local srv_time
    srv_time=$(date '+%Y-%m-%d %H:%M:%S %Z')
    local tz
    tz=$( (cat "${LC_CONF_DIR}/timezone" 2>/dev/null || timedatectl show -p Timezone --value 2>/dev/null || date '+%Z') | tr -d '\r\n' )

    local cpu_pct="5.0"
    if [[ -r /proc/stat ]]; then
        cpu_pct=$(awk '/^cpu / {u=$2+$4; t=$2+$4+$5; if (t>0) printf "%.1f", (u*100)/t; else print "0.0"}' /proc/stat)
    fi

    local ram_total=2048 ram_used=512 ram_pct="25.0"
    if command -v free >/dev/null 2>&1; then
        read -r ram_total ram_used ram_pct < <(free -m | awk 'NR==2{t=$2; u=$3; p=(t>0)?(u*100)/t:0; printf "%d %d %.1f\n", t, u, p}') || true
    fi

    local disk_total=40 disk_used=8 disk_pct="20"
    if command -v df >/dev/null 2>&1; then
        read -r disk_total disk_used disk_pct < <(df -BG / 2>/dev/null | awk 'NR==2{gsub(/G/,"",$2); gsub(/G/,"",$3); gsub(/%/,"",$5); printf "%d %d %d\n", $2, $3, $5}') || true
    fi

    local load_str="0.05, 0.03, 0.01"
    if [[ -r /proc/loadavg ]]; then
        load_str=$(awk '{printf "%s, %s, %s", $1, $2, $3}' /proc/loadavg)
    fi

    local uptime_str="up 1 day"
    if command -v uptime >/dev/null 2>&1; then
        uptime_str=$(uptime -p 2>/dev/null || uptime | awk -F'up ' '{print $2}' | cut -d, -f1,2)
    fi

    local ols_ver="1.8.2"
    if [[ -x "${OLS_BIN}" ]]; then
        ols_ver=$("${OLS_BIN}" -v 2>/dev/null | head -n 1 | awk '{print $1}' | sed 's|LiteSpeed/||' || echo "1.8.2")
    fi

    local os_pretty="Ubuntu 24.04 LTS"
    if [[ -f /etc/os-release ]]; then
        os_pretty=$(awk -F= '/^PRETTY_NAME=/{gsub(/"/,"",$2); print $2}' /etc/os-release)
    fi

    local data_json
    data_json=$(printf '{"hostname":"%s","server_ip":"%s","server_time":"%s","timezone":"%s","cpu_percent":%s,"ram_total_mb":%s,"ram_used_mb":%s,"ram_percent":%s,"disk_total_gb":%s,"disk_used_gb":%s,"disk_percent":%s,"load_avg":"%s","uptime":"%s","ols_version":"%s","os":"%s"}' \
        "$(json_escape "${host_name}")" \
        "$(json_escape "${srv_ip}")" \
        "$(json_escape "${srv_time}")" \
        "$(json_escape "${tz}")" \
        "${cpu_pct:-0}" \
        "${ram_total:-0}" \
        "${ram_used:-0}" \
        "${ram_pct:-0}" \
        "${disk_total:-0}" \
        "${disk_used:-0}" \
        "${disk_pct:-0}" \
        "$(json_escape "${load_str}")" \
        "$(json_escape "${uptime_str}")" \
        "$(json_escape "${ols_ver}")" \
        "$(json_escape "${os_pretty}")")

    emit_success "Server statistics retrieved." "${data_json}"
}

check_unit_state() {
    local svc="$1"
    if [[ "${LC_TEST_MODE:-0}" == "1" ]]; then
        printf "active"
        return 0
    fi
    if [[ "${svc}" == "openlitespeed" ]]; then
        if pgrep -f "/usr/local/lsws/bin/(lshttpd|openlitespeed|litespeed)" >/dev/null 2>&1 || systemctl is-active --quiet lshttpd 2>/dev/null || systemctl is-active --quiet lsws 2>/dev/null; then
            printf "active"
        else
            printf "inactive"
        fi
        return 0
    fi
    local state
    state=$(systemctl is-active "${svc}" 2>/dev/null | head -n1 | tr -d '\r\n') || true
    printf "%s" "${state:-inactive}"
}

cmd_server_services() {
    local services=("litecontrol-panel" "litecontrol-php" "litecontrol-worker" "openlitespeed" "mariadb" "redis-server" "ufw" "cron" "ssh")

    # Include installed optional module services dynamically
    is_module_installed "ftp" && services+=("pure-ftpd-mysql")
    is_module_installed "dns" && services+=("pdns")
    is_module_installed "mail" && services+=("postfix" "dovecot" "opendkim")

    local items=""
    local sep=""
    for svc in "${services[@]}"; do
        local st
        st=$(check_unit_state "${svc}")
        items+="${sep}$(printf '{"service":"%s","status":"%s"}' "${svc}" "${st}")"
        sep=","
    done

    emit_success "Service statuses retrieved." "[${items}]"
}

cmd_server_service_action() {
    local svc="${1:-}"
    local action="${2:-}"

    if ! [[ "${action}" =~ ^(start|stop|restart|reload)$ ]]; then
        emit_error "Invalid service action '${action}'. Allowed: start, stop, restart, reload."
    fi

    case "${svc}" in
        litecontrol-panel)
            if [[ "${action}" == "stop" ]]; then
                emit_error "Stopping the panel web server from inside LiteControl is prohibited to prevent self-lockout."
            fi
            if [[ "${action}" == "reload" || "${action}" == "restart" ]]; then
                panel_safe_reload || emit_error "Panel web server reload failed."
            elif [[ "${LC_TEST_MODE:-0}" != "1" ]]; then
                systemctl "${action}" "${PANEL_SYSTEMD_SERVICE}"
            fi
            ;;
        litecontrol-php)
            if [[ "${action}" == "stop" ]]; then
                emit_error "Stopping the panel PHP daemon from inside LiteControl is prohibited to prevent self-lockout."
            fi
            if [[ "${LC_TEST_MODE:-0}" != "1" ]]; then
                systemctl "${action}" "${PANEL_FPM_SYSTEMD_SERVICE}"
            fi
            ;;
        litecontrol-worker)
            if [[ "${action}" == "reload" || "${action}" == "restart" ]]; then
                panel_queue_restart || emit_error "Panel queue worker restart failed."
            elif [[ "${LC_TEST_MODE:-0}" != "1" ]]; then
                systemctl "${action}" "${PANEL_WORKER_SYSTEMD_SERVICE}"
            fi
            ;;
        openlitespeed|lsws|lshttpd)
            if [[ "${action}" == "reload" || "${action}" == "restart" ]]; then
                ols_safe_reload || emit_error "OpenLiteSpeed reload failed."
            elif [[ "${LC_TEST_MODE:-0}" != "1" ]]; then
                "${OLS_CTRL}" "${action}" >/dev/null 2>&1 || true
            fi
            ;;
        mariadb|redis-server|ufw|cron|ssh|pure-ftpd-mysql|pdns|postfix|dovecot|opendkim)
            if [[ "${LC_TEST_MODE:-0}" != "1" ]]; then
                systemctl "${action}" "${svc}"
            fi
            ;;
        *)
            emit_error "Service '${svc}' is not managed by LiteControl."
            ;;
    esac

    local data_json
    data_json=$(printf '{"service":"%s","action":"%s","status":"%s"}' "${svc}" "${action}" "$(check_unit_state "${svc}")")
    emit_success "Executed '${action}' on service '${svc}'." "${data_json}"
}

cmd_server_timezone() {
    local mode="${1:-get}"
    local new_tz="${2:-}"

    if [[ "${mode}" == "get" ]]; then
        local tz
        tz=$( (cat "${LC_CONF_DIR}/timezone" 2>/dev/null || timedatectl show -p Timezone --value 2>/dev/null || echo "UTC") | tr -d '\r\n' )
        emit_success "Current timezone." "{\"timezone\":\"$(json_escape "${tz}")\"}"
    elif [[ "${mode}" == "set" ]]; then
        if ! [[ "${new_tz}" =~ ^[A-Za-z0-9_+-]+(/[A-Za-z0-9_+-]+)*$ ]]; then
            emit_error "Invalid timezone format '${new_tz}'."
        fi
        if [[ "${LC_TEST_MODE:-0}" != "1" ]]; then
            timedatectl set-timezone "${new_tz}"
        fi
        mkdir -p "${LC_CONF_DIR}"
        printf "%s\n" "${new_tz}" > "${LC_CONF_DIR}/timezone"
        emit_success "Timezone updated to '${new_tz}'." "{\"timezone\":\"$(json_escape "${new_tz}")\"}"
    else
        emit_error "Usage: lc-cli server timezone <get|set> [timezone]"
    fi
}

cmd_server_hostname() {
    local mode="${1:-get}"
    local new_host="${2:-}"

    if [[ "${mode}" == "get" ]]; then
        local h
        h=$(cat "${LC_CONF_DIR}/hostname" 2>/dev/null || hostname -f 2>/dev/null || hostname)
        emit_success "Current hostname." "{\"hostname\":\"$(json_escape "${h}")\"}"
    elif [[ "${mode}" == "set" ]]; then
        if ! [[ "${new_host}" =~ ^[a-zA-Z0-9]([a-zA-Z0-9.-]{0,61}[a-zA-Z0-9])?$ ]]; then
            emit_error "Invalid hostname '${new_host}'."
        fi
        if [[ "${LC_TEST_MODE:-0}" != "1" ]]; then
            hostnamectl set-hostname "${new_host}"
        fi
        mkdir -p "${LC_CONF_DIR}"
        printf "%s" "${new_host}" > "${LC_CONF_DIR}/hostname"
        if [[ -f "${OLS_CONF}" ]]; then
            # Safe for sed replacement: hostname regex above restricts new_host to [a-zA-Z0-9.-] (no \, &, |, /, or newlines).
            sed -i "s/^serverName .*/serverName                ${new_host}/" "${OLS_CONF}"
            ols_safe_reload || true
        fi
        emit_success "Hostname updated to '${new_host}'." "{\"hostname\":\"$(json_escape "${new_host}")\"}"
    else
        emit_error "Usage: lc-cli server hostname <get|set> [hostname]"
    fi
}

cmd_server_processes() {
    local items=""
    local sep=""

    if [[ "${LC_TEST_MODE:-0}" == "1" ]]; then
        items='{"pid":101,"user":"root","cpu":"0.5","mem":"1.2","command":"lshttpd"},{"pid":102,"user":"litecontrol","cpu":"0.2","mem":"2.1","command":"lsphp"}'
    else
        while read -r pid user cpu mem comm; do
            [[ -n "${pid}" ]] || continue
            items+="${sep}$(printf '{"pid":%s,"user":"%s","cpu":"%s","mem":"%s","command":"%s"}' \
                "${pid}" "$(json_escape "${user}")" "${cpu}" "${mem}" "$(json_escape "${comm}")")"
            sep=","
        done < <(ps -eo pid=,user=,%cpu=,%mem=,comm= --sort=-%cpu | head -n 35)
    fi

    emit_success "Process list retrieved." "[${items}]"
}

cmd_server_kill_process() {
    local pid="${1:-}"
    if ! [[ "${pid}" =~ ^[0-9]+$ ]] || [[ "${pid}" -le 1 ]]; then
        emit_error "Invalid PID '${pid}'."
    fi
    if [[ "${LC_TEST_MODE:-0}" != "1" ]]; then
        kill -15 "${pid}" 2>/dev/null || kill -9 "${pid}" 2>/dev/null || emit_error "Failed to terminate PID ${pid}."
    fi
    emit_success "Process ${pid} terminated." "{\"pid\":${pid},\"terminated\":true}"
}

cmd_server_logs() {
    local log_type="${1:-ols-error}"
    local lines="${2:-100}"
    local domain="${3:-}"

    if ! [[ "${lines}" =~ ^[1-9][0-9]*$ ]] || (( 10#${lines} < 1 || 10#${lines} > 5000 )); then
        emit_error "Invalid line count '${lines}'. Must be an integer between 1 and 5000."
    fi

    local go_cli_bin
    go_cli_bin=$(_resolve_go_cli_bin) || emit_error "LiteControl Go CLI binary not found; refusing unsafe log read."

    local -a go_args=(server read-log --type "${log_type}" --lines "${lines}")
    if [[ "${LC_JSON_OUTPUT:-0}" == "1" ]]; then
        go_args+=(--json)
    fi

    case "${log_type}" in
        ols-error)
            local log_file="${OLS_DIR}/logs/error.log"
            if [[ -L "${log_file}" ]]; then
                emit_error "Refusing to read symlinked log file '${log_file}'."
            fi
            go_args+=(--path "${log_file}")
            ;;
        ols-access)
            local log_file="${OLS_DIR}/logs/access.log"
            if [[ -L "${log_file}" ]]; then
                emit_error "Refusing to read symlinked log file '${log_file}'."
            fi
            go_args+=(--path "${log_file}")
            ;;
        panel-error)
            local log_file="${LC_LOG_DIR}/panel-error.log"
            if [[ -L "${log_file}" ]]; then
                emit_error "Refusing to read symlinked log file '${log_file}'."
            fi
            go_args+=(--path "${log_file}")
            ;;
        domain)
            if [[ -z "${domain}" ]]; then
                emit_error "Domain name required for domain log lookup."
            fi
            if [[ "${#domain}" -gt 253 ]] || ! [[ "${domain}" =~ ^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$ ]]; then
                emit_error "Invalid domain name '${domain}'."
            fi

            local vhosts_dir="${LC_CONF_DIR}/vhosts"
            local vhost_conf="${vhosts_dir}/${domain}.conf"
            if [[ -L "${vhosts_dir}" || ! -d "${vhosts_dir}" ]]; then
                emit_error "Vhosts configuration directory is missing or invalid."
            fi
            if [[ -L "${vhost_conf}" ]]; then
                emit_error "Refusing to read symlinked vhost configuration for '${domain}'."
            fi
            if [[ ! -f "${vhost_conf}" ]]; then
                emit_error "VirtualHost configuration not found for domain '${domain}'."
            fi

            local real_vhosts_dir real_vhost_conf
            real_vhosts_dir=$(realpath "${vhosts_dir}" 2>/dev/null || readlink -f "${vhosts_dir}" 2>/dev/null || true)
            real_vhost_conf=$(realpath "${vhost_conf}" 2>/dev/null || readlink -f "${vhost_conf}" 2>/dev/null || true)
            if [[ -z "${real_vhosts_dir}" || -z "${real_vhost_conf}" || "${real_vhost_conf}" != "${real_vhosts_dir}/${domain}.conf" ]]; then
                emit_error "Vhost configuration path for '${domain}' failed confinement check."
            fi

            local user=""
            user=$(awk -F= '/^USERNAME=/{print $2; exit}' "${vhost_conf}" | tr -d '\r')
            if [[ -z "${user}" || "${user}" == "root" ]] || ! [[ "${user}" =~ ^[a-z_][a-z0-9_-]{0,31}$ ]]; then
                emit_error "Invalid or missing tenant username in vhost configuration for '${domain}'."
            fi

            local expected_uid="-1"
            if id -u "${user}" >/dev/null 2>&1; then
                expected_uid=$(id -u "${user}")
                if ! [[ "${expected_uid}" =~ ^[0-9]+$ ]] || (( 10#${expected_uid} < 1000 )); then
                    emit_error "Refusing to read logs for non-tenant system user '${user}' (uid=${expected_uid})."
                fi
            elif [[ "${LC_TEST_MODE:-0}" == "1" ]]; then
                expected_uid=$(id -u)
            else
                emit_error "Tenant user '${user}' does not exist on this system."
            fi

            go_args+=(--home-root "${LC_HOME_ROOT}" --user "${user}" --domain "${domain}" --expected-uid "${expected_uid}")
            ;;
        *)
            emit_error "Unknown log type '${log_type}'. Expected: ols-error, ols-access, panel-error, domain."
            ;;
    esac

    local err_file
    err_file=$(mktemp)
    local out=""
    local rc=0
    out=$("${go_cli_bin}" "${go_args[@]}" 2>"${err_file}") || rc=$?
    local err_msg=""
    err_msg=$(cat "${err_file}" 2>/dev/null || true)
    rm -f "${err_file}"

    if [[ "${rc}" -ne 0 ]]; then
        emit_error "${err_msg:-Failed to read ${log_type} log safely.}"
    fi

    if [[ "${LC_JSON_OUTPUT:-0}" == "1" ]]; then
        printf "%s\n" "${out}"
    else
        printf "%s\n" "${out}"
    fi
}

cmd_server_webadmin_status() {
    local enable_file="${OLS_DIR}/admin/conf/enable_webadmin"
    local admin_port=7080
    local is_enabled=0
    local allowed_ips=""

    # Check if enable_webadmin file exists
    if [[ -f "${enable_file}" ]]; then
        is_enabled=1
        allowed_ips=$(grep -v '^[[:space:]]*#' "${enable_file}" 2>/dev/null | grep -v '^[[:space:]]*$' | tr '\n' ',' | sed 's/,$//' || true)
    fi

    # Read custom admin port from admin_config.conf if present
    local admin_conf="${OLS_DIR}/admin/conf/admin_config.conf"
    if [[ -f "${admin_conf}" ]]; then
        local detected_port
        detected_port=$(grep -E '^[[:space:]]*address[[:space:]]+' "${admin_conf}" | awk '{print $2}' | awk -F: '{print $NF}' | head -n1 || true)
        if [[ -n "${detected_port}" && "${detected_port}" =~ ^[0-9]+$ ]]; then
            admin_port="${detected_port}"
        fi
    fi

    local data_json
    data_json=$(printf '{"enabled":%s,"port":%d,"allowed_ips":"%s","enable_file":"%s"}' \
        "$([[ "${is_enabled}" -eq 1 ]] && echo "true" || echo "false")" \
        "${admin_port}" \
        "$(json_escape "${allowed_ips}")" \
        "$(json_escape "${enable_file}")")

    emit_success "WebAdmin status retrieved." "${data_json}"
}

cmd_server_webadmin_enable() {
    local raw_ips="${1:-}"
    local enable_file="${OLS_DIR}/admin/conf/enable_webadmin"
    local admin_port=7080

    # Fail fast on newline, carriage return, or any ASCII control character before touching disk or firewall
    if [[ "${raw_ips}" == *$'\n'* || "${raw_ips}" == *$'\r'* || "${raw_ips}" =~ [[:cntrl:]] ]]; then
        emit_error "Invalid allowed_ips: control characters and newlines are not permitted."
    fi

    # Trim leading/trailing horizontal spaces
    local trimmed_raw="${raw_ips}"
    trimmed_raw="${trimmed_raw#"${trimmed_raw%%[! ]*}"}"
    trimmed_raw="${trimmed_raw%"${trimmed_raw##*[! ]}"}"

    local -a clean_ips=()
    if [[ -n "${trimmed_raw}" ]]; then
        # Reject leading or trailing commas (Bash read -a drops trailing empty fields)
        if [[ "${trimmed_raw}" == ,* || "${trimmed_raw}" == *, ]]; then
            emit_error "Invalid allowed_ips: empty IP entry found."
        fi

        local -a raw_tokens=()
        IFS=',' read -r -a raw_tokens <<< "${trimmed_raw}"
        local tok
        for tok in "${raw_tokens[@]}"; do
            tok="${tok#"${tok%%[! ]*}"}"
            tok="${tok%"${tok##*[! ]}"}"
            if [[ -z "${tok}" ]]; then
                emit_error "Invalid allowed_ips: empty IP entry found."
            fi
            if ! _is_valid_ip_or_cidr "${tok}"; then
                emit_error "Invalid IP or CIDR entry '${tok}' in allowed_ips."
            fi
            clean_ips+=("${tok}")
        done
    fi

    if [[ -L "${enable_file}" ]]; then
        emit_error "Refusing to write symlinked enable_webadmin file '${enable_file}'."
    fi

    mkdir -p "$(dirname "${enable_file}")"

    # Detect admin port from admin_config.conf if available
    local admin_conf="${OLS_DIR}/admin/conf/admin_config.conf"
    if [[ -f "${admin_conf}" ]]; then
        local detected_port
        detected_port=$(grep -E '^[[:space:]]*address[[:space:]]+' "${admin_conf}" | awk '{print $2}' | awk -F: '{print $NF}' | head -n1 || true)
        if [[ -n "${detected_port}" && "${detected_port}" =~ ^[0-9]+$ ]] && (( 10#${detected_port} >= 1 && 10#${detected_port} <= 65535 )); then
            admin_port="${detected_port}"
        fi
    fi

    # Write enable_webadmin atomically via temp file + mv
    local tmp_enable
    tmp_enable=$(mktemp "$(dirname "${enable_file}")/.enable_webadmin.tmp.XXXXXX")
    if [[ "${#clean_ips[@]}" -gt 0 ]]; then
        printf '%s\n' "${clean_ips[@]}" > "${tmp_enable}"
    else
        # Empty file allows all IPs per OLS specification
        : > "${tmp_enable}"
    fi
    chmod 644 "${tmp_enable}" 2>/dev/null || true
    chown lsadm:lsadm "${tmp_enable}" 2>/dev/null || true
    mv -f "${tmp_enable}" "${enable_file}"

    local normalized_ips=""
    if [[ "${#clean_ips[@]}" -gt 0 ]]; then
        local IFS=','
        normalized_ips="${clean_ips[*]}"
    fi

    # Synchronize firewall rules (UFW)
    if [[ "${LC_TEST_MODE:-0}" == "1" ]]; then
        local mock_rules="${LC_CONF_DIR}/mock_ufw_rules.conf"
        mkdir -p "$(dirname "${mock_rules}")"
        echo "${admin_port}/tcp|ALLOW IN|${normalized_ips:-Anywhere}" >> "${mock_rules}"
    else
        if command -v ufw >/dev/null 2>&1; then
            if [[ "${#clean_ips[@]}" -gt 0 ]]; then
                local ip
                for ip in "${clean_ips[@]}"; do
                    ufw allow from "${ip}" to any port "${admin_port}" proto tcp comment "OLS WebAdmin" >/dev/null 2>&1 || true
                done
            else
                ufw allow "${admin_port}/tcp" comment "OLS WebAdmin" >/dev/null 2>&1 || true
            fi
            ufw reload >/dev/null 2>&1 || true
        fi
    fi

    # Reload OLS safely
    ols_safe_reload || true

    local parsed_ips
    parsed_ips=$(grep -v '^[[:space:]]*#' "${enable_file}" 2>/dev/null | grep -v '^[[:space:]]*$' | tr '\n' ',' | sed 's/,$//' || true)

    local data_json
    data_json=$(printf '{"enabled":true,"port":%d,"allowed_ips":"%s"}' \
        "${admin_port}" \
        "$(json_escape "${parsed_ips}")")

    emit_success "OpenLiteSpeed WebAdmin console enabled on port ${admin_port}." "${data_json}"
}

cmd_server_webadmin_disable() {
    local enable_file="${OLS_DIR}/admin/conf/enable_webadmin"
    local admin_port=7080

    # Detect admin port
    local admin_conf="${OLS_DIR}/admin/conf/admin_config.conf"
    if [[ -f "${admin_conf}" ]]; then
        local detected_port
        detected_port=$(grep -E '^[[:space:]]*address[[:space:]]+' "${admin_conf}" | awk '{print $2}' | awk -F: '{print $NF}' | head -n1 || true)
        if [[ -n "${detected_port}" && "${detected_port}" =~ ^[0-9]+$ ]]; then
            admin_port="${detected_port}"
        fi
    fi

    rm -f "${enable_file}"

    # Remove firewall rules
    if [[ "${LC_TEST_MODE:-0}" == "1" ]]; then
        local mock_rules="${LC_CONF_DIR}/mock_ufw_rules.conf"
        if [[ -f "${mock_rules}" ]]; then
            sed -i "/^${admin_port}\/tcp|/d" "${mock_rules}" 2>/dev/null || true
        fi
    else
        if command -v ufw >/dev/null 2>&1; then
            ufw delete allow "${admin_port}/tcp" >/dev/null 2>&1 || true
            ufw reload >/dev/null 2>&1 || true
        fi

    fi

    # Reload OLS safely
    ols_safe_reload || true

    local data_json
    data_json=$(printf '{"enabled":false,"port":%d,"allowed_ips":""}' "${admin_port}")

    emit_success "OpenLiteSpeed WebAdmin console disabled." "${data_json}"
}

SUBCOMMAND="${1:-stats}"
shift || true

case "${SUBCOMMAND}" in
    stats)
        cmd_server_stats
        ;;
    services)
        cmd_server_services
        ;;
    service-action)
        cmd_server_service_action "$@"
        ;;
    timezone)
        cmd_server_timezone "$@"
        ;;
    hostname)
        cmd_server_hostname "$@"
        ;;
    processes)
        cmd_server_processes
        ;;
    kill-process)
        cmd_server_kill_process "$@"
        ;;
    logs)
        cmd_server_logs "$@"
        ;;
    webadmin-status)
        cmd_server_webadmin_status
        ;;
    webadmin-enable)
        cmd_server_webadmin_enable "$@"
        ;;
    webadmin-disable)
        cmd_server_webadmin_disable
        ;;
    *)
        emit_error "Usage: lc-cli server <stats|services|service-action|timezone|hostname|processes|kill-process|logs|webadmin-status|webadmin-enable|webadmin-disable> [args...]"
        ;;
esac

