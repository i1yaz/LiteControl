#!/usr/bin/env bash
# ==============================================================================
# LiteControl - Security Batch 1 Regression Tests (TDD)
# Covers:
#   1. user.sh::chpasswd-newline-injection
#   2. user.sh::ssh-key-symlink-root-overwrite
#   3. sudoers/lc-cli::wildcard-lc-cli-root-escalation (credentials/upgrade via SUDO_USER=litecontrol)
#   4. mail.sh::untrusted-panel-env-db-params
#   5. webmail.sh::root-symlink-write-and-unverified-tarball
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

SANDBOX_DIR="$(mktemp -d 2>/dev/null || mktemp -d -t 'lc_sec_b1')"
trap 'rm -rf "${SANDBOX_DIR}"' EXIT

export LC_BASE_DIR="${SANDBOX_DIR}/usr/local/litecontrol"
export LC_PANEL_DIR="${LC_BASE_DIR}/panel"
export LC_CONF_DIR="${SANDBOX_DIR}/etc/litecontrol"
export LC_SECRETS_DIR="${LC_CONF_DIR}/secrets"
export LC_MODULES_DIR="${LC_CONF_DIR}/modules"
export LC_LOG_DIR="${SANDBOX_DIR}/var/log/litecontrol"
export LC_HOME_ROOT="${SANDBOX_DIR}/home"
export LC_TEST_MODE="1"
export LC_JSON_OUTPUT="1"

mkdir -p "${LC_PANEL_DIR}" "${LC_CONF_DIR}/users" "${LC_SECRETS_DIR}" "${LC_MODULES_DIR}" "${LC_LOG_DIR}" "${LC_HOME_ROOT}"

echo "=== 1. user.sh: chpasswd newline injection ==="
injected_pass=$'ValidPass123\nroot:pwned'
set +e
out=$(bash "${REPO_ROOT}/scripts/ubuntu/commands/user.sh" add "secuser1" "${injected_pass}" 100 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "user.sh add rejects password containing newline"

injected_cr=$'ValidPass123\rroot:pwned'
set +e
out=$(bash "${REPO_ROOT}/scripts/ubuntu/commands/user.sh" add "secuser2" "${injected_cr}" 100 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "user.sh add rejects password containing carriage return"

echo "=== 2. user.sh: ssh-key symlink root overwrite ==="
# Create legitimate test user first
set +e
out=$(bash "${REPO_ROOT}/scripts/ubuntu/commands/user.sh" add "secuser3" "ValidPass123!" 100 2>&1)
rc=$?
set -e
assert_zero "${rc}" "user.sh add succeeds for valid password"

# Plant a symlink at .ssh/authorized_keys pointing to a protected target file
target_file="${SANDBOX_DIR}/protected_root_file"
printf "ORIGINAL_CONTENT\n" > "${target_file}"
mkdir -p "${LC_HOME_ROOT}/secuser3/.ssh"
ln -s "${target_file}" "${LC_HOME_ROOT}/secuser3/.ssh/authorized_keys"

set +e
out=$(bash "${REPO_ROOT}/scripts/ubuntu/commands/user.sh" ssh-key "secuser3" "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAITestKey user@host" 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "user.sh ssh-key rejects symlinked authorized_keys"
actual_content="$(cat "${target_file}")"
assert_eq "ORIGINAL_CONTENT" "${actual_content}" "protected target file was not overwritten via symlink"

# Also test symlinked .ssh directory
rm -rf "${LC_HOME_ROOT}/secuser3/.ssh"
target_dir="${SANDBOX_DIR}/protected_dir"
mkdir -p "${target_dir}"
ln -s "${target_dir}" "${LC_HOME_ROOT}/secuser3/.ssh"

set +e
out=$(bash "${REPO_ROOT}/scripts/ubuntu/commands/user.sh" ssh-key "secuser3" "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAITestKey user@host" 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "user.sh ssh-key rejects symlinked .ssh directory"

echo "=== 3. lc-cli: block credentials & upgrade when invoked via SUDO_USER=litecontrol ==="
set +e
out=$(SUDO_USER=litecontrol bash "${REPO_ROOT}/bin/lc-cli" --json credentials 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "lc-cli --json credentials blocked for SUDO_USER=litecontrol"

set +e
out=$(SUDO_USER=litecontrol bash "${REPO_ROOT}/bin/lc-cli" credentials 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "lc-cli credentials blocked for SUDO_USER=litecontrol"

set +e
out=$(SUDO_USER=litecontrol bash "${REPO_ROOT}/bin/lc-cli" upgrade 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "lc-cli upgrade blocked for SUDO_USER=litecontrol"

echo "=== 4. mail.sh: reject untrusted/malformed DB_HOST & DB_DATABASE from panel/.env ==="
# Create a stub Go CLI binary so mail.sh reaches env validation
STUB_GO_BIN="${SANDBOX_DIR}/lc-cli-go-stub"
cat > "${STUB_GO_BIN}" <<'EOF'
#!/usr/bin/env bash
echo "STUB_CALLED host=${MAIL_DB_HOST:-} db=${MAIL_DB_NAME:-}"
exit 0
EOF
chmod +x "${STUB_GO_BIN}"

cat > "${LC_PANEL_DIR}/.env" <<'EOF'
DB_HOST=--defaults-file=/etc/shadow
DB_DATABASE=litecontrol;DROP TABLE users;
EOF

set +e
out=$(LC_GO_CLI_BIN="${STUB_GO_BIN}" MAIL_DB_HOST="" MAIL_DB_NAME="" bash "${REPO_ROOT}/scripts/ubuntu/commands/mail.sh" status 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "mail.sh rejects malicious DB_HOST / DB_DATABASE from panel/.env"

# Test symlinked panel/.env
rm -f "${LC_PANEL_DIR}/.env"
printf "DB_HOST=127.0.0.1\nDB_DATABASE=litecontrol\n" > "${SANDBOX_DIR}/real.env"
ln -s "${SANDBOX_DIR}/real.env" "${LC_PANEL_DIR}/.env"

set +e
out=$(LC_GO_CLI_BIN="${STUB_GO_BIN}" MAIL_DB_HOST="" MAIL_DB_NAME="" bash "${REPO_ROOT}/scripts/ubuntu/commands/mail.sh" status 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "mail.sh rejects symlinked panel/.env"

echo "=== 5. webmail.sh: reject symlinked include.php / config paths ==="
# Source webmail.sh in a subshell with overridden paths
set +e
out=$(
    WEBMAIL_BASE_DIR="${SANDBOX_DIR}/var/lib/lc-webmail"
    WEBMAIL_DATA_DIR="${WEBMAIL_BASE_DIR}/data"
    app_dir="${SANDBOX_DIR}/webmail_app"
    mkdir -p "${app_dir}" "${WEBMAIL_DATA_DIR}"
    wm_target="${SANDBOX_DIR}/wm_protected"
    printf "SAFE\n" > "${wm_target}"
    ln -s "${wm_target}" "${app_dir}/include.php"
    source "${REPO_ROOT}/scripts/ubuntu/lib/webmail.sh"
    WEBMAIL_BASE_DIR="${SANDBOX_DIR}/var/lib/lc-webmail"
    WEBMAIL_DATA_DIR="${WEBMAIL_BASE_DIR}/data"
    _webmail_write_snappymail_configs "${app_dir}"
) 2>&1
rc=$?
set -e
assert_nonzero "${rc}" "webmail.sh rejects symlinked include.php"
assert_eq "SAFE" "$(cat "${SANDBOX_DIR}/wm_protected")" "webmail target file was not overwritten via symlink"

echo ""
echo "Summary: ${ASSERTIONS} assertions, ${FAILURES} failures."
if [[ "${FAILURES}" -gt 0 ]]; then
    exit 1
fi
exit 0
