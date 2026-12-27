#!/usr/bin/env bash
# ==============================================================================
# LiteControl - Shared Ubuntu Bash Library
# Provides logging, OS detection, apt lock handling, secret management,
# and OpenLiteSpeed atomic config validation + auto-rollback.
# ==============================================================================

set -o pipefail

# Core Paths
export LC_BASE_DIR="${LC_BASE_DIR:-/usr/local/litecontrol}"
export LC_PANEL_DIR="${LC_PANEL_DIR:-${LC_BASE_DIR}/panel}"
export LC_PMA_DIR="${LC_PMA_DIR:-${LC_BASE_DIR}/phpmyadmin}"
export LC_CONF_DIR="${LC_CONF_DIR:-/etc/litecontrol}"
export LC_SECRETS_DIR="${LC_SECRETS_DIR:-${LC_CONF_DIR}/secrets}"
export LC_SSL_DIR="${LC_SSL_DIR:-${LC_CONF_DIR}/ssl}"
export LC_MODULES_DIR="${LC_MODULES_DIR:-${LC_CONF_DIR}/modules}"
export LC_LOG_DIR="${LC_LOG_DIR:-/var/log/litecontrol}"
export LC_INSTALL_LOG="${LC_INSTALL_LOG:-${LC_LOG_DIR}/install.log}"
export LC_HOME_ROOT="${LC_HOME_ROOT:-/home}"

# Core Version Resolver (Single Source of Truth)
get_lc_version() {
    local default_v="0.1.0-alpha.1"
    if [[ -s "${LC_BASE_DIR}/VERSION" ]]; then
        tr -d ' \t\r\n' < "${LC_BASE_DIR}/VERSION"
    elif [[ -s "${LC_CONF_DIR}/version" ]]; then
        tr -d ' \t\r\n' < "${LC_CONF_DIR}/version"
    elif [[ -n "${REPO_ROOT:-}" && -s "${REPO_ROOT}/VERSION" ]]; then
        tr -d ' \t\r\n' < "${REPO_ROOT}/VERSION"
    else
        printf "%s" "${default_v}"
    fi
}
export LC_VERSION="${LC_VERSION:-$(get_lc_version 2>/dev/null || echo "0.1.0-alpha.1")}"

# Panel Dedicated System User & PHP Version
export LC_USER="litecontrol"
export LC_GROUP="litecontrol"
export LC_PHP_VER="${LC_PHP_VER:-83}"
export LC_PANEL_PHP_VER="${LC_PANEL_PHP_VER:-86}"
export LC_DEFAULT_PORT="${LC_DEFAULT_PORT:-8090}"

get_panel_php_bin() {
    local panel_ver="${LC_PANEL_PHP_VER:-86}"
    local dotted_panel_ver="${panel_ver:0:1}.${panel_ver:1:1}"
    if [[ -x "/usr/bin/php${dotted_panel_ver}" ]]; then
        printf "%s" "/usr/bin/php${dotted_panel_ver}"
    elif [[ -x "/usr/bin/php" ]]; then
        printf "%s" "/usr/bin/php"
    elif command -v php >/dev/null 2>&1; then
        command -v php
    else
        printf "%s" "/usr/bin/php"
    fi
}

# OpenLiteSpeed Paths (overridable for unit test sandboxing)
export OLS_DIR="${OLS_DIR:-/usr/local/lsws}"
export OLS_CONF="${OLS_CONF:-${OLS_DIR}/conf/httpd_config.conf}"
export OLS_VHOSTS_DIR="${OLS_VHOSTS_DIR:-${OLS_DIR}/conf/vhosts}"
export OLS_CTRL="${OLS_CTRL:-${OLS_DIR}/bin/lswsctrl}"
export OLS_BIN="${OLS_BIN:-${OLS_DIR}/bin/lshttpd}"

# Panel Nginx & PHP-FPM Paths (overridable for unit test sandboxing)
export PANEL_NGINX_DIR="${PANEL_NGINX_DIR:-${LC_CONF_DIR}/nginx}"
export PANEL_NGINX_CONF="${PANEL_NGINX_CONF:-${PANEL_NGINX_DIR}/nginx.conf}"
export PANEL_FPM_DIR="${PANEL_FPM_DIR:-${LC_CONF_DIR}/php-fpm}"
export PANEL_FPM_CONF="${PANEL_FPM_CONF:-${PANEL_FPM_DIR}/php-fpm.conf}"
export NGINX_BIN="${NGINX_BIN:-/usr/sbin/nginx}"
export PANEL_SYSTEMD_SERVICE="${PANEL_SYSTEMD_SERVICE:-litecontrol-panel}"
export PANEL_FPM_SYSTEMD_SERVICE="${PANEL_FPM_SYSTEMD_SERVICE:-litecontrol-php}"
export PANEL_WORKER_SYSTEMD_SERVICE="${PANEL_WORKER_SYSTEMD_SERVICE:-litecontrol-worker}"

# Terminal Colors (disabled automatically when not a TTY or in JSON mode)
if [[ -t 1 && "${LC_JSON_OUTPUT:-0}" != "1" ]]; then
    C_RESET=$'\033[0m'
    C_BLUE=$'\033[38;5;39m'
    C_GREEN=$'\033[38;5;83m'
    C_YELLOW=$'\033[38;5;220m'
    C_RED=$'\033[38;5;196m'
    C_BOLD=$'\033[1m'
else
    C_RESET=""
    C_BLUE=""
    C_GREEN=""
    C_YELLOW=""
    C_RED=""
    C_BOLD=""
fi

# ------------------------------------------------------------------------------
# Logging Helpers
# ------------------------------------------------------------------------------
_log_write() {
    local level="$1"
    local color="$2"
    shift 2
    local msg="$*"
    local ts
    ts=$(date '+%Y-%m-%d %H:%M:%S')

    if [[ -d "${LC_LOG_DIR}" ]]; then
        printf "[%s] [%s] %s\n" "${ts}" "${level}" "${msg}" >> "${LC_INSTALL_LOG}" 2>/dev/null || true
    fi

    if [[ "${LC_JSON_OUTPUT:-0}" != "1" ]]; then
        printf "%s[%s]%s %s\n" "${color}" "${level}" "${C_RESET}" "${msg}"
    fi
}

log_info()  { _log_write "INFO"  "${C_BLUE}"   "$@"; }
log_ok()    { _log_write "OK"    "${C_GREEN}"  "$@"; }
log_warn()  { _log_write "WARN"  "${C_YELLOW}" "$@"; }
log_error() { _log_write "ERROR" "${C_RED}"    "$@" >&2; }

log_step() {
    local step_title="$*"
    if [[ "${LC_JSON_OUTPUT:-0}" != "1" ]]; then
        printf "\n%s==> %s%s\n" "${C_BOLD}${C_BLUE}" "${step_title}" "${C_RESET}"
    fi
    _log_write "STEP" "${C_BLUE}" "${step_title}"
}

# JSON output helper for `lc-cli --json`
json_escape() {
    local str="$1"
    str="${str//\\/\\\\}"
    str="${str//\"/\\\"}"
    str="${str//$'\n'/\\n}"
    str="${str//$'\r'/\\r}"
    str="${str//$'\t'/\\t}"
    printf "%s" "${str}"
}

json_response() {
    local status="$1"
    local message
    message=$(json_escape "$2")
    local data_json="${3:-null}"
    printf '{"status":"%s","message":"%s","data":%s}\n' "${status}" "${message}" "${data_json}"
}

# ------------------------------------------------------------------------------
# Privilege & OS Detection
# ------------------------------------------------------------------------------
require_root() {
    if [[ "${LC_TEST_MODE:-0}" == "1" ]]; then
        return 0
    fi
    if [[ "$(id -u)" -ne 0 ]]; then
        if [[ "${LC_JSON_OUTPUT:-0}" == "1" ]]; then
            json_response "error" "Root privileges are required to run this command."
        else
            log_error "This script must be run as root (use sudo)."
        fi
        exit 1
    fi
}

detect_ubuntu_os() {
    if [[ ! -f /etc/os-release ]]; then
        log_error "Cannot detect operating system (/etc/os-release missing)."
        return 1
    fi

    # shellcheck disable=SC1091
    . /etc/os-release

    export OS_ID="${ID,,}"
    export OS_VERSION_FULL="${VERSION_ID}"
    export OS_VERSION_MAJOR="${VERSION_ID%%.*}"
    export OS_CODENAME="${VERSION_CODENAME:-}"
    export ARCH
    ARCH=$(uname -m)

    if [[ "${OS_ID}" != "ubuntu" ]]; then
        log_error "Unsupported OS: '${OS_ID}'. LiteControl only supports Ubuntu LTS (20.04, 22.04, 24.04)."
        return 1
    fi

    case "${OS_VERSION_MAJOR}" in
        20|22|24)
            ;;
        *)
            log_error "Unsupported Ubuntu version: ${OS_VERSION_FULL:-unknown} (${OS_CODENAME:-unknown})."
            log_error "LiteControl strictly supports Ubuntu LTS releases: 20.04 (focal), 22.04 (jammy), and 24.04 (noble)."
            log_error "Upstream packages such as OpenLiteSpeed and LSPHP do not have pre-built repositories for this version."
            return 1
            ;;
    esac

    # OpenLiteSpeed systemd service name differs on Ubuntu 24.04+
    if [[ "${OS_VERSION_MAJOR}" -ge 24 ]]; then
        export OLS_SYSTEMD_SERVICE="lshttpd"
    else
        export OLS_SYSTEMD_SERVICE="lsws"
    fi

    return 0
}

# ------------------------------------------------------------------------------
# Apt Lock & Non-Interactive Package Helpers
# ------------------------------------------------------------------------------
wait_for_apt_lock() {
    local max_wait=300
    local waited=0
    while fuser /var/lib/dpkg/lock-frontend >/dev/null 2>&1 \
       || fuser /var/lib/dpkg/lock >/dev/null 2>&1 \
       || fuser /var/lib/apt/lists/lock >/dev/null 2>&1; do
        if [[ "${waited}" -eq 0 ]]; then
            log_info "Waiting for another apt/dpkg process to release lock..."
        fi
        sleep 3
        waited=$((waited + 3))
        if [[ "${waited}" -ge "${max_wait}" ]]; then
            log_error "Timed out waiting for apt lock after ${max_wait}s."
            return 1
        fi
    done
    return 0
}

apt_update() {
    wait_for_apt_lock || return 1
    DEBIAN_FRONTEND=noninteractive apt-get update -qq
}

apt_install() {
    wait_for_apt_lock || return 1
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq \
        -o Dpkg::Options::="--force-confdef" \
        -o Dpkg::Options::="--force-confold" \
        "$@"
}

# ------------------------------------------------------------------------------
# Secret, Password & Network Helpers
# ------------------------------------------------------------------------------
init_litecontrol_dirs() {
    mkdir -p "${LC_BASE_DIR}/bin" \
             "${LC_BASE_DIR}/scripts" \
             "${LC_BASE_DIR}/templates" \
             "${LC_PANEL_DIR}" \
             "${LC_PMA_DIR}" \
             "${LC_CONF_DIR}" \
             "${LC_SECRETS_DIR}" \
             "${LC_SSL_DIR}" \
             "${LC_MODULES_DIR}" \
             "${LC_LOG_DIR}"
    chmod 700 "${LC_SECRETS_DIR}"
    chmod 750 "${LC_CONF_DIR}" "${LC_SSL_DIR}" "${LC_LOG_DIR}"
    if getent group "${LC_GROUP}" >/dev/null 2>&1; then
        chgrp "${LC_GROUP}" "${LC_CONF_DIR}" "${LC_SSL_DIR}" "${LC_LOG_DIR}" 2>/dev/null || true
    fi
}

generate_password() {
    local length="${1:-20}"
    head -c 2048 /dev/urandom | LC_ALL=C tr -dc 'A-Za-z0-9' | head -c "${length}" || true
}

save_secret() {
    local name="$1"
    local value="$2"
    mkdir -p "${LC_SECRETS_DIR}"
    chmod 700 "${LC_SECRETS_DIR}"
    printf "%s" "${value}" > "${LC_SECRETS_DIR}/${name}"
    chmod 600 "${LC_SECRETS_DIR}/${name}"
    chown root:root "${LC_SECRETS_DIR}/${name}"
}

get_secret() {
    local name="$1"
    local file="${LC_SECRETS_DIR}/${name}"
    if [[ ! -f "${file}" ]]; then
        return 1
    fi
    cat "${file}"
}

get_or_create_secret() {
    local name="$1"
    local length="${2:-20}"
    if [[ -s "${LC_SECRETS_DIR}/${name}" ]]; then
        cat "${LC_SECRETS_DIR}/${name}"
    else
        local pass
        pass=$(generate_password "${length}")
        save_secret "${name}" "${pass}"
        printf "%s" "${pass}"
    fi
}

lc_make_secure_tmpdir() {
    local prefix="${1:-litecontrol-tmp}"
    local base_dir="/run"
    if [[ "${LC_TEST_MODE:-0}" == "1" || ! -d "${base_dir}" || ! -w "${base_dir}" ]]; then
        base_dir="${TMPDIR:-/tmp}"
    fi
    local tmp_dir
    tmp_dir="$(umask 077 && mktemp -d "${base_dir}/${prefix}.XXXXXX")"
    chmod 700 "${tmp_dir}"
    printf "%s" "${tmp_dir}"
}

lc_set_env_var() {
    local env_file="$1"
    local key="$2"
    local value="$3"

    [[ -f "${env_file}" && ! -L "${env_file}" ]] || return 1

    local env_dir tmp_file line found=0
    env_dir="$(dirname "${env_file}")"
    tmp_file="$(umask 077 && mktemp "${env_dir}/.env.tmp.XXXXXX")"

    while IFS= read -r line || [[ -n "${line}" ]]; do
        if [[ "${line}" =~ ^#?[[:space:]]*${key}= ]]; then
            if [[ "${found}" -eq 0 ]]; then
                printf "%s=%s\n" "${key}" "${value}" >> "${tmp_file}"
                found=1
            fi
        else
            printf "%s\n" "${line}" >> "${tmp_file}"
        fi
    done < "${env_file}"

    if [[ "${found}" -eq 0 ]]; then
        printf "%s=%s\n" "${key}" "${value}" >> "${tmp_file}"
    fi

    chmod 600 "${tmp_file}"
    if [[ "$(id -u)" -eq 0 ]] && id "${LC_USER}" >/dev/null 2>&1; then
        chown "${LC_USER}:${LC_GROUP}" "${tmp_file}" 2>/dev/null || true
    fi
    mv -f "${tmp_file}" "${env_file}"
}

lc_configure_redis_auth() {
    local redis_conf="${1:-/etc/redis/redis.conf}"
    local redis_pass
    redis_pass="$(get_or_create_secret "redis_password" 32)"

    if [[ ! -f "${redis_conf}" || -L "${redis_conf}" ]]; then
        log_warn "Redis config not found or is a symlink: ${redis_conf}"
        return 1
    fi

    if [[ ! -f "${redis_conf}.bak" ]]; then
        cp -a "${redis_conf}" "${redis_conf}.bak"
    fi

    local conf_dir tmp_conf line
    local set_bind=0 set_protected=0 set_supervised=0 set_requirepass=0
    conf_dir="$(dirname "${redis_conf}")"
    tmp_conf="$(umask 077 && mktemp "${conf_dir}/.redis.conf.tmp.XXXXXX")"

    while IFS= read -r line || [[ -n "${line}" ]]; do
        if [[ "${line}" =~ ^[[:space:]]*bind[[:space:]]+ ]]; then
            if [[ "${set_bind}" -eq 0 ]]; then
                printf "bind 127.0.0.1\n" >> "${tmp_conf}"
                set_bind=1
            fi
        elif [[ "${line}" =~ ^[[:space:]]*#?[[:space:]]*protected-mode[[:space:]]+ ]]; then
            if [[ "${set_protected}" -eq 0 ]]; then
                printf "protected-mode yes\n" >> "${tmp_conf}"
                set_protected=1
            fi
        elif [[ "${line}" =~ ^[[:space:]]*#?[[:space:]]*supervised[[:space:]]+ ]]; then
            if [[ "${set_supervised}" -eq 0 ]]; then
                printf "supervised systemd\n" >> "${tmp_conf}"
                set_supervised=1
            fi
        elif [[ "${line}" =~ ^[[:space:]]*#?[[:space:]]*requirepass[[:space:]]+ ]]; then
            if [[ "${set_requirepass}" -eq 0 ]]; then
                printf "requirepass %s\n" "${redis_pass}" >> "${tmp_conf}"
                set_requirepass=1
            fi
        else
            printf "%s\n" "${line}" >> "${tmp_conf}"
        fi
    done < "${redis_conf}"

    [[ "${set_bind}" -eq 0 ]] && printf "\nbind 127.0.0.1\n" >> "${tmp_conf}"
    [[ "${set_protected}" -eq 0 ]] && printf "protected-mode yes\n" >> "${tmp_conf}"
    [[ "${set_supervised}" -eq 0 ]] && printf "supervised systemd\n" >> "${tmp_conf}"
    [[ "${set_requirepass}" -eq 0 ]] && printf "requirepass %s\n" "${redis_pass}" >> "${tmp_conf}"

    mv -f "${tmp_conf}" "${redis_conf}"
    if [[ "$(id -u)" -eq 0 ]]; then
        if getent group redis >/dev/null 2>&1; then
            chown root:redis "${redis_conf}"
        else
            chown root:root "${redis_conf}"
        fi
    fi
    chmod 640 "${redis_conf}"
}

lc_harden_panel_permissions() {
    local panel_dir="${1:-${LC_PANEL_DIR}}"
    [[ -d "${panel_dir}" ]] || return 0

    if [[ "$(id -u)" -eq 0 ]] && id "${LC_USER}" >/dev/null 2>&1; then
        chown -R "${LC_USER}:${LC_GROUP}" "${panel_dir}"
    fi

    find "${panel_dir}" -type d -exec chmod 750 {} +
    find "${panel_dir}" -type f -exec chmod 640 {} +

    if [[ -f "${panel_dir}/artisan" ]]; then
        chmod 750 "${panel_dir}/artisan"
    fi
    if [[ -d "${panel_dir}/storage" ]]; then
        find "${panel_dir}/storage" -type d -exec chmod 770 {} +
        find "${panel_dir}/storage" -type f -exec chmod 660 {} +
    fi
    if [[ -d "${panel_dir}/bootstrap/cache" ]]; then
        find "${panel_dir}/bootstrap/cache" -type d -exec chmod 770 {} +
        find "${panel_dir}/bootstrap/cache" -type f -exec chmod 660 {} +
    fi
    if [[ -f "${panel_dir}/.env" && ! -L "${panel_dir}/.env" ]]; then
        if [[ "$(id -u)" -eq 0 ]] && id "${LC_USER}" >/dev/null 2>&1; then
            chown "${LC_USER}:${LC_GROUP}" "${panel_dir}/.env"
        fi
        chmod 600 "${panel_dir}/.env"
    fi
}

lc_download_verified_composer() {
    local dest_bin="${1:-${LC_BASE_DIR}/bin/composer.phar}"
    local php_bin
    php_bin="$(get_panel_php_bin)"

    local tmp_dir
    tmp_dir="$(lc_make_secure_tmpdir "lc-composer")"
    local tmp_phar="${tmp_dir}/composer.phar"
    local tmp_sum="${tmp_dir}/composer.phar.sha256sum"

    if ! curl -fsSL --connect-timeout 15 --max-time 60 -o "${tmp_phar}" https://getcomposer.org/download/latest-stable/composer.phar \
        || ! curl -fsSL --connect-timeout 15 --max-time 30 -o "${tmp_sum}" https://getcomposer.org/download/latest-stable/composer.phar.sha256sum; then
        rm -rf "${tmp_dir}"
        log_error "Failed to download Composer phar or its SHA-256 checksum."
        return 1
    fi

    local expected_sha actual_sha
    expected_sha="$(awk '{print $1}' "${tmp_sum}")"
    actual_sha="$(sha256sum "${tmp_phar}" | awk '{print $1}')"
    if [[ -z "${expected_sha}" || "${expected_sha}" != "${actual_sha}" ]]; then
        rm -rf "${tmp_dir}"
        log_error "Composer phar SHA-256 checksum mismatch!"
        return 1
    fi

    mkdir -p "$(dirname "${dest_bin}")"
    install -m 0755 -o root -g root "${tmp_phar}" "${dest_bin}"
    rm -rf "${tmp_dir}"

    if id "${LC_USER}" >/dev/null 2>&1; then
        su -s /bin/bash "${LC_USER}" -c "${php_bin} '${dest_bin}' --version --no-interaction" </dev/null >/dev/null 2>&1
    else
        "${php_bin}" "${dest_bin}" --version --no-interaction </dev/null >/dev/null 2>&1
    fi
}

get_panel_port() {
    local port="${LC_DEFAULT_PORT:-8090}"
    if [[ -s "${LC_CONF_DIR}/port" ]]; then
        port=$(tr -d ' \t\r\n' < "${LC_CONF_DIR}/port")
    fi
    printf "%s" "${port}"
}

get_server_ip() {
    local ip
    ip=$(hostname -I 2>/dev/null | awk '{print $1}')
    if [[ -z "${ip}" || "${ip}" == 10.* || "${ip}" == 172.* || "${ip}" == 192.168.* || "${ip}" == 127.* ]]; then
        local pub_ip
        pub_ip=$(curl -4 -fsSL --max-time 5 https://ifconfig.me 2>/dev/null || curl -4 -fsSL --max-time 5 https://api.ipify.org 2>/dev/null || true)
        if [[ -n "${pub_ip}" ]]; then
            ip="${pub_ip}"
        fi
    fi
    printf "%s" "${ip:-127.0.0.1}"
}

mark_module_installed() {
    local module_name="$1"
    mkdir -p "${LC_MODULES_DIR}"
    date -Iseconds > "${LC_MODULES_DIR}/${module_name}.installed"
}

mark_module_removed() {
    local module_name="$1"
    rm -f "${LC_MODULES_DIR}/${module_name}.installed"
}

is_module_installed() {
    local module_name="$1"
    if [[ ! -f "${LC_MODULES_DIR}/${module_name}.installed" ]]; then
        return 1
    fi
    if [[ "${module_name}" == "imunifyav" && "${LC_TEST_MODE:-0}" != "1" ]]; then
        local conf_path="${IMUNIFY_CONF_PATH:-/etc/sysconfig/imunify360/integration.conf}"
        [[ -f "${conf_path}" ]] || return 1
    fi
    return 0
}

# ------------------------------------------------------------------------------
# OpenLiteSpeed Atomic Config Validation & Auto-Rollback Guard
# Prevents panel self-lockout when editing httpd_config.conf or vhost configs.
# ------------------------------------------------------------------------------
ols_backup_config() {
    if [[ -f "${OLS_CONF}" ]]; then
        cp -a "${OLS_CONF}" "${OLS_CONF}.last_good"
    fi
}

ols_restore_config() {
    if [[ -f "${OLS_CONF}.last_good" ]]; then
        log_warn "Restoring last known good OpenLiteSpeed configuration..."
        cp -a "${OLS_CONF}.last_good" "${OLS_CONF}"
    fi
}

ols_test_config() {
    if [[ ! -x "${OLS_BIN}" ]]; then
        log_error "OpenLiteSpeed binary not found at ${OLS_BIN}"
        return 1
    fi
    local test_output
    if ! test_output=$("${OLS_BIN}" -t 2>&1); then
        export OLS_LAST_ERROR="${test_output}"
        log_error "OpenLiteSpeed configuration test failed: ${test_output}"
        return 1
    fi
    export OLS_LAST_ERROR=""
    return 0
}

ols_safe_reload() {
    if ! ols_test_config; then
        ols_restore_config
        return 1
    fi

    if "${OLS_CTRL}" status >/dev/null 2>&1; then
        "${OLS_CTRL}" reload >/dev/null 2>&1 || "${OLS_CTRL}" restart >/dev/null 2>&1
    else
        "${OLS_CTRL}" start >/dev/null 2>&1
    fi

    local ols_up=0
    local attempt
    for attempt in 1 2 3 4 5; do
        sleep 1
        if "${OLS_CTRL}" status >/dev/null 2>&1 || systemctl is-active --quiet lshttpd 2>/dev/null || systemctl is-active --quiet lsws 2>/dev/null; then
            ols_up=1
            break
        fi
    done

    if [[ "${ols_up}" -ne 1 ]]; then
        export OLS_LAST_ERROR="OpenLiteSpeed failed to stay running after reload"
        log_error "OpenLiteSpeed failed to stay running after reload. Triggering auto-rollback..."
        ols_restore_config
        "${OLS_CTRL}" restart >/dev/null 2>&1
        return 1
    fi

    # Update last_good snapshot now that config is verified healthy
    ols_backup_config
    return 0
}

# ------------------------------------------------------------------------------
# Out-of-Band Panel Nginx Atomic Config Validation & Auto-Rollback Guard
# Prevents panel lockout when updating panel port, SSL, or server blocks.
# ------------------------------------------------------------------------------
panel_backup_config() {
    if [[ -f "${PANEL_NGINX_CONF}" ]]; then
        cp -a "${PANEL_NGINX_CONF}" "${PANEL_NGINX_CONF}.last_good"
    fi
}

panel_restore_config() {
    if [[ -f "${PANEL_NGINX_CONF}.last_good" ]]; then
        log_warn "Restoring last known good Panel Nginx configuration..."
        cp -a "${PANEL_NGINX_CONF}.last_good" "${PANEL_NGINX_CONF}"
    fi
}

panel_test_config() {
    if [[ ! -x "${NGINX_BIN}" ]]; then
        log_error "Nginx binary not found at ${NGINX_BIN}"
        return 1
    fi
    local test_output
    if ! test_output=$("${NGINX_BIN}" -t -q -c "${PANEL_NGINX_CONF}" 2>&1); then
        log_error "Panel Nginx configuration test failed: ${test_output}"
        return 1
    fi
    return 0
}

panel_safe_reload() {
    if ! panel_test_config; then
        panel_restore_config
        return 1
    fi

    if [[ "${LC_TEST_MODE:-0}" == "1" ]]; then
        panel_backup_config
        return 0
    fi

    if systemctl is-active --quiet "${PANEL_SYSTEMD_SERVICE}"; then
        systemctl reload-or-restart "${PANEL_SYSTEMD_SERVICE}" >/dev/null 2>&1 || systemctl restart "${PANEL_SYSTEMD_SERVICE}" >/dev/null 2>&1
    else
        systemctl start "${PANEL_SYSTEMD_SERVICE}" >/dev/null 2>&1
    fi

    sleep 1
    if ! systemctl is-active --quiet "${PANEL_SYSTEMD_SERVICE}"; then
        log_error "Panel Nginx service failed to stay running after reload. Triggering auto-rollback..."
        panel_restore_config
        systemctl restart "${PANEL_SYSTEMD_SERVICE}" >/dev/null 2>&1
        return 1
    fi

    # Update last_good snapshot now that config is verified healthy
    panel_backup_config
    return 0
}

panel_queue_restart() {
    if [[ "${LC_TEST_MODE:-0}" == "1" ]]; then
        return 0
    fi

    if [[ -f "${LC_PANEL_DIR}/artisan" ]]; then
        local php_bin
        php_bin=$(get_panel_php_bin)
        su -s /bin/bash "${LC_USER}" -c "cd '${LC_PANEL_DIR}' && ${php_bin} artisan queue:restart" >/dev/null 2>&1 || true
    fi

    if ! systemctl restart "${PANEL_WORKER_SYSTEMD_SERVICE}" >/dev/null 2>&1; then
        log_error "Failed to restart ${PANEL_WORKER_SYSTEMD_SERVICE} service."
        return 1
    fi

    if ! systemctl is-active --quiet "${PANEL_WORKER_SYSTEMD_SERVICE}"; then
        log_error "Panel queue worker (${PANEL_WORKER_SYSTEMD_SERVICE}) is not active after restart."
        return 1
    fi

    return 0
}

get_panel_ip_access() {
    if [[ -s "${LC_CONF_DIR}/panel_ip_access" ]]; then
        tr -d ' \t\r\n' < "${LC_CONF_DIR}/panel_ip_access"
    elif [[ -s "${LC_CONF_DIR}/panel_domain" ]]; then
        printf "disabled"
    else
        printf "enabled"
    fi
}

apply_panel_ip_access_config() {
    local state="$1" # "enabled" or "disabled"
    mkdir -p "${LC_CONF_DIR}"
    printf "%s\n" "${state}" > "${LC_CONF_DIR}/panel_ip_access"
    chmod 644 "${LC_CONF_DIR}/panel_ip_access" 2>/dev/null || true

    [[ -f "${PANEL_NGINX_CONF}" ]] || return 0

    if ! grep -q "# BEGIN LITECONTROL IP ACCESS" "${PANEL_NGINX_CONF}"; then
        awk '
            /server_name[[:space:]]+_;/{
                print
                print ""
                print "        # BEGIN LITECONTROL IP ACCESS"
                print "        # END LITECONTROL IP ACCESS"
                next
            }
            { print }
        ' "${PANEL_NGINX_CONF}" > "${PANEL_NGINX_CONF}.tmp" && mv "${PANEL_NGINX_CONF}.tmp" "${PANEL_NGINX_CONF}"
    fi

    if [[ "${state}" == "disabled" ]]; then
        local panel_domain=""
        if [[ -s "${LC_CONF_DIR}/panel_domain" ]]; then
            panel_domain=$(tr -d ' \t\r\n' < "${LC_CONF_DIR}/panel_domain")
        fi

        if [[ -n "${panel_domain}" ]]; then
            awk -v dom="${panel_domain}" '
                /# BEGIN LITECONTROL IP ACCESS/{
                    print
                    print "        if ($host != \"" dom "\") {"
                    print "            return 444;"
                    print "        }"
                    skip=1
                    next
                }
                /# END LITECONTROL IP ACCESS/{
                    skip=0
                    print
                    next
                }
                !skip { print }
            ' "${PANEL_NGINX_CONF}" > "${PANEL_NGINX_CONF}.tmp" && mv "${PANEL_NGINX_CONF}.tmp" "${PANEL_NGINX_CONF}"
        else
            awk '
                /# BEGIN LITECONTROL IP ACCESS/{
                    print
                    print "        if ($remote_addr !~ ^(127\\.0\\.0\\.1|::1)$) {"
                    print "            return 444;"
                    print "        }"
                    skip=1
                    next
                }
                /# END LITECONTROL IP ACCESS/{
                    skip=0
                    print
                    next
                }
                !skip { print }
            ' "${PANEL_NGINX_CONF}" > "${PANEL_NGINX_CONF}.tmp" && mv "${PANEL_NGINX_CONF}.tmp" "${PANEL_NGINX_CONF}"
        fi
    else
        awk '
            /# BEGIN LITECONTROL IP ACCESS/{
                print
                skip=1
                next
            }
            /# END LITECONTROL IP ACCESS/{
                skip=0
                print
                next
            }
            !skip { print }
        ' "${PANEL_NGINX_CONF}" > "${PANEL_NGINX_CONF}.tmp" && mv "${PANEL_NGINX_CONF}.tmp" "${PANEL_NGINX_CONF}"
    fi
}

# ------------------------------------------------------------------------------
# OpenLiteSpeed Health Verification
# ------------------------------------------------------------------------------
verify_openlitespeed_health() {
    if [[ "${LC_TEST_MODE:-0}" == "1" ]]; then
        return 0
    fi

    local lswsctrl="/usr/local/lsws/bin/lswsctrl"

    if [[ ! -x "${lswsctrl}" ]]; then
        log_warn "OpenLiteSpeed binary missing at ${lswsctrl}. Attempting reinstall..."
        if ! (apt_update && apt_install --reinstall openlitespeed) || [[ ! -x "${lswsctrl}" ]]; then
            log_error "OpenLiteSpeed (lswsctrl) could not be restored. Run: apt-get update && apt-get install --reinstall -y openlitespeed"
            return 1
        fi
    fi

    if ! "${lswsctrl}" status >/dev/null 2>&1 && ! systemctl is-active --quiet lshttpd 2>/dev/null; then
        log_warn "OpenLiteSpeed is not running. Attempting to start lshttpd..."
        systemctl start lshttpd >/dev/null 2>&1 || "${lswsctrl}" start >/dev/null 2>&1 || true
        sleep 1
    fi

    if "${lswsctrl}" status >/dev/null 2>&1 || systemctl is-active --quiet lshttpd 2>/dev/null; then
        log_ok "OpenLiteSpeed (lswsctrl) is installed and running."
        return 0
    fi

    log_error "OpenLiteSpeed failed to start. Recent logs:"
    if [[ -f /usr/local/lsws/logs/error.log ]]; then
        tail -n 20 /usr/local/lsws/logs/error.log >&2 || true
    fi
    journalctl -u lshttpd -n 20 --no-pager >&2 2>/dev/null || true
    return 1
}


