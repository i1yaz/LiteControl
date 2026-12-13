#!/usr/bin/env bash
# ==============================================================================
# LiteControl CLI Command: `lc-cli vhost`
# Subcommands:
#   add <domain> <username> [php_ver] [doc_root]
#   remove <domain> [--delete-files]
#   php-switch <domain> <php_ver>
#   ssl <domain> <cert_file> <key_file>
#   list
# ==============================================================================

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/../../.." && pwd)"
# shellcheck source=../lib/common.sh
source "${SCRIPT_DIR}/../lib/common.sh"

VHOSTS_META_DIR="${LC_CONF_DIR}/vhosts"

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

validate_domain() {
    local domain="$1"
    if ! [[ "${domain}" =~ ^[a-zA-Z0-9]([a-zA-Z0-9-]*[a-zA-Z0-9])?(\.[a-zA-Z0-9]([a-zA-Z0-9-]*[a-zA-Z0-9])?)+$ ]]; then
        emit_error "Invalid domain name '${domain}'."
    fi
}

validate_docroot() {
    local doc_root="$1"
    local user="$2"
    local domain="$3"

    if [[ -z "${doc_root}" ]]; then
        emit_error "Document root cannot be empty."
    fi

    if [[ "${doc_root}" == *$'\n'* || "${doc_root}" == *$'\r'* || "${doc_root}" =~ [[:cntrl:]] ]]; then
        emit_error "Invalid document root: control characters or newlines are not allowed."
    fi

    if [[ "${doc_root}" =~ [\\\|\&\`\$\;] ]]; then
        emit_error "Invalid document root: disallowed metacharacters detected."
    fi

    local expected_base
    if [[ -n "${user}" ]]; then
        expected_base="${LC_HOME_ROOT}/${user}/${domain}/public_html"
        if [[ "${doc_root}" != "${expected_base}" && "${doc_root}" != "${expected_base}/"* ]]; then
            emit_error "Invalid document root '${doc_root}': must be under '${expected_base}'."
        fi
    else
        if ! [[ "${doc_root}" =~ ^${LC_HOME_ROOT}/[a-zA-Z0-9._-]+/${domain}/public_html(/.*)?$ ]]; then
            emit_error "Invalid document root '${doc_root}': must be under '${LC_HOME_ROOT}/<user>/${domain}/public_html'."
        fi
        expected_base="${doc_root%%/public_html*}/public_html"
    fi

    local rel="${doc_root#"${expected_base}"}"
    rel="${rel#/}"
    if [[ -n "${rel}" ]]; then
        if [[ "${rel}" == *"/" ]]; then
            emit_error "Invalid document root: trailing slash is not allowed."
        fi
        local IFS='/'
        local seg
        for seg in ${rel}; do
            if [[ -z "${seg}" || "${seg}" == "." || "${seg}" == ".." ]]; then
                emit_error "Invalid document root: traversal or empty path segments are not allowed."
            fi
            if ! [[ "${seg}" =~ ^[A-Za-z0-9._-]+$ ]]; then
                emit_error "Invalid document root segment '${seg}'."
            fi
        done
    fi
}

normalize_php_ver() {
    local raw="${1:-83}"
    raw="${raw#lsphp}"
    raw="${raw//./}"
    if ! [[ "${raw}" =~ ^(74|80|81|82|83|84|85|86)$ ]]; then
        emit_error "Unsupported PHP version '${1}'. Expected one of: 74, 80, 81, 82, 83, 84, 85, 86."
    fi
    printf "%s" "${raw}"
}

resolve_tpl_file() {
    if [[ -f "${LC_BASE_DIR}/templates/ols/user_vhconf.conf.tpl" ]]; then
        printf "%s" "${LC_BASE_DIR}/templates/ols/user_vhconf.conf.tpl"
    else
        printf "%s" "${REPO_ROOT}/templates/ols/user_vhconf.conf.tpl"
    fi
}

cmd_vhost_add() {
    local domain="${1:-}"
    local user="${2:-}"
    local raw_php="${3:-${LC_PHP_VER}}"
    local custom_docroot="${4:-}"

    validate_domain "${domain}"
    domain="${domain,,}"

    if [[ -z "${user}" ]]; then
        emit_error "Username is required: lc-cli vhost add <domain> <username> [php_ver] [doc_root]"
    fi

    local php_ver
    php_ver=$(normalize_php_ver "${raw_php}")

    if [[ -f "${VHOSTS_META_DIR}/${domain}.conf" || -d "${OLS_VHOSTS_DIR}/${domain}" ]]; then
        emit_error "VirtualHost for domain '${domain}' already exists."
    fi

    local home_dir="${LC_HOME_ROOT}/${user}"
    local domain_dir="${home_dir}/${domain}"
    local domain_dir_existed=false
    if [[ -d "${domain_dir}" ]]; then
        domain_dir_existed=true
    fi
    local doc_root="${custom_docroot:-${domain_dir}/public_html}"
    validate_docroot "${doc_root}" "${user}" "${domain}"
    local log_dir="${domain_dir}/logs"
    local vh_dir="${OLS_VHOSTS_DIR}/${domain}"
    local vh_conf="${vh_dir}/vhconf.conf"
    local vh_safe_name="${domain//[^a-zA-Z0-9_]/_}"

    mkdir -p "${VHOSTS_META_DIR}" "${doc_root}" "${log_dir}" "${vh_dir}"

    if [[ ! -f "${doc_root}/index.php" && ! -f "${doc_root}/index.html" ]]; then
        cat > "${doc_root}/index.php" <<EOF
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Welcome to ${domain}</title>
    <style>
        body { font-family: system-ui, sans-serif; background: #0f172a; color: #f8fafc; display: flex; align-items: center; justify-content: center; height: 100vh; margin: 0; }
        .card { background: #1e293b; border: 1px solid #334155; border-radius: 12px; padding: 2.5rem; text-align: center; max-width: 480px; }
        h1 { color: #38bdf8; margin-top: 0; }
        p { color: #94a3b8; }
    </style>
</head>
<body>
    <div class="card">
        <h1>${domain}</h1>
        <p>Website is active and powered by OpenLiteSpeed &amp; LiteControl (PHP <?= PHP_VERSION ?>).</p>
    </div>
</body>
</html>
EOF
    fi

    if [[ "${LC_TEST_MODE:-0}" != "1" ]]; then
        chown -R "${user}:${user}" "${home_dir}/${domain}" "${log_dir}" 2>/dev/null || true
        chmod 750 "${log_dir}"
        # Ensure directories are 755 and regular files are 644
        find "${home_dir}/${domain}" -type d -exec chmod 755 {} + 2>/dev/null || true
        find "${home_dir}/${domain}" -type f -exec chmod 644 {} + 2>/dev/null || true

        if command -v setfacl >/dev/null 2>&1; then
            setfacl -m u:nobody:x "${home_dir}" 2>/dev/null || true
            setfacl -m u:nobody:x "${home_dir}/${domain}" 2>/dev/null || true
            setfacl -R -m u:nobody:rX "${doc_root}" 2>/dev/null || true
            setfacl -m u:"${LC_USER}":r-x "${home_dir}" 2>/dev/null || true
            setfacl -m u:"${LC_USER}":r-x "${home_dir}/${domain}" 2>/dev/null || true
            setfacl -R -m u:"${LC_USER}":rwX "${doc_root}" 2>/dev/null || true
            setfacl -R -d -m u:"${LC_USER}":rwX "${doc_root}" 2>/dev/null || true

            # Clamp ACL mask so `ls -l` displays clean standard permissions (755 for dirs, 644 for files)
            # without confusing rwx display caused by default ACL mask calculation:
            find "${doc_root}" -type d -exec setfacl -m m::r-x,d:m::r-x {} + 2>/dev/null || true
            find "${doc_root}" -type f -exec setfacl -m m::r-- {} + 2>/dev/null || true
        fi
    fi

    local tpl_file
    tpl_file=$(resolve_tpl_file)
    local ssl_key="${LC_SSL_DIR}/privkey.pem"
    local ssl_cert="${LC_SSL_DIR}/fullchain.pem"

    TPL_DOC_ROOT="${doc_root}" \
    TPL_DOMAIN="${domain}" \
    TPL_ADMIN_EMAIL="admin@${domain}" \
    TPL_VH_LOG_DIR="${log_dir}" \
    TPL_PHP_HANDLER="${vh_safe_name}_php" \
    TPL_VH_NAME="${vh_safe_name}" \
    TPL_PHP_VERSION="lsphp${php_ver}" \
    TPL_SYS_USER="${user}" \
    TPL_SYS_GROUP="${user}" \
    TPL_SSL_KEY="${ssl_key}" \
    TPL_SSL_CERT="${ssl_cert}" \
    awk '
        function replace_all(str, needle, repl,    out, pos, nlen) {
            out = ""
            nlen = length(needle)
            while ((pos = index(str, needle)) > 0) {
                out = out substr(str, 1, pos - 1) repl
                str = substr(str, pos + nlen)
            }
            return out str
        }
        {
            line = $0
            line = replace_all(line, "__DOC_ROOT__", ENVIRON["TPL_DOC_ROOT"])
            line = replace_all(line, "__DOMAIN__", ENVIRON["TPL_DOMAIN"])
            line = replace_all(line, "__ADMIN_EMAIL__", ENVIRON["TPL_ADMIN_EMAIL"])
            line = replace_all(line, "__VH_LOG_DIR__", ENVIRON["TPL_VH_LOG_DIR"])
            line = replace_all(line, "__PHP_HANDLER__", ENVIRON["TPL_PHP_HANDLER"])
            line = replace_all(line, "__VH_NAME__", ENVIRON["TPL_VH_NAME"])
            line = replace_all(line, "__PHP_VERSION__", ENVIRON["TPL_PHP_VERSION"])
            line = replace_all(line, "__SYS_USER__", ENVIRON["TPL_SYS_USER"])
            line = replace_all(line, "__SYS_GROUP__", ENVIRON["TPL_SYS_GROUP"])
            line = replace_all(line, "__SSL_KEY__", ENVIRON["TPL_SSL_KEY"])
            line = replace_all(line, "__SSL_CERT__", ENVIRON["TPL_SSL_CERT"])
            print line
        }
    ' "${tpl_file}" > "${vh_conf}"

    # Update httpd_config.conf with atomic rollback safety
    ols_backup_config

    local vhost_block
    vhost_block=$(cat <<EOF
# VHOST_START:${domain}
virtualhost ${domain} {
  vhRoot                  ${home_dir}/${domain}
  configFile              conf/vhosts/${domain}/vhconf.conf
  allowSymbolLink         1
  enableScript            1
  restrained              1
  setUIDMode              2
}
# VHOST_END:${domain}
EOF
)

    awk -v block="${vhost_block}" -v dom="${domain}" '
        $1 == "map" && $2 == "Example" && $3 == "*" { next }
        /# END LITECONTROL VHOSTS$/ { print block }
        /# END LITECONTROL MAP_HTTP$/ {
            print "  # MAP_HTTP:" dom
            print "  map                     " dom " " dom ", www." dom
        }
        /# END LITECONTROL MAP_HTTPS$/ {
            print "  # MAP_HTTPS:" dom
            print "  map                     " dom " " dom ", www." dom
        }
        {
            if ($1 == "map") {
                sub(/[[:space:]]+# MAP_HTTPS?:[^[:space:]]+[[:space:]]*$/, "")
            }
            print
            if ($0 ~ /# END LITECONTROL MAP_HTTP$/ || $0 ~ /# END LITECONTROL MAP_HTTPS$/) {
                print "  map                     Example *"
            }
        }
    ' "${OLS_CONF}" > "${OLS_CONF}.tmp" && mv "${OLS_CONF}.tmp" "${OLS_CONF}"

    if ! ols_safe_reload; then
        rm -rf "${vh_dir}"
        if [[ "${domain_dir_existed}" == false ]]; then
            rm -rf "${domain_dir}"
        fi
        emit_error "Failed to reload OpenLiteSpeed after adding '${domain}'; configuration rolled back."
    fi

    cat > "${VHOSTS_META_DIR}/${domain}.conf" <<EOF
DOMAIN=${domain}
USERNAME=${user}
PHP_VER=${php_ver}
DOC_ROOT=${doc_root}
SSL_ENABLED=false
CREATED_AT=$(date -Iseconds)
EOF

    local data_json
    data_json=$(printf '{"domain":"%s","username":"%s","php_version":"%s","doc_root":"%s","ssl_enabled":false}' \
        "$(json_escape "${domain}")" \
        "$(json_escape "${user}")" \
        "${php_ver}" \
        "$(json_escape "${doc_root}")")

    emit_success "VirtualHost '${domain}' added and active." "${data_json}"
}

cmd_vhost_remove() {
    local domain="${1:-}"
    local flag="${2:-}"

    validate_domain "${domain}"
    domain="${domain,,}"

    if [[ ! -f "${VHOSTS_META_DIR}/${domain}.conf" && ! -d "${OLS_VHOSTS_DIR}/${domain}" ]]; then
        emit_error "VirtualHost '${domain}' does not exist."
    fi

    local doc_root=""
    local user=""
    if [[ -f "${VHOSTS_META_DIR}/${domain}.conf" ]]; then
        doc_root=$(awk -F= '/^DOC_ROOT=/{print $2}' "${VHOSTS_META_DIR}/${domain}.conf")
        user=$(awk -F= '/^USER=/{print $2}' "${VHOSTS_META_DIR}/${domain}.conf")
    fi

    ols_backup_config

    # Remove vhost block and listener maps for this domain from httpd_config.conf
    if [[ -f "${OLS_CONF}" ]]; then
        awk -v dom="${domain}" '
            $0 == "# VHOST_START:" dom { skip=1; next }
            $0 == "# VHOST_END:" dom { skip=0; next }
            index($0, "# MAP_HTTP:" dom) > 0 { next }
            index($0, "# MAP_HTTPS:" dom) > 0 { next }
            $1 == "map" && $2 == dom { next }
            !skip { print }
        ' "${OLS_CONF}" > "${OLS_CONF}.tmp" && mv "${OLS_CONF}.tmp" "${OLS_CONF}"
    fi

    rm -rf "${OLS_VHOSTS_DIR:?}/${domain}"

    if ! ols_safe_reload; then
        emit_error "Failed to reload OpenLiteSpeed after removing '${domain}'; rolled back."
    fi

    if [[ "${flag}" == "--delete-files" ]]; then
        if [[ -n "${doc_root}" && -d "${doc_root}" ]]; then
            rm -rf "${doc_root}"
        fi
        if [[ -n "${user}" && -d "${LC_HOME_ROOT}/${user}/${domain}" ]]; then
            rm -rf "${LC_HOME_ROOT}/${user}/${domain}"
        fi
    fi

    rm -f "${VHOSTS_META_DIR}/${domain}.conf"
    rm -f "${LC_CONF_DIR}/domains/${domain}.conf"

    # Clean up installed SSL certificates and acme.sh renewal entries
    if [[ -n "${LC_SSL_DIR:-}" && -d "${LC_SSL_DIR}/domains/${domain}" ]]; then
        rm -rf "${LC_SSL_DIR}/domains/${domain}"
    fi

    if [[ "${LC_TEST_MODE:-0}" != "1" ]]; then
        local acme_bin="${ACME_BIN:-/root/.acme.sh/acme.sh}"
        local acme_home
        acme_home="$(dirname "${acme_bin}")"
        if [[ -x "${acme_bin}" ]]; then
            "${acme_bin}" --remove -d "${domain}" --ecc >/dev/null 2>&1 || true
            "${acme_bin}" --remove -d "${domain}" >/dev/null 2>&1 || true
        fi
        rm -rf "${acme_home}/${domain}_ecc" "${acme_home}/${domain}"
    fi

    local data_json
    data_json=$(printf '{"domain":"%s","removed":true}' "$(json_escape "${domain}")")
    emit_success "VirtualHost '${domain}' removed." "${data_json}"
}

cmd_vhost_php_switch() {
    local domain="${1:-}"
    local raw_php="${2:-}"

    validate_domain "${domain}"
    domain="${domain,,}"
    local php_ver
    php_ver=$(normalize_php_ver "${raw_php}")

    local vh_conf="${OLS_VHOSTS_DIR}/${domain}/vhconf.conf"
    if [[ ! -f "${vh_conf}" ]]; then
        emit_error "VirtualHost config for '${domain}' not found at ${vh_conf}."
    fi

    if [[ "${LC_TEST_MODE:-0}" != "1" && ! -x "${OLS_DIR}/lsphp${php_ver}/bin/lsphp" ]]; then
        emit_error "PHP version lsphp${php_ver} is not installed. Install it first with 'lc-cli php install ${php_ver}'."
    fi

    cp -a "${vh_conf}" "${vh_conf}.bak"
    sed -i "s|/usr/local/lsws/lsphp[0-9]*/bin/lsphp|/usr/local/lsws/lsphp${php_ver}/bin/lsphp|g" "${vh_conf}"

    if ! ols_safe_reload; then
        mv "${vh_conf}.bak" "${vh_conf}"
        emit_error "Failed to switch PHP version for '${domain}'; rolled back."
    fi
    rm -f "${vh_conf}.bak"

    if [[ -f "${VHOSTS_META_DIR}/${domain}.conf" ]]; then
        sed -i "s/^PHP_VER=.*/PHP_VER=${php_ver}/" "${VHOSTS_META_DIR}/${domain}.conf"
    fi

    local data_json
    data_json=$(printf '{"domain":"%s","php_version":"%s"}' "$(json_escape "${domain}")" "${php_ver}")
    emit_success "Switched '${domain}' to PHP ${php_ver:0:1}.${php_ver:1:1} (lsphp${php_ver})." "${data_json}"
}

cmd_vhost_ssl() {
    local domain="${1:-}"
    local cert_file="${2:-}"
    local key_file="${3:-}"

    validate_domain "${domain}"
    domain="${domain,,}"

    local vh_conf="${OLS_VHOSTS_DIR}/${domain}/vhconf.conf"
    if [[ ! -f "${vh_conf}" ]]; then
        emit_error "VirtualHost config for '${domain}' not found."
    fi
    if [[ ! -f "${cert_file}" || ! -f "${key_file}" ]]; then
        emit_error "SSL certificate or private key file does not exist."
    fi

    cp -a "${vh_conf}" "${vh_conf}.bak"
    sed -i "s|^  keyFile .*|  keyFile                 ${key_file}|" "${vh_conf}"
    sed -i "s|^  certFile .*|  certFile                ${cert_file}|" "${vh_conf}"

    if ! ols_safe_reload; then
        mv "${vh_conf}.bak" "${vh_conf}"
        emit_error "OpenLiteSpeed rejected SSL configuration for '${domain}'; rolled back."
    fi
    rm -f "${vh_conf}.bak"

    if [[ -f "${VHOSTS_META_DIR}/${domain}.conf" ]]; then
        sed -i "s/^SSL_ENABLED=.*/SSL_ENABLED=true/" "${VHOSTS_META_DIR}/${domain}.conf"
    fi

    local data_json
    data_json=$(printf '{"domain":"%s","ssl_enabled":true,"cert_file":"%s"}' \
        "$(json_escape "${domain}")" \
        "$(json_escape "${cert_file}")")
    emit_success "SSL certificate updated for '${domain}'." "${data_json}"
}

cmd_vhost_docroot() {
    local domain="${1:-}"
    local new_docroot="${2:-}"

    validate_domain "${domain}"
    domain="${domain,,}"

    if [[ -z "${new_docroot}" ]]; then
        emit_error "New document root is required: lc-cli vhost docroot <domain> <new_docroot>"
    fi

    local vh_conf="${OLS_VHOSTS_DIR}/${domain}/vhconf.conf"
    if [[ ! -f "${vh_conf}" ]]; then
        emit_error "VirtualHost configuration for '${domain}' does not exist."
    fi

    local user=""
    if [[ -f "${VHOSTS_META_DIR}/${domain}.conf" ]]; then
        user=$(awk -F= '/^USERNAME=/{print $2}' "${VHOSTS_META_DIR}/${domain}.conf")
    fi

    validate_docroot "${new_docroot}" "${user}" "${domain}"

    mkdir -p "${new_docroot}"

    if [[ -n "${user}" && "${LC_TEST_MODE:-0}" != "1" ]]; then
        chown -R "${user}:${user}" "${new_docroot}" 2>/dev/null || true
        find "${new_docroot}" -type d -exec chmod 755 {} + 2>/dev/null || true
        find "${new_docroot}" -type f -exec chmod 644 {} + 2>/dev/null || true
        if command -v setfacl >/dev/null 2>&1; then
            setfacl -R -m u:nobody:rX "${new_docroot}" 2>/dev/null || true
            setfacl -R -m u:"${LC_USER}":rwX "${new_docroot}" 2>/dev/null || true
            setfacl -R -d -m u:"${LC_USER}":rwX "${new_docroot}" 2>/dev/null || true
            find "${new_docroot}" -type d -exec setfacl -m m::r-x,d:m::r-x {} + 2>/dev/null || true
            find "${new_docroot}" -type f -exec setfacl -m m::r-- {} + 2>/dev/null || true
        fi
    fi

    cp "${vh_conf}" "${vh_conf}.bak"
    NEW_DOC_ROOT="${new_docroot}" awk '
        /^[[:space:]]*docRoot[[:space:]]+/ {
            print "docRoot                   " ENVIRON["NEW_DOC_ROOT"]
            next
        }
        { print }
    ' "${vh_conf}" > "${vh_conf}.tmp" && mv "${vh_conf}.tmp" "${vh_conf}"

    if ! ols_safe_reload; then
        mv "${vh_conf}.bak" "${vh_conf}"
        ols_safe_reload || true
        emit_error "OpenLiteSpeed rejected document root change for '${domain}'; configuration rolled back."
    fi
    rm -f "${vh_conf}.bak"

    if [[ -f "${VHOSTS_META_DIR}/${domain}.conf" ]]; then
        NEW_DOC_ROOT="${new_docroot}" awk '
            /^DOC_ROOT=/ {
                print "DOC_ROOT=" ENVIRON["NEW_DOC_ROOT"]
                next
            }
            { print }
        ' "${VHOSTS_META_DIR}/${domain}.conf" > "${VHOSTS_META_DIR}/${domain}.conf.tmp" \
            && mv "${VHOSTS_META_DIR}/${domain}.conf.tmp" "${VHOSTS_META_DIR}/${domain}.conf"
    fi

    local data_json
    data_json=$(printf '{"domain":"%s","doc_root":"%s"}' \
        "$(json_escape "${domain}")" \
        "$(json_escape "${new_docroot}")")
    emit_success "Document root updated successfully for '${domain}'." "${data_json}"
}

cmd_vhost_list() {
    mkdir -p "${VHOSTS_META_DIR}"
    local items=""
    local sep=""

    for conf in "${VHOSTS_META_DIR}"/*.conf; do
        [[ -e "${conf}" ]] || continue
        local domain user php_ver doc_root ssl_enabled
        domain=$(awk -F= '/^DOMAIN=/{print $2}' "${conf}")
        user=$(awk -F= '/^USERNAME=/{print $2}' "${conf}")
        php_ver=$(awk -F= '/^PHP_VER=/{print $2}' "${conf}")
        doc_root=$(awk -F= '/^DOC_ROOT=/{print $2}' "${conf}")
        ssl_enabled=$(awk -F= '/^SSL_ENABLED=/{print $2}' "${conf}")
        [[ "${ssl_enabled}" == "true" ]] || ssl_enabled="false"

        items+="${sep}$(printf '{"domain":"%s","username":"%s","php_version":"%s","doc_root":"%s","ssl_enabled":%s}' \
            "$(json_escape "${domain}")" \
            "$(json_escape "${user}")" \
            "${php_ver:-83}" \
            "$(json_escape "${doc_root}")" \
            "${ssl_enabled}")"
        sep=","
    done

    local data_json="[${items}]"
    if [[ "${LC_JSON_OUTPUT:-0}" == "1" ]]; then
        json_response "success" "VirtualHost list retrieved." "${data_json}"
    else
        echo "${data_json}"
    fi
}

cmd_vhost_suspend() {
    local domain="${1:-}"
    validate_domain "${domain}"
    domain="${domain,,}"

    local vh_conf="${OLS_VHOSTS_DIR}/${domain}/vhconf.conf"
    if [[ ! -f "${vh_conf}" ]]; then
        emit_error "VirtualHost config for '${domain}' not found."
    fi

    cp -a "${vh_conf}" "${vh_conf}.bak"
    # Set allowBrowse to 0 in context / to suspend website
    sed -i -E '/context \/ \{/,/\}/ s/allowBrowse[[:space:]]+[0-9]+/allowBrowse             0/' "${vh_conf}"

    if ! ols_safe_reload; then
        mv "${vh_conf}.bak" "${vh_conf}"
        emit_error "Failed to suspend '${domain}'; rolled back."
    fi
    rm -f "${vh_conf}.bak"

    if [[ -f "${VHOSTS_META_DIR}/${domain}.conf" ]]; then
        sed -i "s/^STATUS=.*/STATUS=suspended/" "${VHOSTS_META_DIR}/${domain}.conf" 2>/dev/null || echo "STATUS=suspended" >> "${VHOSTS_META_DIR}/${domain}.conf"
    fi

    local data_json
    data_json=$(printf '{"domain":"%s","status":"suspended"}' "$(json_escape "${domain}")")
    emit_success "VirtualHost '${domain}' suspended." "${data_json}"
}

cmd_vhost_unsuspend() {
    local domain="${1:-}"
    validate_domain "${domain}"
    domain="${domain,,}"

    local vh_conf="${OLS_VHOSTS_DIR}/${domain}/vhconf.conf"
    if [[ ! -f "${vh_conf}" ]]; then
        emit_error "VirtualHost config for '${domain}' not found."
    fi

    cp -a "${vh_conf}" "${vh_conf}.bak"
    # Restore allowBrowse to 1 in context /
    sed -i -E '/context \/ \{/,/\}/ s/allowBrowse[[:space:]]+[0-9]+/allowBrowse             1/' "${vh_conf}"

    if ! ols_safe_reload; then
        mv "${vh_conf}.bak" "${vh_conf}"
        emit_error "Failed to unsuspend '${domain}'; rolled back."
    fi
    rm -f "${vh_conf}.bak"

    if [[ -f "${VHOSTS_META_DIR}/${domain}.conf" ]]; then
        sed -i "s/^STATUS=.*/STATUS=active/" "${VHOSTS_META_DIR}/${domain}.conf" 2>/dev/null || echo "STATUS=active" >> "${VHOSTS_META_DIR}/${domain}.conf"
    fi

    local data_json
    data_json=$(printf '{"domain":"%s","status":"active"}' "$(json_escape "${domain}")")
    emit_success "VirtualHost '${domain}' unsuspended." "${data_json}"
}

cmd_vhost_alias_add() {
    local domain="${1:-}"
    local alias="${2:-}"

    validate_domain "${domain}"
    validate_domain "${alias}"
    domain="${domain,,}"
    alias="${alias,,}"

    local vh_conf="${OLS_VHOSTS_DIR}/${domain}/vhconf.conf"
    if [[ ! -f "${vh_conf}" ]]; then
        emit_error "VirtualHost config for '${domain}' not found."
    fi

    cp -a "${vh_conf}" "${vh_conf}.bak"
    # Append alias to vhAliases in vhconf.conf
    sed -i -E "s|^vhAliases[[:space:]]+(.*)|vhAliases                 \1, ${alias}, www.${alias}|" "${vh_conf}"

    # Also map alias in httpd_config.conf
    ols_backup_config
    if [[ -f "${OLS_CONF}" ]]; then
        awk -v dom="${domain}" -v al="${alias}" '
            $1 == "map" && $2 == dom {
                sub(/[[:space:]]+# MAP_HTTPS?:[^[:space:]]+[[:space:]]*$/, "")
                print $0 ", " al ", www." al
                next
            }
            { print }
        ' "${OLS_CONF}" > "${OLS_CONF}.tmp" && mv "${OLS_CONF}.tmp" "${OLS_CONF}"
    fi

    if ! ols_safe_reload; then
        mv "${vh_conf}.bak" "${vh_conf}"
        ols_safe_reload || true
        emit_error "OpenLiteSpeed rejected alias addition for '${alias}'; rolled back."
    fi
    rm -f "${vh_conf}.bak"

    local data_json
    data_json=$(printf '{"domain":"%s","alias":"%s"}' "$(json_escape "${domain}")" "$(json_escape "${alias}")")
    emit_success "Domain alias '${alias}' registered for '${domain}'." "${data_json}"
}

cmd_vhost_conf_get() {
    local domain="${1:-}"
    validate_domain "${domain}"
    domain="${domain,,}"

    local vh_conf="${OLS_VHOSTS_DIR}/${domain}/vhconf.conf"
    if [[ ! -f "${vh_conf}" ]]; then
        emit_error "VirtualHost configuration for '${domain}' does not exist."
    fi

    local content
    content=$(cat "${vh_conf}")

    local data_json
    data_json=$(printf '{"domain":"%s","conf":"%s"}' \
        "$(json_escape "${domain}")" \
        "$(json_escape "${content}")")

    emit_success "Configuration retrieved for '${domain}'." "${data_json}"
}

cmd_vhost_conf_set() {
    local domain="${1:-}"
    local b64_content="${2:-}"
    validate_domain "${domain}"
    domain="${domain,,}"

    local vh_dir="${OLS_VHOSTS_DIR}/${domain}"
    local vh_conf="${vh_dir}/vhconf.conf"
    if [[ -L "${vh_dir}" || -L "${vh_conf}" ]]; then
        emit_error "Refusing to modify symlinked VirtualHost configuration for '${domain}'."
    fi
    if [[ ! -f "${vh_conf}" ]]; then
        emit_error "VirtualHost configuration for '${domain}' does not exist."
    fi

    # Stage decoded payload to a temp file so NUL bytes are preserved and detectable
    local tmp_conf
    tmp_conf=$(mktemp "${vh_dir}/.vhconf.staging.XXXXXX")
    # shellcheck disable=SC2064
    trap "rm -f '${tmp_conf}'" EXIT

    if [[ -n "${b64_content}" ]]; then
        if ! printf "%s" "${b64_content}" | base64 -d > "${tmp_conf}" 2>/dev/null; then
            emit_error "Invalid base64 configuration payload."
        fi
    elif [[ ! -t 0 ]]; then
        cat > "${tmp_conf}"
    fi

    if [[ ! -s "${tmp_conf}" ]]; then
        emit_error "No configuration content provided."
    fi

    # Reject NUL bytes in decoded configuration
    if ! LC_ALL=C tr -d '\0' < "${tmp_conf}" | cmp -s - "${tmp_conf}"; then
        emit_error "Configuration content must not contain NUL bytes."
    fi

    # Ensure trailing newline
    if [[ "$(tail -c 1 "${tmp_conf}" | wc -l)" -eq 0 ]]; then
        printf "\n" >> "${tmp_conf}"
    fi

    # Create backup for atomic test & rollback
    cp -a "${vh_conf}" "${vh_conf}.bak"
    cp "${tmp_conf}" "${vh_conf}"

    # Syntax test using OpenLiteSpeed binary
    local test_output=""
    if ! test_output=$("${OLS_BIN}" -t 2>&1); then
        # Rollback on syntax failure
        mv "${vh_conf}.bak" "${vh_conf}"
        emit_error "OpenLiteSpeed configuration test failed. Changes rolled back. Error: ${test_output}"
    fi

    # Reload OpenLiteSpeed safely
    if ! ols_safe_reload; then
        mv "${vh_conf}.bak" "${vh_conf}"
        ols_safe_reload || true
        emit_error "OpenLiteSpeed failed to reload configuration. Changes rolled back."
    fi

    rm -f "${vh_conf}.bak"

    local data_json
    data_json=$(printf '{"domain":"%s","status":"saved"}' "$(json_escape "${domain}")")
    emit_success "VirtualHost configuration for '${domain}' validated and applied." "${data_json}"
}

cmd_vhost_size() {
    local domain="${1:-}"
    validate_domain "${domain}"
    domain="${domain,,}"

    local user=""
    if [[ -f "${VHOSTS_META_DIR}/${domain}.conf" ]]; then
        user=$(awk -F= '/^USERNAME=/{print $2}' "${VHOSTS_META_DIR}/${domain}.conf")
    fi

    local target_dir="${LC_HOME_ROOT}/${user}/${domain}"
    if [[ -z "${user}" || ! -d "${target_dir}" ]]; then
        target_dir="${OLS_VHOSTS_DIR}/${domain}"
    fi

    local size_bytes=0
    if [[ -d "${target_dir}" ]]; then
        size_bytes=$(du -sb "${target_dir}" 2>/dev/null | awk '{print $1}')
        size_bytes="${size_bytes:-0}"
    fi

    local data_json
    data_json=$(printf '{"domain":"%s","size_bytes":%s}' "$(json_escape "${domain}")" "${size_bytes}")
    emit_success "Size calculated for '${domain}'." "${data_json}"
}

cmd_vhost_fix_permissions() {
    local target_domain="${1:-}"

    if command -v setfacl >/dev/null 2>&1; then
        for u_dir in "${LC_HOME_ROOT}"/*; do
            [[ -d "${u_dir}" ]] || continue
            local uname
            uname="$(basename "${u_dir}")"

            # 1. Home directory: 711, traverse-only for nobody & litecontrol (no group write)
            chmod 711 "${u_dir}" 2>/dev/null || true
            setfacl -m u:nobody:x "${u_dir}" 2>/dev/null || true
            setfacl -m u:"${LC_USER}":r-x "${u_dir}" 2>/dev/null || true
            setfacl -d -m u:"${LC_USER}":r-x "${u_dir}" 2>/dev/null || true

            for d_dir in "${u_dir}"/*; do
                [[ -d "${d_dir}" ]] || continue
                local dname
                dname="$(basename "${d_dir}")"

                if [[ "${dname}" == "logs" || "${dname}" == "backups" || "${dname}" == "tmp" ]]; then
                    continue
                fi

                if [[ -n "${target_domain}" && "${dname}" != "${target_domain}" ]]; then
                    continue
                fi

                # 2. Domain root directory: 755
                chown -R "${uname}:${uname}" "${d_dir}" 2>/dev/null || true
                chmod 755 "${d_dir}" 2>/dev/null || true
                setfacl -m u:nobody:x "${d_dir}" 2>/dev/null || true
                setfacl -m u:"${LC_USER}":r-x "${d_dir}" 2>/dev/null || true
                setfacl -d -m u:"${LC_USER}":r-x "${d_dir}" 2>/dev/null || true

                # 3. Inside website files & directories:
                #    - Directories strictly 755
                #    - Regular files strictly 644 (NO execute bit!)
                #    - rwX ACLs only grant X to folders, never to files
                find "${d_dir}" -type d -exec chmod 755 {} + 2>/dev/null || true
                find "${d_dir}" -type f -exec chmod 644 {} + 2>/dev/null || true
                if [[ -d "${d_dir}/logs" ]]; then
                    chmod 750 "${d_dir}/logs" 2>/dev/null || true
                fi

                setfacl -R -m u:nobody:rX "${d_dir}" 2>/dev/null || true
                setfacl -R -m u:"${LC_USER}":rwX "${d_dir}" 2>/dev/null || true
                setfacl -R -d -m u:"${LC_USER}":rwX "${d_dir}" 2>/dev/null || true

                # Clamp masks so `ls -l` shows clean 755 for dirs and 644 for files:
                find "${d_dir}" -type d -exec setfacl -m m::r-x,d:m::r-x {} + 2>/dev/null || true
                find "${d_dir}" -type f -exec setfacl -m m::r-- {} + 2>/dev/null || true
            done
        done
    fi

    emit_success "Permissions repaired for ${target_domain:-all domains} (755 directories, 644 files)."
}

SUBCOMMAND="${1:-}"
shift || true

case "${SUBCOMMAND}" in
    add)
        cmd_vhost_add "$@"
        ;;
    remove)
        cmd_vhost_remove "$@"
        ;;
    suspend)
        cmd_vhost_suspend "$@"
        ;;
    unsuspend)
        cmd_vhost_unsuspend "$@"
        ;;
    alias-add)
        cmd_vhost_alias_add "$@"
        ;;
    conf-get)
        cmd_vhost_conf_get "$@"
        ;;
    conf-set)
        cmd_vhost_conf_set "$@"
        ;;
    size)
        cmd_vhost_size "$@"
        ;;
    php-switch)
        cmd_vhost_php_switch "$@"
        ;;
    ssl)
        cmd_vhost_ssl "$@"
        ;;
    docroot)
        cmd_vhost_docroot "$@"
        ;;
    fix-permissions)
        cmd_vhost_fix_permissions "$@"
        ;;
    list)
        cmd_vhost_list
        ;;
    *)
        emit_error "Usage: lc-cli vhost <add|remove|suspend|unsuspend|alias-add|conf-get|conf-set|size|php-switch|ssl|docroot|fix-permissions|list> [args...]"
        ;;
esac

