#!/usr/bin/env bash
# ==============================================================================
# LiteControl - ServerOps Security Regression Tests (Audit Pass 06-serverops)
# Covers:
#   1. Finding 1: cmd_server_logs domain validation, symlink & traversal protection
#   2. Finding 2: cmd_server_webadmin_enable newline / UFW argument injection
# ==============================================================================

set -euo pipefail

TESTS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${TESTS_DIR}/../.." && pwd)"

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

assert_not_contains() {
    local haystack="$1"
    local needle="$2"
    local msg="$3"
    ASSERTIONS=$((ASSERTIONS + 1))
    if [[ "${haystack}" == *"${needle}"* ]]; then
        echo "  [FAIL] ${msg}: expected output NOT to contain '${needle}'. Actual: ${haystack}"
        FAILURES=$((FAILURES + 1))
    else
        echo "  [OK]   ${msg}"
    fi
}

assert_eq() {
    local expected="$1"
    local actual="$2"
    local msg="$3"
    ASSERTIONS=$((ASSERTIONS + 1))
    if [[ "${expected}" != "${actual}" ]]; then
        echo "  [FAIL] ${msg}: expected '${expected}', got '${actual}'"
        FAILURES=$((FAILURES + 1))
    else
        echo "  [OK]   ${msg}"
    fi
}

SANDBOX_DIR="$(mktemp -d 2>/dev/null || mktemp -d -t 'lc_sec_06')"
trap 'rm -rf "${SANDBOX_DIR}"' EXIT

export LC_BASE_DIR="${SANDBOX_DIR}/usr/local/litecontrol"
export LC_CONF_DIR="${SANDBOX_DIR}/etc/litecontrol"
export LC_LOG_DIR="${SANDBOX_DIR}/var/log/litecontrol"
export LC_HOME_ROOT="${SANDBOX_DIR}/home"
export OLS_DIR="${SANDBOX_DIR}/usr/local/lsws"
export OLS_CONF="${OLS_DIR}/conf/httpd_config.conf"
export OLS_BIN="${SANDBOX_DIR}/mock_lshttpd"
export OLS_CTRL="${SANDBOX_DIR}/mock_lswsctrl"
export LC_TEST_MODE="1"
export LC_JSON_OUTPUT="1"
export LC_GO_CLI_BIN="${LC_GO_CLI_BIN:-${SANDBOX_DIR}/lc-cli-go}"

mkdir -p "${LC_CONF_DIR}/vhosts" "${LC_LOG_DIR}" "${LC_HOME_ROOT}" "${OLS_DIR}/admin/conf" "${OLS_DIR}/logs" "${OLS_DIR}/conf"
: > "${OLS_CONF}"

cat > "${OLS_BIN}" <<'EOF'
#!/usr/bin/env bash
exit 0
EOF
cat > "${OLS_CTRL}" <<'EOF'
#!/usr/bin/env bash
exit 0
EOF
chmod +x "${OLS_BIN}" "${OLS_CTRL}"

# Build Go CLI binary if not pre-built by caller
if [[ ! -x "${LC_GO_CLI_BIN}" ]]; then
    go_bin="$(command -v go 2>/dev/null || true)"
    if [[ -z "${go_bin}" && -x /usr/local/go/bin/go ]]; then
        go_bin="/usr/local/go/bin/go"
    fi
    if [[ -z "${go_bin}" ]]; then
        echo "ERROR: go toolchain (or pre-built LC_GO_CLI_BIN) is required to run test_serverops_security.sh" >&2
        exit 1
    fi
    (cd "${REPO_ROOT}/cli" && CGO_ENABLED=0 "${go_bin}" build -o "${LC_GO_CLI_BIN}" .)
fi

echo "=== 1. Finding 1: cmd_server_logs traversal & symlink protection ==="

SECRET_TARGET="${SANDBOX_DIR}/secret_hostname"
printf "SUPER_SECRET_HOSTNAME_MARKER\n" > "${SECRET_TARGET}"

# Traversal domains rejected
for bad_dom in "../../etc" "example.com/../../etc" "-bad.example.com" "UPPER.example.com"; do
    set +e
    out=$(bash "${REPO_ROOT}/scripts/ubuntu/commands/server.sh" logs domain 10 "${bad_dom}" 2>&1)
    rc=$?
    set -e
    assert_nonzero "${rc}" "server.sh logs domain rejects invalid/traversal domain '${bad_dom}'"
done

# Invalid line counts rejected
for bad_lines in "0" "5001" "abc" "-5"; do
    set +e
    out=$(bash "${REPO_ROOT}/scripts/ubuntu/commands/server.sh" logs ols-error "${bad_lines}" 2>&1)
    rc=$?
    set -e
    assert_nonzero "${rc}" "server.sh logs rejects invalid lines '${bad_lines}'"
done

# Symlinked error.log inside tenant dir
cat > "${LC_CONF_DIR}/vhosts/symfile.example.com.conf" <<'EOF'
DOMAIN=symfile.example.com
USERNAME=tenant1
EOF
mkdir -p "${LC_HOME_ROOT}/tenant1/symfile.example.com/logs"
ln -s "${SECRET_TARGET}" "${LC_HOME_ROOT}/tenant1/symfile.example.com/logs/error.log"

set +e
out=$(bash "${REPO_ROOT}/scripts/ubuntu/commands/server.sh" logs domain 10 "symfile.example.com" 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "server.sh logs domain rejects symlinked error.log"
assert_not_contains "${out}" "SUPER_SECRET_HOSTNAME_MARKER" "symlinked error.log leaks zero target content"

# Symlinked parent directory <domain>/logs -> outside dir
OUTSIDE_DIR="${SANDBOX_DIR}/outside_etc"
mkdir -p "${OUTSIDE_DIR}"
printf "OUTSIDE_DIR_SECRET_MARKER\n" > "${OUTSIDE_DIR}/error.log"
cat > "${LC_CONF_DIR}/vhosts/symdir.example.com.conf" <<'EOF'
DOMAIN=symdir.example.com
USERNAME=tenant2
EOF
mkdir -p "${LC_HOME_ROOT}/tenant2/symdir.example.com"
ln -s "${OUTSIDE_DIR}" "${LC_HOME_ROOT}/tenant2/symdir.example.com/logs"

set +e
out=$(bash "${REPO_ROOT}/scripts/ubuntu/commands/server.sh" logs domain 10 "symdir.example.com" 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "server.sh logs domain rejects symlinked logs/ parent directory"
assert_not_contains "${out}" "OUTSIDE_DIR_SECRET_MARKER" "symlinked parent dir leaks zero target content"

# Symlinked system log (ols-error) rejected
ln -s "${SECRET_TARGET}" "${OLS_DIR}/logs/error.log"
set +e
out=$(bash "${REPO_ROOT}/scripts/ubuntu/commands/server.sh" logs ols-error 10 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "server.sh logs ols-error rejects symlinked log file"
assert_not_contains "${out}" "SUPER_SECRET_HOSTNAME_MARKER" "symlinked ols-error leaks zero target content"

# Genuine regular domain error.log returns last N lines
cat > "${LC_CONF_DIR}/vhosts/valid.example.com.conf" <<'EOF'
DOMAIN=valid.example.com
USERNAME=tenant3
EOF
mkdir -p "${LC_HOME_ROOT}/tenant3/valid.example.com/logs"
printf "err-line-1\nerr-line-2\nerr-line-3\nerr-line-4\n" > "${LC_HOME_ROOT}/tenant3/valid.example.com/logs/error.log"

set +e
out=$(bash "${REPO_ROOT}/scripts/ubuntu/commands/server.sh" logs domain 2 "valid.example.com" 2>&1)
rc=$?
set -e
assert_zero "${rc}" "server.sh logs domain succeeds for genuine regular error.log"
assert_contains "${out}" 'err-line-3\nerr-line-4' "server.sh logs domain returns last 2 lines"
assert_not_contains "${out}" "err-line-1" "server.sh logs domain omits earlier lines"

echo "=== 2. Finding 2: cmd_server_webadmin_enable newline & UFW injection ==="

ENABLE_FILE="${OLS_DIR}/admin/conf/enable_webadmin"
MOCK_UFW="${LC_CONF_DIR}/mock_ufw_rules.conf"
rm -f "${ENABLE_FILE}" "${MOCK_UFW}"

# Newline-injected input must fail and NOT create/modify enable_webadmin
set +e
out=$(bash "${REPO_ROOT}/scripts/ubuntu/commands/server.sh" webadmin-enable $'127.0.0.1\nINJECTED-LINE' 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "webadmin-enable rejects newline-injected allowed_ips"
assert_eq "0" "$([[ -e "${ENABLE_FILE}" ]] && echo 1 || echo 0)" "enable_webadmin was NOT created on newline injection"

# Carriage return input must fail
set +e
out=$(bash "${REPO_ROOT}/scripts/ubuntu/commands/server.sh" webadmin-enable $'127.0.0.1\r\n10.0.0.1' 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "webadmin-enable rejects CR-injected allowed_ips"
assert_eq "0" "$([[ -e "${ENABLE_FILE}" ]] && echo 1 || echo 0)" "enable_webadmin was NOT created on CR injection"

# Invalid tokens (including second-entry invalidation to verify atomic validation)
for bad_ips in "any" "--force" "999.1.1.1" "127.0.0.1, 999.1.1.1" "10.0.0.0/33" "2001:db8::/129" "127.0.0.1, ,"; do
    set +e
    out=$(bash "${REPO_ROOT}/scripts/ubuntu/commands/server.sh" webadmin-enable "${bad_ips}" 2>&1)
    rc=$?
    set -e
    assert_nonzero "${rc}" "webadmin-enable rejects invalid allowed_ips '${bad_ips}'"
    assert_eq "0" "$([[ -e "${ENABLE_FILE}" ]] && echo 1 || echo 0)" "enable_webadmin not written for invalid '${bad_ips}'"
done

# Valid IPv4 + CIDR + IPv6 input writes clean lines and invokes firewall cleanly
set +e
out=$(bash "${REPO_ROOT}/scripts/ubuntu/commands/server.sh" webadmin-enable "203.0.113.10, 198.51.100.0/24, 2001:db8::1/64" 2>&1)
rc=$?
set -e
assert_zero "${rc}" "webadmin-enable succeeds for valid IPv4/CIDR/IPv6 list"
actual_lines="$(cat "${ENABLE_FILE}")"
expected_lines=$'203.0.113.10\n198.51.100.0/24\n2001:db8::1/64'
assert_eq "${expected_lines}" "${actual_lines}" "enable_webadmin contains clean one-per-line IPs"
assert_contains "$(cat "${MOCK_UFW}")" "7080/tcp|ALLOW IN|203.0.113.10,198.51.100.0/24,2001:db8::1/64" "mock UFW rule recorded normalized IPs"

# Ensure subsequent invalid attempt does NOT overwrite existing valid enable_webadmin
set +e
out=$(bash "${REPO_ROOT}/scripts/ubuntu/commands/server.sh" webadmin-enable $'127.0.0.1\nEVIL' 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "webadmin-enable rejects newline injection when enable_webadmin already exists"
assert_eq "${expected_lines}" "$(cat "${ENABLE_FILE}")" "existing enable_webadmin was NOT modified on failed update"

echo ""
echo "Summary: ${ASSERTIONS} assertions, ${FAILURES} failures."
if [[ "${FAILURES}" -gt 0 ]]; then
    exit 1
fi
exit 0
