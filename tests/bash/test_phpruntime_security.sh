#!/usr/bin/env bash
# ==============================================================================
# LiteControl - PhpRuntime Security Regression Tests (Audit Pass 08-phpruntime)
# Covers:
#   scripts/ubuntu/commands/php.sh:cmd_php_ini_set:sed-newline-and-delimiter-injection
#   and cmd_php_limits validation hardening.
# ==============================================================================

set -euo pipefail

TESTS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${TESTS_DIR}/../.." && pwd)"
PHP_SCRIPT="${REPO_ROOT}/scripts/ubuntu/commands/php.sh"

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

assert_file_unchanged() {
    local baseline="$1"
    local target="$2"
    local msg="$3"
    ASSERTIONS=$((ASSERTIONS + 1))
    if cmp -s "${baseline}" "${target}"; then
        echo "  [OK]   ${msg}"
    else
        echo "  [FAIL] ${msg}: file was modified!"
        diff -u "${baseline}" "${target}" || true
        FAILURES=$((FAILURES + 1))
    fi
}

echo "=== 08-phpruntime Security Regression Tests ==="

# 1. Syntax check on php.sh
set +e
bash -n "${PHP_SCRIPT}"
rc=$?
set -e
assert_zero "${rc}" "bash -n syntax check passes on scripts/ubuntu/commands/php.sh"

SANDBOX_DIR="$(mktemp -d 2>/dev/null || mktemp -d -t 'lc_sec_08')"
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

INI_DIR="${OLS_DIR}/lsphp83/etc/php/8.3/litespeed"
INI_FILE="${INI_DIR}/php.ini"
BASELINE_INI="${SANDBOX_DIR}/baseline_php.ini"

mkdir -p "${LC_CONF_DIR}" "${LC_LOG_DIR}" "${INI_DIR}" "${OLS_DIR}/conf"

cat > "${OLS_BIN}" <<'EOF'
#!/usr/bin/env bash
exit 0
EOF
cat > "${OLS_CTRL}" <<'EOF'
#!/usr/bin/env bash
exit 0
EOF
chmod +x "${OLS_BIN}" "${OLS_CTRL}"

cat > "${INI_FILE}" <<'EOF'
[PHP]
engine = On
; Maximum amount of memory a script may consume
memory_limit = 128M
upload_max_filesize = 64M
;max_input_vars = 1000
;date.timezone =
dateXtimezone = KeepMeUntouched
display_errors = Off
EOF

cp "${INI_FILE}" "${BASELINE_INI}"

echo ""
echo "--- Negative Tests: Injection & Disallowed Keys ---"

# 2. Exact PoC canary: LF newline injection
set +e
out=$(bash "${PHP_SCRIPT}" ini-set 83 memory_limit $'256M\nauto_prepend_file=/tmp/lc_poc_canary' 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "PoC canary LF newline injection exits non-zero"
assert_file_unchanged "${BASELINE_INI}" "${INI_FILE}" "PoC canary LF injection leaves php.ini byte-for-byte unchanged"

# 3. CR injection
set +e
out=$(bash "${PHP_SCRIPT}" ini-set 83 memory_limit $'256M\rfoo' 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "CR injection exits non-zero"
assert_file_unchanged "${BASELINE_INI}" "${INI_FILE}" "CR injection leaves php.ini byte-for-byte unchanged"

# 4. Pipe delimiter injection
set +e
out=$(bash "${PHP_SCRIPT}" ini-set 83 memory_limit '256M|g' 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "Pipe delimiter injection exits non-zero"
assert_file_unchanged "${BASELINE_INI}" "${INI_FILE}" "Pipe injection leaves php.ini byte-for-byte unchanged"

# 5. Backslash injection
set +e
out=$(bash "${PHP_SCRIPT}" ini-set 83 memory_limit '256M\nfoo' 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "Backslash injection exits non-zero"
assert_file_unchanged "${BASELINE_INI}" "${INI_FILE}" "Backslash injection leaves php.ini byte-for-byte unchanged"

# 6. Disallowed / sensitive keys
for bad_key in auto_prepend_file auto_append_file extension zend_extension open_basedir disable_functions sendmail_path unknown_key; do
    set +e
    out=$(bash "${PHP_SCRIPT}" ini-set 83 "${bad_key}" "128M" 2>&1)
    rc=$?
    set -e
    assert_nonzero "${rc}" "Disallowed directive key '${bad_key}' exits non-zero"
    assert_file_unchanged "${BASELINE_INI}" "${INI_FILE}" "Disallowed key '${bad_key}' leaves php.ini unchanged"
done

echo ""
echo "--- Positive Tests: Valid Directives ---"

# 7. Update active line
set +e
out=$(bash "${PHP_SCRIPT}" ini-set 83 memory_limit 256M 2>&1)
rc=$?
set -e
assert_zero "${rc}" "Valid update of active memory_limit succeeds"
assert_eq "memory_limit = 256M" "$(grep '^memory_limit' "${INI_FILE}")" "memory_limit updated to 256M"
assert_eq "1" "$(grep -cE '^[[:space:]]*memory_limit[[:space:]]*=' "${INI_FILE}")" "memory_limit is not duplicated"

# 8. Uncomment and update commented line
set +e
out=$(bash "${PHP_SCRIPT}" ini-set 83 max_input_vars 3000 2>&1)
rc=$?
set -e
assert_zero "${rc}" "Valid uncomment + update of ;max_input_vars succeeds"
assert_eq "max_input_vars = 3000" "$(grep '^max_input_vars' "${INI_FILE}")" "max_input_vars uncommented and set to 3000"
assert_eq "1" "$(grep -cE '^[[:space:]]*;?[[:space:]]*max_input_vars[[:space:]]*=' "${INI_FILE}")" "max_input_vars is not duplicated"

# 9. Dotted key literal matching (must not touch dateXtimezone)
set +e
out=$(bash "${PHP_SCRIPT}" ini-set 83 date.timezone UTC 2>&1)
rc=$?
set -e
assert_zero "${rc}" "Valid update of dotted key date.timezone succeeds"
assert_eq "date.timezone = UTC" "$(grep '^date\.timezone' "${INI_FILE}")" "date.timezone set to UTC"
assert_eq "dateXtimezone = KeepMeUntouched" "$(grep '^dateXtimezone' "${INI_FILE}")" "Unrelated dateXtimezone line untouched"

# 10. Append absent allowlisted directive and update again without duplicating
set +e
out=$(bash "${PHP_SCRIPT}" ini-set 83 max_execution_time 60 2>&1)
rc=$?
set -e
assert_zero "${rc}" "Appending absent allowlisted max_execution_time succeeds"
assert_eq "max_execution_time = 60" "$(grep '^max_execution_time' "${INI_FILE}")" "max_execution_time appended as 60"

set +e
out=$(bash "${PHP_SCRIPT}" ini-set 83 max_execution_time 120 2>&1)
rc=$?
set -e
assert_zero "${rc}" "Updating appended max_execution_time succeeds"
assert_eq "max_execution_time = 120" "$(grep '^max_execution_time' "${INI_FILE}")" "max_execution_time updated to 120"
assert_eq "1" "$(grep -c '^max_execution_time' "${INI_FILE}")" "max_execution_time is not duplicated"

# 11. Unrelated lines preserved
assert_eq "engine = On" "$(grep '^engine' "${INI_FILE}")" "Unrelated engine = On preserved"
assert_eq "upload_max_filesize = 64M" "$(grep '^upload_max_filesize' "${INI_FILE}")" "Unrelated upload_max_filesize preserved"
assert_eq "0" "$(grep -c 'auto_prepend_file' "${INI_FILE}" || true)" "No auto_prepend_file present in php.ini"

echo ""
echo "--- Hardening Check: cmd_php_limits ---"
cat > "${OLS_CONF}" <<'EOF'
extprocessor lsphp {
  maxConns                10
  env                     PHP_LSAPI_CHILDREN=10
  memSoftLimit            2047M
  memHardLimit            2047M
  procSoftLimit           1400
  procHardLimit           1500
}
EOF

set +e
out=$(bash "${PHP_SCRIPT}" limits set $'10\nfoo' 2047M 2047M 1400 1500 2>&1)
rc=$?
set -e
assert_nonzero "${rc}" "cmd_php_limits rejects newline in maxConns"

set +e
out=$(bash "${PHP_SCRIPT}" limits set 25 1024M 2048M 800 900 2>&1)
rc=$?
set -e
assert_zero "${rc}" "cmd_php_limits accepts valid numeric and byte-size limits"
assert_eq "  maxConns                25" "$(grep 'maxConns' "${OLS_CONF}")" "cmd_php_limits updated maxConns cleanly"

echo ""
echo "Summary: ${ASSERTIONS} assertions, ${FAILURES} failures"
if [[ "${FAILURES}" -gt 0 ]]; then
    exit 1
fi
