#!/usr/bin/env bash
# ==============================================================================
# LiteControl - Security Domain Regression Tests (Audit Pass 09-security)
# Covers:
#   1. Finding 1: cmd_ufw_delete strict validation & sed-injection elimination
#   2. Finding 2: cmd_ufw_allow / cmd_ufw_deny strict port, protocol & source_ip validation
#   3. Hardening: cmd_ssh_port & cmd_panel_port lockout prevention (port-in-use & UFW failure)
# ==============================================================================

set -euo pipefail

TESTS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${TESTS_DIR}/../.." && pwd)"
SECURITY_SH="${REPO_ROOT}/scripts/ubuntu/commands/security.sh"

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

assert_not_exists() {
    local path="$1"
    local msg="$2"
    ASSERTIONS=$((ASSERTIONS + 1))
    if [[ -e "${path}" ]]; then
        echo "  [FAIL] ${msg}: path '${path}' should NOT exist"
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

SANDBOX_DIR="$(mktemp -d 2>/dev/null || mktemp -d -t 'lc_sec_09')"
cleanup() {
    rm -rf "${SANDBOX_DIR}"
    rm -f /tmp/lc_poc_canary
}
trap cleanup EXIT

export LC_CONF_DIR="${SANDBOX_DIR}/etc/litecontrol"
export LC_LOG_DIR="${SANDBOX_DIR}/var/log/litecontrol"
export LC_PANEL_DIR="${SANDBOX_DIR}/panel"
export PANEL_NGINX_DIR="${LC_CONF_DIR}/nginx"
export PANEL_NGINX_CONF="${PANEL_NGINX_DIR}/nginx.conf"
export SSHD_CONFIG_FILE="${SANDBOX_DIR}/etc/ssh/sshd_config"
export OLS_VHOSTS_DIR="${SANDBOX_DIR}/ols/vhosts"
export OLS_DIR="${SANDBOX_DIR}/ols"
mkdir -p "${LC_CONF_DIR}" "${LC_LOG_DIR}" "${LC_PANEL_DIR}" "${PANEL_NGINX_DIR}" "$(dirname "${SSHD_CONFIG_FILE}")"

# Seed mock UFW rules
MOCK_RULES="${LC_CONF_DIR}/mock_ufw_rules.conf"
cat > "${MOCK_RULES}" <<'EOF'
22/tcp|ALLOW IN|Anywhere
80/tcp|ALLOW IN|Anywhere
8080/tcp|ALLOW IN|10.0.0.1
EOF
ORIGINAL_RULES="$(cat "${MOCK_RULES}")"

echo "=== Test 1: cmd_ufw_delete rejects sed injection & preserves mock rules ==="
rm -f /tmp/lc_poc_canary
set +e
OUT=$(LC_TEST_MODE=1 LC_JSON_OUTPUT=1 bash "${SECURITY_SH}" ufw-delete '1|d;w /tmp/lc_poc_canary' 2>&1)
RC=$?
set -e
assert_nonzero "${RC}" "sed injection payload exits non-zero"
assert_contains "${OUT}" '"status":"error"' "sed injection payload returns JSON error"
assert_not_exists "/tmp/lc_poc_canary" "canary file is NOT created"
assert_eq "${ORIGINAL_RULES}" "$(cat "${MOCK_RULES}")" "mock UFW rules are NOT corrupted"

for bad_spec in "-1" "0" "80/tcp;id" "80/tcp|cat" "80/tcp&ls" '80/tcp$(id)' '80/tcp`id`' "../etc/passwd" "80/icmp" "70000/tcp" "80/tcp@any" "80/tcp@1.2.3.4/99"; do
    set +e
    OUT=$(LC_TEST_MODE=1 LC_JSON_OUTPUT=1 bash "${SECURITY_SH}" ufw-delete "${bad_spec}" 2>&1)
    RC=$?
    set -e
    assert_nonzero "${RC}" "cmd_ufw_delete rejects '${bad_spec}'"
done

echo "=== Test 2: cmd_ufw_delete deletes valid canonical specs without sed ==="
set +e
OUT=$(LC_TEST_MODE=1 LC_JSON_OUTPUT=1 bash "${SECURITY_SH}" ufw-delete '8080/tcp@10.0.0.1' 2>&1)
RC=$?
set -e
assert_zero "${RC}" "cmd_ufw_delete accepts valid port/proto@ip spec"
assert_contains "${OUT}" '"status":"success"' "cmd_ufw_delete returns JSON success"
if grep -Fq "8080/tcp|ALLOW IN|10.0.0.1" "${MOCK_RULES}"; then
    echo "  [FAIL] expected 8080/tcp@10.0.0.1 rule to be removed"
    FAILURES=$((FAILURES + 1))
else
    ASSERTIONS=$((ASSERTIONS + 1))
    echo "  [OK]   8080/tcp@10.0.0.1 removed from mock rules"
fi

echo "=== Test 3: cmd_ufw_allow / cmd_ufw_deny strict validation ==="
for bad_case in \
    "80/tcp tcp" \
    "0 tcp" \
    "70000 tcp" \
    "80 any" \
    "80 icmp" \
    "80 tcp any" \
    "80 tcp --flag" \
    "80 tcp 1.2.3.4/99" \
    "80 tcp example.com" \
    "80 tcp 10.0.0.1;id"
do
    read -r p proto src <<< "${bad_case}"
    set +e
    OUT=$(LC_TEST_MODE=1 LC_JSON_OUTPUT=1 bash "${SECURITY_SH}" ufw-allow "${p}" "${proto}" "${src:-}" 2>&1)
    RC=$?
    set -e
    assert_nonzero "${RC}" "cmd_ufw_allow rejects (${bad_case})"
done

set +e
OUT=$(LC_TEST_MODE=1 LC_JSON_OUTPUT=1 bash "${SECURITY_SH}" ufw-allow 8443 tcp 192.168.1.0/24 "Panel Alt" 2>&1)
RC=$?
set -e
assert_zero "${RC}" "cmd_ufw_allow accepts valid port/proto/CIDR"
assert_contains "${OUT}" '"status":"success"' "cmd_ufw_allow returns JSON success"

echo "=== Test 4: cmd_ssh_port & cmd_panel_port lockout prevention ==="
MOCK_BIN="${SANDBOX_DIR}/mock_bin"
mkdir -p "${MOCK_BIN}"

# Mock ss reporting port 2222 and 8443 in use by another service (python3)
cat > "${MOCK_BIN}/ss" <<'EOF'
#!/usr/bin/env bash
echo "LISTEN 0 128 0.0.0.0:2222 0.0.0.0:* users:((\"python3\",pid=999,fd=3))"
echo "LISTEN 0 128 0.0.0.0:8443 0.0.0.0:* users:((\"python3\",pid=999,fd=4))"
EOF
chmod +x "${MOCK_BIN}/ss"

# Mock ufw that is active and logs calls, fails on 'allow'
UFW_LOG="${SANDBOX_DIR}/ufw_calls.log"
cat > "${MOCK_BIN}/ufw" <<EOF
#!/usr/bin/env bash
echo "\$*" >> "${UFW_LOG}"
if [[ "\$1" == "status" ]]; then
    echo "Status: active"
    echo "22/tcp ALLOW IN Anywhere"
    echo "8090/tcp ALLOW IN Anywhere"
    exit 0
fi
if [[ "\$1" == "allow" ]]; then
    echo "ERROR: mock ufw allow failed" >&2
    exit 1
fi
exit 0
EOF
chmod +x "${MOCK_BIN}/ufw"

cat > "${SSHD_CONFIG_FILE}" <<'EOF'
Port 2200
PermitRootLogin prohibit-password
EOF
echo "8090" > "${LC_CONF_DIR}/port"
cat > "${PANEL_NGINX_CONF}" <<'EOF'
server {
    listen 8090 ssl http2;
}
EOF

# 4a. Port already in use -> cmd_ssh_port aborts cleanly
set +e
OUT=$(LC_TEST_MODE=1 LC_FORCE_PORT_CHECK=1 LC_JSON_OUTPUT=1 SS_BIN="${MOCK_BIN}/ss" bash "${SECURITY_SH}" ssh-port 2222 2>&1)
RC=$?
set -e
assert_nonzero "${RC}" "cmd_ssh_port aborts when target port 2222 is in use"
assert_contains "${OUT}" "already in use" "cmd_ssh_port reports port in use"
assert_contains "$(cat "${SSHD_CONFIG_FILE}")" "Port 2200" "sshd_config unchanged when port is in use"

# 4b. Port already in use -> cmd_panel_port aborts cleanly
set +e
OUT=$(LC_TEST_MODE=1 LC_FORCE_PORT_CHECK=1 LC_JSON_OUTPUT=1 SS_BIN="${MOCK_BIN}/ss" bash "${SECURITY_SH}" panel-port 8443 2>&1)
RC=$?
set -e
assert_nonzero "${RC}" "cmd_panel_port aborts when target port 8443 is in use"
assert_contains "${OUT}" "already in use" "cmd_panel_port reports port in use"
assert_eq "8090" "$(cat "${LC_CONF_DIR}/port")" "panel port file unchanged when port is in use"

# 4c. UFW allow fails -> cmd_ssh_port aborts without changing sshd_config or deleting old rule
: > "${UFW_LOG}"
set +e
OUT=$(LC_TEST_MODE=1 LC_FORCE_UFW_CHECK=1 LC_JSON_OUTPUT=1 UFW_BIN="${MOCK_BIN}/ufw" bash "${SECURITY_SH}" ssh-port 2225 2>&1)
RC=$?
set -e
assert_nonzero "${RC}" "cmd_ssh_port aborts when UFW allow fails"
assert_contains "${OUT}" "UFW" "cmd_ssh_port reports UFW allow failure"
assert_contains "$(cat "${SSHD_CONFIG_FILE}")" "Port 2200" "sshd_config unchanged when UFW allow fails"
if grep -Fq "delete" "${UFW_LOG}"; then
    echo "  [FAIL] cmd_ssh_port must NOT delete old UFW rule when allow fails"
    FAILURES=$((FAILURES + 1))
else
    ASSERTIONS=$((ASSERTIONS + 1))
    echo "  [OK]   cmd_ssh_port did not delete old UFW rule"
fi

# 4d. UFW allow fails -> cmd_panel_port aborts without changing panel port or deleting old rule
: > "${UFW_LOG}"
set +e
OUT=$(LC_TEST_MODE=1 LC_FORCE_UFW_CHECK=1 LC_JSON_OUTPUT=1 UFW_BIN="${MOCK_BIN}/ufw" bash "${SECURITY_SH}" panel-port 8445 2>&1)
RC=$?
set -e
assert_nonzero "${RC}" "cmd_panel_port aborts when UFW allow fails"
assert_contains "${OUT}" "UFW" "cmd_panel_port reports UFW allow failure"
assert_eq "8090" "$(cat "${LC_CONF_DIR}/port")" "panel port file unchanged when UFW allow fails"
if grep -Fq "delete" "${UFW_LOG}"; then
    echo "  [FAIL] cmd_panel_port must NOT delete old UFW rule when allow fails"
    FAILURES=$((FAILURES + 1))
else
    ASSERTIONS=$((ASSERTIONS + 1))
    echo "  [OK]   cmd_panel_port did not delete old UFW rule"
fi

echo ""
echo "Summary: ${ASSERTIONS} assertions, ${FAILURES} failures"
if [[ "${FAILURES}" -gt 0 ]]; then
    exit 1
fi
