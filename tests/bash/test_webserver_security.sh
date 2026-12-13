#!/usr/bin/env bash
# ==============================================================================
# LiteControl - WebServer Security Regression Tests (Audit Pass 07-webserver)
# Covers:
#   1. vhost.sh cmd_vhost_add & cmd_vhost_docroot doc_root validation (newlines, traversal, metachars)
#   2. vhost.sh cmd_vhost_conf_set symlink rejection & NUL-byte rejection & rollback
#   3. ssl.sh validate_domain tightening (reject consecutive dots, leading/trailing hyphens/dots)
# ==============================================================================

set -euo pipefail

TESTS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${TESTS_DIR}/../.." && pwd)"
VHOST_SH="${REPO_ROOT}/scripts/ubuntu/commands/vhost.sh"
SSL_SH="${REPO_ROOT}/scripts/ubuntu/commands/ssl.sh"

ASSERTIONS=0
FAILURES=0

assert_nonzero() {
    local rc="$1"
    local msg="$2"
    ASSERTIONS=$((ASSERTIONS + 1))
    if [[ "${rc}" -eq 0 ]]; then
        echo "  [FAIL] ${msg}: expected non-zero exit code, got 0"
        FAILURES=$((FAILURES + 1))
    else
        echo "  [OK]   ${msg} (exit=${rc})"
    fi
}

assert_zero() {
    local rc="$1"
    local msg="$2"
    ASSERTIONS=$((ASSERTIONS + 1))
    if [[ "${rc}" -ne 0 ]]; then
        echo "  [FAIL] ${msg}: expected exit code 0, got ${rc}"
        FAILURES=$((FAILURES + 1))
    else
        echo "  [OK]   ${msg}"
    fi
}

assert_contains() {
    local haystack="$1"
    local needle="$2"
    local msg="$3"
    ASSERTIONS=$((ASSERTIONS + 1))
    if [[ "${haystack}" != *"${needle}"* ]]; then
        echo "  [FAIL] ${msg}: expected output to contain '${needle}'. Actual: ${haystack}"
        FAILURES=$((FAILURES + 1))
    else
        echo "  [OK]   ${msg}"
    fi
}

SANDBOX_DIR="$(mktemp -d 2>/dev/null || mktemp -d -t 'lc_sec_07')"
trap 'rm -rf "${SANDBOX_DIR}"' EXIT

export LC_BASE_DIR="${SANDBOX_DIR}/usr/local/litecontrol"
export LC_CONF_DIR="${SANDBOX_DIR}/etc/litecontrol"
export LC_SSL_DIR="${SANDBOX_DIR}/etc/litecontrol/ssl"
export LC_LOG_DIR="${SANDBOX_DIR}/var/log/litecontrol"
export LC_HOME_ROOT="${SANDBOX_DIR}/home"
export OLS_DIR="${SANDBOX_DIR}/usr/local/lsws"
export OLS_VHOSTS_DIR="${OLS_DIR}/conf/vhosts"
export OLS_CONF="${OLS_DIR}/conf/httpd_config.conf"
export OLS_BIN="${SANDBOX_DIR}/mock_lshttpd"
export OLS_CTRL="${SANDBOX_DIR}/mock_lswsctrl"
export LC_TEST_MODE="1"
export LC_JSON_OUTPUT="1"

mkdir -p "${LC_CONF_DIR}/vhosts" "${LC_SSL_DIR}" "${LC_LOG_DIR}" "${LC_HOME_ROOT}/alice" "${OLS_VHOSTS_DIR}" "${OLS_DIR}/conf"
cat > "${OLS_CONF}" <<'EOF'
# END LITECONTROL VHOSTS
# END LITECONTROL MAP_HTTP
# END LITECONTROL MAP_HTTPS
EOF

cat > "${OLS_BIN}" <<'EOF'
#!/usr/bin/env bash
exit 0
EOF
cat > "${OLS_CTRL}" <<'EOF'
#!/usr/bin/env bash
exit 0
EOF
chmod +x "${OLS_BIN}" "${OLS_CTRL}"

echo "=== 1. vhost.sh cmd_vhost_add doc_root validation ==="

set +e
out=$(bash "${VHOST_SH}" add poc-nl.test alice 83 "${LC_HOME_ROOT}/alice/poc-nl.test/public_html/foo"$'\n'"docRoot /" 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "vhost add rejects newline injection in doc_root"

set +e
out=$(bash "${VHOST_SH}" add poc-trav.test alice 83 "${LC_HOME_ROOT}/alice/poc-trav.test/public_html/../../etc" 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "vhost add rejects '..' traversal in doc_root"

set +e
out=$(bash "${VHOST_SH}" add poc-out.test alice 83 "/etc" 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "vhost add rejects doc_root outside tenant public_html"

set +e
out=$(bash "${VHOST_SH}" add poc-pipe.test alice 83 "${LC_HOME_ROOT}/alice/poc-pipe.test/public_html/foo|id" 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "vhost add rejects pipe metacharacter in doc_root"

set +e
out=$(bash "${VHOST_SH}" add valid.test alice 83 "${LC_HOME_ROOT}/alice/valid.test/public_html/app/public" 2>&1)
rc=$?
set -e
assert_zero "${rc}" "vhost add accepts valid nested doc_root"
assert_contains "$(cat "${OLS_VHOSTS_DIR}/valid.test/vhconf.conf")" "${LC_HOME_ROOT}/alice/valid.test/public_html/app/public" "vhconf.conf contains valid nested doc_root"

echo "=== 2. vhost.sh cmd_vhost_docroot validation ==="

set +e
out=$(bash "${VHOST_SH}" docroot valid.test "${LC_HOME_ROOT}/alice/valid.test/public_html/foo"$'\n'"docRoot /" 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "vhost docroot rejects newline injection"

set +e
out=$(bash "${VHOST_SH}" docroot valid.test "${LC_HOME_ROOT}/alice/valid.test/public_html/../../etc" 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "vhost docroot rejects traversal"

set +e
out=$(bash "${VHOST_SH}" docroot valid.test "${LC_HOME_ROOT}/alice/valid.test/public_html/public" 2>&1)
rc=$?
set -e
assert_zero "${rc}" "vhost docroot accepts valid nested doc_root"

echo "=== 3. vhost.sh cmd_vhost_conf_set symlink & NUL-byte protection ==="

nul_b64=$(printf 'docRoot /tmp\x00evil\n' | base64 -w 0)
set +e
out=$(bash "${VHOST_SH}" conf-set valid.test "${nul_b64}" 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "vhost conf-set rejects NUL bytes"

mkdir -p "${OLS_VHOSTS_DIR}/symlink.test"
echo "secret" > "${SANDBOX_DIR}/outside.conf"
ln -s "${SANDBOX_DIR}/outside.conf" "${OLS_VHOSTS_DIR}/symlink.test/vhconf.conf"
valid_b64=$(printf 'vhDomain symlink.test\n' | base64 -w 0)
set +e
out=$(bash "${VHOST_SH}" conf-set symlink.test "${valid_b64}" 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "vhost conf-set rejects symlinked vhconf.conf"

echo "=== 4. ssl.sh validate_domain hardening ==="

for bad_dom in "a..b.com" "-bad.com" "bad-.com" ".bad.com" "bad.com."; do
    set +e
    out=$(bash "${SSL_SH}" issue "${bad_dom}" "/tmp" 2>&1)
    rc=$?
    set -e
    assert_nonzero "${rc}" "ssl.sh rejects invalid domain '${bad_dom}'"
done

echo ""
echo "WebServer security bash tests: ${ASSERTIONS} assertions, ${FAILURES} failures."
[[ "${FAILURES}" -eq 0 ]]
