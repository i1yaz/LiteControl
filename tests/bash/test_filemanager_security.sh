#!/usr/bin/env bash
# ==============================================================================
# LiteControl Security Test Suite: File Manager Confinement & TOCTOU Hardening
# ==============================================================================
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
FM_SCRIPT="${REPO_ROOT}/scripts/ubuntu/commands/filemanager.sh"

TMP_ROOT="$(mktemp -d)"
trap 'rm -rf "${TMP_ROOT}"' EXIT

export LC_TEST_MODE=1
export LC_JSON_OUTPUT=1
export LC_HOME_ROOT="${TMP_ROOT}/home"
export LC_CONF_DIR="${TMP_ROOT}/etc_litecontrol"

TENANT="tenant1"
TENANT_HOME="${LC_HOME_ROOT}/${TENANT}"
OUTSIDE_DIR="${TMP_ROOT}/outside"

mkdir -p "${TENANT_HOME}/public_html" "${LC_CONF_DIR}/users" "${OUTSIDE_DIR}"
touch "${LC_CONF_DIR}/users/${TENANT}.conf"
echo "secret-outside" > "${OUTSIDE_DIR}/secret.txt"

PASS=0
FAIL=0

assert_fail() {
    local desc="$1"
    shift
    local out=""
    local rc=0
    out=$(bash "${FM_SCRIPT}" "$@" 2>&1) || rc=$?
    if [[ "${rc}" -ne 0 && "${out}" == *'"status": "error"'* || "${rc}" -ne 0 && "${out}" == *'"status":"error"'* ]]; then
        echo "[PASS] ${desc}"
        PASS=$((PASS + 1))
    else
        echo "[FAIL] ${desc} (rc=${rc}, out=${out})"
        FAIL=$((FAIL + 1))
    fi
}

assert_ok() {
    local desc="$1"
    shift
    local out=""
    local rc=0
    out=$(bash "${FM_SCRIPT}" "$@" 2>&1) || rc=$?
    if [[ "${rc}" -eq 0 && ( "${out}" == *'"status": "success"'* || "${out}" == *'"status":"success"'* ) ]]; then
        echo "[PASS] ${desc}"
        PASS=$((PASS + 1))
    else
        echo "[FAIL] ${desc} (rc=${rc}, out=${out})"
        FAIL=$((FAIL + 1))
    fi
}

echo "=== 1. Outside-root & unregistered base rejection ==="
assert_fail "Reject /etc as base_dir" list "/etc" ""
assert_fail "Reject /tmp/lc_test as base_dir" list "/tmp/lc_test" ""
assert_fail "Reject unregistered user in LC_HOME_ROOT" list "${LC_HOME_ROOT}/unregistered" ""
assert_fail "Reject reserved user root" list "${LC_HOME_ROOT}/root" ""

echo "=== 2. Path traversal & base-root deletion rejection ==="
assert_fail "Reject ../ traversal in read" read "${TENANT_HOME}" "../outside/secret.txt"
assert_fail "Reject absolute rel_path in read" read "${TENANT_HOME}" "/etc/passwd"
assert_fail "Reject deleting base root (empty)" delete "${TENANT_HOME}" ""
assert_fail "Reject deleting base root (dot)" delete "${TENANT_HOME}" "."
assert_fail "Reject setuid chmod 4755" chmod "${TENANT_HOME}" "public_html" "4755"

echo "=== 3. Symlink rejection (intermediate & final target) ==="
ln -s "${OUTSIDE_DIR}" "${TENANT_HOME}/public_html/dir_link"
ln -s "${OUTSIDE_DIR}/secret.txt" "${TENANT_HOME}/public_html/file_link"

assert_fail "Reject list on symlink directory" list "${TENANT_HOME}" "public_html/dir_link"
assert_fail "Reject read on symlink file" read "${TENANT_HOME}" "public_html/file_link"
assert_fail "Reject read through intermediate symlink" read "${TENANT_HOME}" "public_html/dir_link/secret.txt"
assert_fail "Reject write to symlink file" write "${TENANT_HOME}" "public_html/file_link" "aGVsbG8="
assert_fail "Reject write through intermediate symlink" write "${TENANT_HOME}" "public_html/dir_link/pwn.txt" "aGVsbG8="
assert_fail "Reject create through intermediate symlink" create "${TENANT_HOME}" "public_html/dir_link/new.txt" "file"
assert_fail "Reject mkdir through intermediate symlink" mkdir "${TENANT_HOME}" "public_html/dir_link/sub"
assert_fail "Reject chmod on symlink" chmod "${TENANT_HOME}" "public_html/file_link" "0644"
assert_fail "Reject direct delete of symlink" delete "${TENANT_HOME}" "public_html/file_link"

STAGED="${TMP_ROOT}/staged.php"
echo "<?php echo 'uploaded';" > "${STAGED}"
assert_fail "Reject upload overwriting symlink" upload "${TENANT_HOME}" "public_html/file_link" "${STAGED}"

echo "=== 4. Valid operations & child symlinks in list/recursive delete ==="
assert_ok "List directory containing child symlinks succeeds" list "${TENANT_HOME}" "public_html"
assert_ok "Create file" create "${TENANT_HOME}" "public_html/hello.txt" "file"
assert_ok "Write file" write "${TENANT_HOME}" "public_html/hello.txt" "SGVsbG8gTGl0ZUNvbnRyb2w="
assert_ok "Read file" read "${TENANT_HOME}" "public_html/hello.txt" "1024"
assert_ok "Chmod file to 0640" chmod "${TENANT_HOME}" "public_html/hello.txt" "0640"
assert_ok "Mkdir nested" mkdir "${TENANT_HOME}" "public_html/app/sub"
assert_ok "Upload valid PHP file" upload "${TENANT_HOME}" "public_html/app/index.php" "${STAGED}"
ln -s "${OUTSIDE_DIR}/secret.txt" "${TENANT_HOME}/public_html/app/child_link"
assert_ok "Recursive delete unlinks child symlink without touching outside target" delete "${TENANT_HOME}" "public_html/app"
if [[ -f "${OUTSIDE_DIR}/secret.txt" ]]; then
    echo "[PASS] Outside symlink target preserved after recursive delete"
    PASS=$((PASS + 1))
else
    echo "[FAIL] Outside symlink target was deleted!"
    FAIL=$((FAIL + 1))
fi
assert_ok "Delete regular file" delete "${TENANT_HOME}" "public_html/hello.txt"

echo "=== Summary: ${PASS} passed, ${FAIL} failed ==="
[[ "${FAIL}" -eq 0 ]]
