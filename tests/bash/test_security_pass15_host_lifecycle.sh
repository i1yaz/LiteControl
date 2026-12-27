#!/usr/bin/env bash
# ==============================================================================
# LiteControl Security Regression Suite — Pass 15 (15-host-lifecycle)
# Verifies all 9 findings from misc/litecontrol-security/domains/15-host-lifecycle.md
# ==============================================================================

set -euo pipefail

TESTS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${TESTS_DIR}/../.." && pwd)"

ASSERTIONS=0
FAILURES=0

assert_eq() {
    local expected="$1"
    local actual="$2"
    local msg="$3"
    ASSERTIONS=$((ASSERTIONS + 1))
    if [[ "${expected}" == "${actual}" ]]; then
        echo "  [OK]   ${msg}"
    else
        echo "  [FAIL] ${msg}: expected '${expected}', got '${actual}'"
        FAILURES=$((FAILURES + 1))
    fi
}

assert_contains() {
    local haystack="$1"
    local needle="$2"
    local msg="$3"
    ASSERTIONS=$((ASSERTIONS + 1))
    if [[ "${haystack}" == *"${needle}"* ]]; then
        echo "  [OK]   ${msg}"
    else
        echo "  [FAIL] ${msg}: expected to find '${needle}'"
        FAILURES=$((FAILURES + 1))
    fi
}

assert_not_contains() {
    local haystack="$1"
    local needle="$2"
    local msg="$3"
    ASSERTIONS=$((ASSERTIONS + 1))
    if [[ "${haystack}" == *"${needle}"* ]]; then
        echo "  [FAIL] ${msg}: unexpectedly found '${needle}'"
        FAILURES=$((FAILURES + 1))
    else
        echo "  [OK]   ${msg}"
    fi
}

assert_zero() {
    local rc="$1"
    local msg="$2"
    assert_eq "0" "${rc}" "${msg}"
}

assert_nonzero() {
    local rc="$1"
    local msg="$2"
    ASSERTIONS=$((ASSERTIONS + 1))
    if [[ "${rc}" -ne 0 ]]; then
        echo "  [OK]   ${msg} (exit=${rc})"
    else
        echo "  [FAIL] ${msg}: expected non-zero exit code, got 0"
        FAILURES=$((FAILURES + 1))
    fi
}

echo "=== 1. Syntax check (bash -n) on all modified lifecycle scripts ==="
SCRIPTS_TO_CHECK=(
    "install.sh"
    "litecontrol_upgrade.sh"
    "scripts/ubuntu/lib/common.sh"
    "scripts/ubuntu/core/03-redis.sh"
    "scripts/ubuntu/core/04-openlitespeed.sh"
    "scripts/ubuntu/core/05-php.sh"
    "scripts/ubuntu/core/06-phpmyadmin.sh"
    "scripts/ubuntu/core/07-ssl-firewall.sh"
    "scripts/ubuntu/core/08-panel-setup.sh"
    "scripts/ubuntu/modules/ftp.sh"
    "scripts/ubuntu/modules/dns.sh"
    "scripts/ubuntu/modules/mail.sh"
    "scripts/ubuntu/modules/imunifyav.sh"
    "scripts/ubuntu/imunify/admins.sh"
    "scripts/ubuntu/imunify/db_info.sh"
    "scripts/ubuntu/imunify/domains.sh"
    "scripts/ubuntu/imunify/packages.sh"
    "scripts/ubuntu/imunify/panel_info.sh"
    "scripts/ubuntu/imunify/resellers.sh"
    "scripts/ubuntu/imunify/users.sh"
)
for rel in "${SCRIPTS_TO_CHECK[@]}"; do
    rc=0
    bash -n "${REPO_ROOT}/${rel}" 2>/dev/null || rc=$?
    assert_zero "${rc}" "bash -n ${rel}"
done

echo "=== 2. Finding 1: Redis requirepass + .env REDIS_PASSWORD ==="
redis_sh="$(cat "${REPO_ROOT}/scripts/ubuntu/core/03-redis.sh")"
common_sh="$(cat "${REPO_ROOT}/scripts/ubuntu/lib/common.sh")"
panel_setup_sh="$(cat "${REPO_ROOT}/scripts/ubuntu/core/08-panel-setup.sh")"
upgrade_sh="$(cat "${REPO_ROOT}/litecontrol_upgrade.sh")"

assert_contains "${redis_sh}${common_sh}" "redis_password" "Redis setup uses redis_password secret"
assert_contains "${redis_sh}${common_sh}" "requirepass" "Redis setup configures requirepass"
assert_contains "${redis_sh}${common_sh}" "chmod 640" "Redis setup locks redis.conf to 0640"
assert_contains "${panel_setup_sh}" "REDIS_PASSWORD" "08-panel-setup.sh sets REDIS_PASSWORD in .env"
assert_contains "${upgrade_sh}" "REDIS_PASSWORD" "litecontrol_upgrade.sh reconciles REDIS_PASSWORD in .env"

echo "=== 3. Finding 2: Symlink-safe tenant home permission reconciliation ==="
SANDBOX_DIR="$(mktemp -d 2>/dev/null || mktemp -d -t 'lc_p15_test')"
trap 'rm -rf "${SANDBOX_DIR}"' EXIT

mkdir -p "${SANDBOX_DIR}/etc/litecontrol/users" \
         "${SANDBOX_DIR}/home/alice/alice.test" \
         "${SANDBOX_DIR}/secret_target"
printf "USERNAME=alice\n" > "${SANDBOX_DIR}/etc/litecontrol/users/alice.conf"
chmod 700 "${SANDBOX_DIR}/secret_target"

# Only run symlink test when symlinks are supported (Linux / enabled Windows)
if ln -s "${SANDBOX_DIR}/secret_target" "${SANDBOX_DIR}/home/alice/alice.test/public_html" 2>/dev/null; then
    rc=0
    out=$(
        export LC_TEST_MODE=1
        export LC_CONF_DIR="${SANDBOX_DIR}/etc/litecontrol"
        export LC_HOME_ROOT="${SANDBOX_DIR}/home"
        export LC_LOG_DIR="${SANDBOX_DIR}/log"
        mkdir -p "${LC_LOG_DIR}"
        source "${REPO_ROOT}/scripts/ubuntu/lib/common.sh"
        source "${REPO_ROOT}/litecontrol_upgrade.sh"
        if declare -f reconcile_tenant_home_permissions >/dev/null 2>&1; then
            reconcile_tenant_home_permissions 2>&1
            echo "RECONCILE_RAN"
        else
            echo "MISSING_FUNCTION"
            exit 1
        fi
    ) || rc=$?
    assert_zero "${rc}" "reconcile_tenant_home_permissions exists and succeeds safely"
    assert_contains "${out}" "RECONCILE_RAN" "reconcile_tenant_home_permissions actually executed"
    assert_contains "${out}" "Skipping symlinked directory" "reconcile_tenant_home_permissions logs warning and skips symlinked public_html"
    if command -v stat >/dev/null 2>&1 && [[ "$(uname -s)" == "Linux" ]]; then
        target_mode="$(stat -c '%a' "${SANDBOX_DIR}/secret_target")"
        assert_eq "700" "${target_mode}" "symlink target permissions remain 700 (untouched)"
    fi
else
    # Fallback static assertion on environments where symlinks cannot be created
    assert_contains "${upgrade_sh}" "reconcile_tenant_home_permissions" "litecontrol_upgrade.sh defines reconcile_tenant_home_permissions"
    assert_contains "${upgrade_sh}" "O_NOFOLLOW" "litecontrol_upgrade.sh uses O_NOFOLLOW for directory reconciliation"
fi

echo "=== 4. Finding 3: Panel .env & Pure-FTPd mysql.conf permissions ==="
assert_not_contains "${panel_setup_sh}" 'chmod -R 755 "${LC_PANEL_DIR}"' "08-panel-setup.sh does not chmod -R 755 LC_PANEL_DIR"
assert_not_contains "${upgrade_sh}" 'chmod -R 755 "${LC_PANEL_DIR}"' "litecontrol_upgrade.sh does not chmod -R 755 LC_PANEL_DIR"
assert_contains "${common_sh}${panel_setup_sh}" "chmod 600" "Panel .env is locked to 0600"

ftp_sh="$(cat "${REPO_ROOT}/scripts/ubuntu/modules/ftp.sh")"
assert_contains "${ftp_sh}" "umask 077" "ftp.sh writes mysql.conf under umask 077"
assert_contains "${ftp_sh}" "chmod 600" "ftp.sh sets chmod 600 on mysql.conf"

echo "=== 5. Finding 4: ImunifyAV resolvers drop privileges & pin PHP ==="
for im_script in admins db_info domains packages panel_info resellers users; do
    im_content="$(cat "${REPO_ROOT}/scripts/ubuntu/imunify/${im_script}.sh")"
    assert_contains "${im_content}" "runuser -u litecontrol" "imunify/${im_script}.sh drops privileges via runuser -u litecontrol"
    assert_not_contains "${im_content}" "exec php " "imunify/${im_script}.sh does not invoke bare 'exec php'"
done

echo "=== 6. Finding 6: No predictable /tmp downloads & verified artifacts ==="
php05_sh="$(cat "${REPO_ROOT}/scripts/ubuntu/core/05-php.sh")"
ols04_sh="$(cat "${REPO_ROOT}/scripts/ubuntu/core/04-openlitespeed.sh")"
pma06_sh="$(cat "${REPO_ROOT}/scripts/ubuntu/core/06-phpmyadmin.sh")"
ssl07_sh="$(cat "${REPO_ROOT}/scripts/ubuntu/core/07-ssl-firewall.sh")"
install_sh="$(cat "${REPO_ROOT}/install.sh")"

assert_contains "${common_sh}" "lc_make_secure_tmpdir" "common.sh defines lc_make_secure_tmpdir"
assert_not_contains "${php05_sh}" "/tmp/debsuryorg-archive-keyring.deb" "05-php.sh removes predictable /tmp/debsuryorg-archive-keyring.deb"
assert_not_contains "${php05_sh}" "/tmp/composer-setup.php" "05-php.sh removes predictable /tmp/composer-setup.php"
assert_not_contains "${ols04_sh}" "/tmp/openlitespeed-repo.sh" "04-openlitespeed.sh removes predictable /tmp/openlitespeed-repo.sh"
assert_not_contains "${pma06_sh}" "/tmp/phpmyadmin.tar.gz" "06-phpmyadmin.sh removes predictable /tmp/phpmyadmin.tar.gz"
assert_contains "${pma06_sh}" "sha256sum" "06-phpmyadmin.sh verifies SHA-256 checksum"
assert_not_contains "${ssl07_sh}" "https://get.acme.sh | sh" "07-ssl-firewall.sh does not pipe get.acme.sh directly to sh"
assert_not_contains "${upgrade_sh}" "COMPOSER_ALLOW_SUPERUSER=1" "litecontrol_upgrade.sh does not run Composer as root"
assert_not_contains "${panel_setup_sh}" "COMPOSER_ALLOW_SUPERUSER=1" "08-panel-setup.sh does not run Composer as root"

echo "=== 7. Finding 7: OpenLiteSpeed symlink ownership checks ==="
ols_tpl="$(cat "${REPO_ROOT}/templates/ols/httpd_config.conf.tpl")"
assert_not_contains "${ols_tpl}" "followSymbolLink        1" "httpd_config.conf.tpl does not set followSymbolLink 1"
assert_contains "${ols_tpl}" "followSymbolLink        2" "httpd_config.conf.tpl sets followSymbolLink 2"
assert_not_contains "${ols_tpl}" "checkSymbolLink         0" "httpd_config.conf.tpl does not set checkSymbolLink 0"
assert_contains "${ols_tpl}" "checkSymbolLink         1" "httpd_config.conf.tpl sets checkSymbolLink 1"

echo "=== 8. Finding 8: No hardcoded 'secret' fallback & no argv password leaks ==="
dns_sh="$(cat "${REPO_ROOT}/scripts/ubuntu/modules/dns.sh")"
mail_sh="$(cat "${REPO_ROOT}/scripts/ubuntu/modules/mail.sh")"
assert_not_contains "${ftp_sh}" '|| echo "secret"' "ftp.sh has no hardcoded 'secret' fallback"
assert_not_contains "${dns_sh}" '|| echo "secret"' "dns.sh has no hardcoded 'secret' fallback"
assert_not_contains "${mail_sh}" '|| echo "secret"' "mail.sh has no hardcoded 'secret' fallback"
assert_not_contains "${dns_sh}" 'mysql -u root -p' "dns.sh has no mysql -u root -p in argv"
assert_not_contains "${ols04_sh}" 'htpasswd.php" "${ols_pass}"' "04-openlitespeed.sh does not pass ols_pass in argv"

# Functional fail-fast test when mysql_panel_password is missing
for mod in ftp dns mail; do
    rc=0
    LC_TEST_MODE=1 \
    LC_CONF_DIR="${SANDBOX_DIR}/missing_secret_etc" \
    LC_SECRETS_DIR="${SANDBOX_DIR}/missing_secret_etc/secrets" \
    LC_LOG_DIR="${SANDBOX_DIR}/log" \
    PUREFTPD_CONF_DIR="${SANDBOX_DIR}/etc/pure-ftpd" \
    PDNS_CONF_DIR="${SANDBOX_DIR}/etc/powerdns" \
    POSTFIX_CONF_DIR="${SANDBOX_DIR}/etc/postfix" \
    DOVECOT_CONF_DIR="${SANDBOX_DIR}/etc/dovecot" \
    bash "${REPO_ROOT}/scripts/ubuntu/modules/${mod}.sh" install >/dev/null 2>&1 || rc=$?
    assert_nonzero "${rc}" "${mod}.sh fails fast when mysql_panel_password secret is missing"
done

echo "=== 9. Finding 9: ImunifyAV log permissions & systemd Redis unit ordering ==="
imunify_mod_sh="$(cat "${REPO_ROOT}/scripts/ubuntu/modules/imunifyav.sh")"
php_svc="$(cat "${REPO_ROOT}/templates/system/litecontrol-php.service")"
worker_svc="$(cat "${REPO_ROOT}/templates/system/litecontrol-worker.service")"

assert_not_contains "${imunify_mod_sh}" 'chmod 0755 "${log_dir}"' "imunifyav.sh does not weaken /var/log/litecontrol to 0755"
assert_not_contains "${imunify_mod_sh}" 'chown "${LC_USER}:${LC_GROUP}" "${IMUNIFY_INSTALL_LOG}"' "imunifyav.sh does not chown install log to litecontrol"
assert_contains "${php_svc}" "redis-server.service redis.service" "litecontrol-php.service orders after both redis-server.service and redis.service"
assert_contains "${worker_svc}" "redis-server.service redis.service" "litecontrol-worker.service orders after both redis-server.service and redis.service"

echo ""
echo "Pass 15 security assertions: ${ASSERTIONS}, failures: ${FAILURES}"
if [[ "${FAILURES}" -gt 0 ]]; then
    exit 1
fi
exit 0
