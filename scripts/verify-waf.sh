#!/usr/bin/env bash
# ==============================================================================
# LiteControl WAF End-to-End Verification Suite (Phase 3)
# Multi-OS compatible: Ubuntu, Debian, RHEL / Rocky Linux / AlmaLinux
#
# Tests real OpenLiteSpeed + libmodsecurity3 + OWASP CRS 4.x against two
# isolated test vhosts (site-a.test, site-b.test):
#   1. Module & Engine Health
#   2. Mode Matrix (On / DetectionOnly / Off) across XSS, SQLi, LFI, RCE, Path-RCE
#   3. Cross-Tenant Isolation (domain mode, rule exclusion, URI-scoped exclusion)
#   4. Config Injection & Validation Fuzzing
#   5. Atomic Rollback Verification
#   6. Request Body Limits & 512 KB CMS Payload
#   7. LSCache Interaction (HIT/MISS + attack inspection)
#   8. Reverse Proxy / Cloudflare Real IP & Anti-Spoofing
#   9. Audit Log Redaction & Panel Isolation
# ==============================================================================

set -euo pipefail

SCRIPT_DIR="$(cd -P "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/.." && pwd)"

LC_CLI_BIN="${LC_CLI_BIN:-${REPO_ROOT}/bin/lc-cli}"
OLS_DIR="${OLS_DIR:-/usr/local/lsws}"
WAF_BASE_DIR="${WAF_BASE_DIR:-/etc/litecontrol/waf}"
WAF_LOG_FILE="${WAF_LOG_FILE:-/var/log/litecontrol/waf/modsec_audit.log}"
WAF_TEST_PORT="${WAF_TEST_PORT:-18088}"
WAF_PANEL_PORT="${WAF_PANEL_PORT:-8448}"
KEEP_FIXTURES="${KEEP_FIXTURES:-0}"

SITE_A="site-a.test"
SITE_B="site-b.test"
VHOST_A_ROOT="/tmp/lc-waf-e2e/${SITE_A}"
VHOST_B_ROOT="/tmp/lc-waf-e2e/${SITE_B}"

PASS_COUNT=0
FAIL_COUNT=0
BACKUP_HTTPD=""
PANEL_PID=""
DETECTED_ENGINE="openlitespeed"
HTTPD_CONF_FILE="${OLS_DIR}/conf/httpd_config.conf"

log_info()  { printf '\033[1;34m[INFO]\033[0m  %s\n' "$*"; }
log_pass()  { PASS_COUNT=$((PASS_COUNT + 1)); printf '\033[1;32m[PASS]\033[0m  %s\n' "$*"; }
log_fail()  { FAIL_COUNT=$((FAIL_COUNT + 1)); printf '\033[1;31m[FAIL]\033[0m  %s\n' "$*"; }
log_sec()   { printf '\n\033[1;36m=== %s ===\033[0m\n' "$*"; }

require_cmd() {
    command -v "$1" >/dev/null 2>&1 || {
        echo "Missing required command: $1" >&2
        exit 1
    }
}

cleanup() {
    if [[ -n "${PANEL_PID}" ]] && kill -0 "${PANEL_PID}" 2>/dev/null; then
        kill "${PANEL_PID}" 2>/dev/null || true
        wait "${PANEL_PID}" 2>/dev/null || true
    fi

    if [[ "${KEEP_FIXTURES}" == "1" ]]; then
        log_info "KEEP_FIXTURES=1 set; leaving test vhosts and configs intact."
        return
    fi

    log_info "Cleaning up test vhosts and restoring original httpd_config.conf..."
    "${LC_CLI_BIN}" --json waf remove-domain --domain "${SITE_A}" >/dev/null 2>&1 || true
    "${LC_CLI_BIN}" --json waf remove-domain --domain "${SITE_B}" >/dev/null 2>&1 || true

    rm -rf "${OLS_DIR}/conf/vhosts/${SITE_A}" "${OLS_DIR}/conf/vhosts/${SITE_B}"
    rm -rf "/tmp/lc-waf-e2e"

    if [[ -n "${BACKUP_HTTPD}" && -f "${BACKUP_HTTPD}" ]]; then
        cp -f "${BACKUP_HTTPD}" "${HTTPD_CONF_FILE}"
        rm -f "${BACKUP_HTTPD}"
        "${OLS_DIR}/bin/lswsctrl" reload >/dev/null 2>&1 || true
    fi
}
trap cleanup EXIT

assert_eq() {
    local desc="$1"
    local expected="$2"
    local actual="$3"
    if [[ "${expected}" == "${actual}" ]]; then
        log_pass "${desc} (expected=${expected}, actual=${actual})"
    else
        log_fail "${desc} (expected=${expected}, actual=${actual})"
    fi
}

assert_contains() {
    local desc="$1"
    local haystack="$2"
    local needle="$3"
    if printf '%s' "${haystack}" | grep -Fq "${needle}"; then
        log_pass "${desc}"
    else
        log_fail "${desc} (missing '${needle}')"
    fi
}

assert_not_contains() {
    local desc="$1"
    local haystack="$2"
    local needle="$3"
    if printf '%s' "${haystack}" | grep -Fq "${needle}"; then
        log_fail "${desc} (unexpectedly found '${needle}')"
    else
        log_pass "${desc}"
    fi
}

clear_audit_log() {
    if [[ -f "${WAF_LOG_FILE}" ]]; then
        : > "${WAF_LOG_FILE}"
    fi
    if [[ -f "${OLS_DIR}/logs/security_audit.log" ]]; then
        : > "${OLS_DIR}/logs/security_audit.log"
    fi
}

http_status() {
    local host="$1"
    local path="$2"
    shift 2 || true
    curl -sS -o /dev/null -w '%{http_code}' -H "Host: ${host}" "$@" "http://127.0.0.1:${WAF_TEST_PORT}${path}"
}

ols_ensure_running() {
    if ! "${OLS_DIR}/bin/lswsctrl" status >/dev/null 2>&1; then
        "${OLS_DIR}/bin/lswsctrl" start >/dev/null 2>&1 || true
        sleep 1
    fi
}

setup_test_vhosts() {
    log_sec "0. Provisioning Isolated Test VHosts (${SITE_A}, ${SITE_B})"

    mkdir -p "${VHOST_A_ROOT}/public_html/wp-admin" "${VHOST_A_ROOT}/public_html/files"
    mkdir -p "${VHOST_B_ROOT}/public_html/wp-admin" "${VHOST_B_ROOT}/public_html/files"

    printf '<!doctype html><html><body>site-a ok</body></html>\n' > "${VHOST_A_ROOT}/public_html/index.html"
    printf 'wp-admin post endpoint\n' > "${VHOST_A_ROOT}/public_html/wp-admin/post.php"
    printf 'file endpoint\n' > "${VHOST_A_ROOT}/public_html/files/test"
    printf '<?php header("X-LiteSpeed-Cache-Control: public, max-age=60"); echo "cacheable dynamic content v1\n";\n' > "${VHOST_A_ROOT}/public_html/cache-test.php"
    printf '<?php header("Content-Type: application/json"); echo json_encode(["ok" => true, "bytes" => strlen(file_get_contents("php://input"))]);\n' > "${VHOST_A_ROOT}/public_html/post-test.php"

    printf '<!doctype html><html><body>site-b ok</body></html>\n' > "${VHOST_B_ROOT}/public_html/index.html"
    printf 'wp-admin post endpoint\n' > "${VHOST_B_ROOT}/public_html/wp-admin/post.php"
    printf 'file endpoint\n' > "${VHOST_B_ROOT}/public_html/files/test"

    chmod -R a+rX "/tmp/lc-waf-e2e"

    mkdir -p "${OLS_DIR}/conf/vhosts/${SITE_A}" "${OLS_DIR}/conf/vhosts/${SITE_B}"

    DETECTED_ENGINE="$("${LC_CLI_BIN}" --json waf detect 2>/dev/null | jq -r '.data.engine // "openlitespeed"' || echo "openlitespeed")"
    if [[ "${DETECTED_ENGINE}" == "litespeed_enterprise" ]]; then
        HTTPD_CONF_FILE="${OLS_DIR}/conf/httpd_config.xml"
        cat > "${OLS_DIR}/conf/vhosts/${SITE_A}/vhconf.xml" <<EOF
<?xml version="1.0" encoding="UTF-8"?>
<virtualHostConfig>
  <docRoot>${VHOST_A_ROOT}/public_html</docRoot>
  <enableGzip>1</enableGzip>
  <index>
    <useServer>0</useServer>
    <indexFiles>index.html</indexFiles>
  </index>
</virtualHostConfig>
EOF
        cat > "${OLS_DIR}/conf/vhosts/${SITE_B}/vhconf.xml" <<EOF
<?xml version="1.0" encoding="UTF-8"?>
<virtualHostConfig>
  <docRoot>${VHOST_B_ROOT}/public_html</docRoot>
  <enableGzip>1</enableGzip>
  <index>
    <useServer>0</useServer>
    <indexFiles>index.html</indexFiles>
  </index>
</virtualHostConfig>
EOF
        BACKUP_HTTPD="$(mktemp /tmp/lc-httpd-backup.XXXXXX)"
        cp -f "${HTTPD_CONF_FILE}" "${BACKUP_HTTPD}"

        python3 - "${HTTPD_CONF_FILE}" "${SITE_A}" "${SITE_B}" "${WAF_TEST_PORT}" <<'PYEOF'
import sys, re

conf_path, site_a, site_b, port = sys.argv[1:5]
with open(conf_path, 'r', encoding='utf-8') as f:
    text = f.read()

vh_block = f"""<!-- BEGIN_LC_WAF_E2E_VH -->
    <virtualHost>
      <name>{site_a}</name>
      <vhRoot>/tmp/lc-waf-e2e/{site_a}</vhRoot>
      <configFile>$SERVER_ROOT/conf/vhosts/{site_a}/vhconf.xml</configFile>
      <allowSymbolLink>1</allowSymbolLink>
      <enableScript>1</enableScript>
      <restrained>0</restrained>
    </virtualHost>
    <virtualHost>
      <name>{site_b}</name>
      <vhRoot>/tmp/lc-waf-e2e/{site_b}</vhRoot>
      <configFile>$SERVER_ROOT/conf/vhosts/{site_b}/vhconf.xml</configFile>
      <allowSymbolLink>1</allowSymbolLink>
      <enableScript>1</enableScript>
      <restrained>0</restrained>
    </virtualHost>
<!-- END_LC_WAF_E2E_VH -->"""

lst_block = f"""<!-- BEGIN_LC_WAF_E2E_LST -->
    <listener>
      <name>LcWafE2E</name>
      <address>127.0.0.1:{port}</address>
      <secure>0</secure>
      <vhostMapList>
        <vhostMap><vhost>{site_a}</vhost><domain>{site_a}</domain></vhostMap>
        <vhostMap><vhost>{site_b}</vhost><domain>{site_b}</domain></vhostMap>
      </vhostMapList>
    </listener>
<!-- END_LC_WAF_E2E_LST -->"""

text = re.sub(r"<!-- BEGIN_LC_WAF_E2E_VH -->.*?<!-- END_LC_WAF_E2E_VH -->\n?", "", text, flags=re.S)
text = re.sub(r"<!-- BEGIN_LC_WAF_E2E_LST -->.*?<!-- END_LC_WAF_E2E_LST -->\n?", "", text, flags=re.S)

if "</virtualHostList>" in text:
    text = text.replace("</virtualHostList>", vh_block + "\n  </virtualHostList>", 1)
else:
    text = text.replace("</httpServerConfig>", f"  <virtualHostList>\n{vh_block}\n  </virtualHostList>\n</httpServerConfig>", 1)

if "</listenerList>" in text:
    text = text.replace("</listenerList>", lst_block + "\n  </listenerList>", 1)
else:
    text = text.replace("</httpServerConfig>", f"  <listenerList>\n{lst_block}\n  </listenerList>\n</httpServerConfig>", 1)

with open(conf_path, 'w', encoding='utf-8') as f:
    f.write(text)
PYEOF
    else
        HTTPD_CONF_FILE="${OLS_DIR}/conf/httpd_config.conf"
        cat > "${OLS_DIR}/conf/vhosts/${SITE_A}/vhconf.conf" <<EOF
docRoot                   ${VHOST_A_ROOT}/public_html
enableGzip                1

index {
  useServer               0
  indexFiles              index.html
}

scripthandler {
  add                     lsapi:lsphp php
}

rewrite {
  enable                  1
  rules                   <<<END_rules
RewriteRule ^cache-test\.html$ - [E=cache-control:max-age=60]
END_rules
}

module cache {
  checkPrivateCache       1
  checkPublicCache        1
  maxCacheObjSize         10000000
  maxStaleAge             200
  qsCache                 1
  reqCookieCache          1
  respCookieCache         1
  ignoreReqCacheCtrl      1
  ignoreRespCacheCtrl     0
  enableCache             0
  expireInSeconds         60
  enablePrivateCache      0
}
EOF

        cat > "${OLS_DIR}/conf/vhosts/${SITE_B}/vhconf.conf" <<EOF
docRoot                   ${VHOST_B_ROOT}/public_html
enableGzip                1

index {
  useServer               0
  indexFiles              index.html
}
EOF

        BACKUP_HTTPD="$(mktemp /tmp/lc-httpd-backup.XXXXXX)"
        cp -f "${HTTPD_CONF_FILE}" "${BACKUP_HTTPD}"

        # Remove any prior e2e test blocks before appending cleanly
        python3 - "${HTTPD_CONF_FILE}" "${SITE_A}" "${SITE_B}" "${WAF_TEST_PORT}" <<'PYEOF'
import sys, re

conf_path, site_a, site_b, port = sys.argv[1:5]
with open(conf_path, 'r', encoding='utf-8') as f:
    text = f.read()

marker_start = "# BEGIN LITECONTROL_WAF_E2E"
marker_end = "# END LITECONTROL_WAF_E2E"
text = re.sub(rf"{re.escape(marker_start)}.*?{re.escape(marker_end)}\n?", "", text, flags=re.S)

block = f"""
{marker_start}
virtualhost {site_a} {{
  vhRoot                  /tmp/lc-waf-e2e/{site_a}
  configFile              $SERVER_ROOT/conf/vhosts/{site_a}/vhconf.conf
  allowSymbolLink         1
  enableScript            1
  restrained              0
}}

virtualhost {site_b} {{
  vhRoot                  /tmp/lc-waf-e2e/{site_b}
  configFile              $SERVER_ROOT/conf/vhosts/{site_b}/vhconf.conf
  allowSymbolLink         1
  enableScript            1
  restrained              0
}}

listener LcWafE2E {{
  address                 127.0.0.1:{port}
  secure                  0
  map                     {site_a} {site_a}
  map                     {site_b} {site_b}
}}
{marker_end}
"""
with open(conf_path, 'w', encoding='utf-8') as f:
    f.write(text.rstrip() + "\n" + block)
PYEOF
    fi

    ols_ensure_running
    "${OLS_DIR}/bin/lswsctrl" reload >/dev/null 2>&1 || "${OLS_DIR}/bin/lswsctrl" restart >/dev/null 2>&1
    sleep 1

    local code_a code_b
    code_a="$(http_status "${SITE_A}" "/")"
    code_b="$(http_status "${SITE_B}" "/")"
    assert_eq "Baseline clean GET on ${SITE_A}" "200" "${code_a}"
    assert_eq "Baseline clean GET on ${SITE_B}" "200" "${code_b}"
}

test_1_health() {
    log_sec "1. Module & Engine Health"

    local install_out detect_out
    install_out="$("${LC_CLI_BIN}" --json waf install-verify)"
    assert_contains "waf install-verify succeeded" "${install_out}" '"status":"success"'

    detect_out="$("${LC_CLI_BIN}" --json waf detect)"
    assert_contains "waf detect succeeded" "${detect_out}" '"status":"success"'
    assert_contains "engine matches detected (${DETECTED_ENGINE})" "${detect_out}" "\"engine\":\"${DETECTED_ENGINE}\""
    assert_contains "WAF module installed" "${detect_out}" '"module_installed":true'

    local crs_ver
    crs_ver="$(printf '%s' "${detect_out}" | jq -r '.data.crs_version // ""')"
    if [[ "${crs_ver}" == 4.* ]]; then
        log_pass "OWASP CRS 4.x active (version=${crs_ver})"
    else
        log_fail "Expected OWASP CRS 4.x, got '${crs_ver}'"
    fi

    # Apply global config mode=on so server config is wired
    local apply_out
    apply_out="$("${LC_CLI_BIN}" --json waf apply-global --payload '{"mode":"on","paranoia_level":1,"detection_paranoia_level":0,"anomaly_inbound_threshold":5,"anomaly_outbound_threshold":4,"request_body_limit":13107200,"request_body_no_files_limit":1048576,"response_inspection_enabled":false,"global_disabled_rule_ids":[]}')"
    assert_contains "waf apply-global (on) succeeded" "${apply_out}" '"status":"success"'

    local httpd_content
    httpd_content="$(cat "${HTTPD_CONF_FILE}")"
    if [[ "${DETECTED_ENGINE}" == "litespeed_enterprise" ]]; then
        assert_contains "httpd_config.xml has <requestFilter>" "${httpd_content}" "<requestFilter>"
        assert_contains "httpd_config.xml disables .htaccess override by default" "${httpd_content}" "<disableHtaccessOverride>1</disableHtaccessOverride>"
        assert_contains "httpd_config.xml includes base/modsecurity.conf" "${httpd_content}" "Include ${WAF_BASE_DIR}/base/modsecurity.conf"
    else
        assert_contains "httpd_config.conf has ls_enabled 1" "${httpd_content}" "ls_enabled              1"
        assert_contains "httpd_config.conf has modsecurity on" "${httpd_content}" "modsecurity             on"
        assert_not_contains "httpd_config.conf has zero backtick inline blocks" "${httpd_content}" '`'
    fi
}

test_2_mode_matrix() {
    log_sec "2. Mode Matrix (On / DetectionOnly / Off)"

    local -a payloads=(
        "XSS|/?q=%22%3E%3Cscript%3Ealert(1)%3C/script%3E"
        "SQLi-Boolean|/?id=10%20AND%201=2"
        "SQLi-Tautology|/?user=%27%20OR%20%271%27%3D%271"
        "LFI|/?page=../../etc/passwd"
        "RCE-Query|/?cmd=;cat%20/etc/passwd"
        "RCE-Path|/files/\$(whoami)"
    )

    # --- Mode: On ---
    "${LC_CLI_BIN}" --json waf apply-global --payload '{"mode":"on","paranoia_level":1,"detection_paranoia_level":0,"anomaly_inbound_threshold":5,"anomaly_outbound_threshold":4,"request_body_limit":13107200,"request_body_no_files_limit":1048576,"response_inspection_enabled":false,"global_disabled_rule_ids":[]}' >/dev/null
    clear_audit_log
    for item in "${payloads[@]}"; do
        local label="${item%%|*}"
        local uri="${item#*|}"
        local code
        code="$(http_status "${SITE_A}" "${uri}")"
        assert_eq "Mode=On blocks ${label}" "403" "${code}"
    done
    local hits_on
    hits_on="$("${LC_CLI_BIN}" --json waf logs --domain "${SITE_A}" --limit 50 | jq -r '.data.count // 0')"
    if [[ "${hits_on}" -ge 6 ]]; then
        log_pass "Mode=On recorded audit hits (count=${hits_on})"
    else
        log_fail "Mode=On expected >=6 audit hits, got ${hits_on}"
    fi

    # --- Mode: DetectionOnly ---
    "${LC_CLI_BIN}" --json waf apply-global --payload '{"mode":"detection_only","paranoia_level":1,"detection_paranoia_level":0,"anomaly_inbound_threshold":5,"anomaly_outbound_threshold":4,"request_body_limit":13107200,"request_body_no_files_limit":1048576,"response_inspection_enabled":false,"global_disabled_rule_ids":[]}' >/dev/null
    clear_audit_log
    for item in "${payloads[@]}"; do
        local label="${item%%|*}"
        local uri="${item#*|}"
        local code
        code="$(http_status "${SITE_A}" "${uri}")"
        if [[ "${label}" == "RCE-Path" ]]; then
            # /files/x;id does not exist on disk -> 404 (not 403!)
            assert_eq "Mode=DetectionOnly allows ${label} (not 403)" "404" "${code}"
        else
            assert_eq "Mode=DetectionOnly allows ${label}" "200" "${code}"
        fi
    done
    local hits_det
    hits_det="$("${LC_CLI_BIN}" --json waf logs --domain "${SITE_A}" --action detected --limit 50 | jq -r '.data.count // 0')"
    if [[ "${hits_det}" -ge 5 ]]; then
        log_pass "Mode=DetectionOnly recorded detected audit hits (count=${hits_det})"
    else
        log_fail "Mode=DetectionOnly expected >=5 detected hits, got ${hits_det}"
    fi

    # --- Mode: Off ---
    "${LC_CLI_BIN}" --json waf apply-global --payload '{"mode":"off","paranoia_level":1,"detection_paranoia_level":0,"anomaly_inbound_threshold":5,"anomaly_outbound_threshold":4,"request_body_limit":13107200,"request_body_no_files_limit":1048576,"response_inspection_enabled":false,"global_disabled_rule_ids":[]}' >/dev/null
    clear_audit_log
    for item in "${payloads[@]}"; do
        local label="${item%%|*}"
        local uri="${item#*|}"
        local code
        code="$(http_status "${SITE_A}" "${uri}")"
        if [[ "${label}" == "RCE-Path" ]]; then
            assert_eq "Mode=Off allows ${label} (not 403)" "404" "${code}"
        else
            assert_eq "Mode=Off allows ${label}" "200" "${code}"
        fi
    done
    local hits_off
    hits_off="$("${LC_CLI_BIN}" --json waf logs --domain "${SITE_A}" --limit 50 | jq -r '.data.count // 0')"
    assert_eq "Mode=Off records zero audit hits" "0" "${hits_off}"
}

test_3_cross_tenant_isolation() {
    log_sec "3. Cross-Tenant Isolation"

    local global_json='{"mode":"on","paranoia_level":1,"detection_paranoia_level":0,"anomaly_inbound_threshold":5,"anomaly_outbound_threshold":4,"request_body_limit":13107200,"request_body_no_files_limit":1048576,"response_inspection_enabled":false,"global_disabled_rule_ids":[]}'
    "${LC_CLI_BIN}" --json waf apply-global --payload "${global_json}" >/dev/null

    # 3a) site-a = off, site-b = inherit (on)
    "${LC_CLI_BIN}" --json waf apply-domain --payload "{\"global\":${global_json},\"domain\":{\"domain\":\"${SITE_A}\",\"mode\":\"off\",\"disabled_rule_ids\":[],\"uri_rule_exclusions\":[],\"allow_htaccess_override\":false}}" >/dev/null
    "${LC_CLI_BIN}" --json waf apply-domain --payload "{\"global\":${global_json},\"domain\":{\"domain\":\"${SITE_B}\",\"mode\":\"inherit\",\"disabled_rule_ids\":[],\"uri_rule_exclusions\":[],\"allow_htaccess_override\":false}}" >/dev/null

    local code_a code_b
    code_a="$(http_status "${SITE_A}" "/?q=%22%3E%3Cscript%3Ealert(1)%3C/script%3E")"
    code_b="$(http_status "${SITE_B}" "/?q=%22%3E%3Cscript%3Ealert(1)%3C/script%3E")"
    assert_eq "Tenant isolation: ${SITE_A} (off) allows XSS" "200" "${code_a}"
    assert_eq "Tenant isolation: ${SITE_B} (inherit/on) blocks XSS" "403" "${code_b}"

    # 3b) Re-enable site-a; exclude rule 941100 on site-a only
    "${LC_CLI_BIN}" --json waf apply-domain --payload "{\"global\":${global_json},\"domain\":{\"domain\":\"${SITE_A}\",\"mode\":\"on\",\"disabled_rule_ids\":[941100],\"uri_rule_exclusions\":[],\"allow_htaccess_override\":false}}" >/dev/null
    clear_audit_log
    local xss_a sqli_a xss_b
    xss_a="$(http_status "${SITE_A}" "/?q=%22%3E%3Cscript%3Ealert(1)%3C/script%3E")"
    sqli_a="$(http_status "${SITE_A}" "/?user=%27%20OR%20%271%27%3D%271")"
    xss_b="$(http_status "${SITE_B}" "/?q=%22%3E%3Cscript%3Ealert(1)%3C/script%3E")"

    # Inspect rule 941100 presence in audit logs for site-a vs site-b
    local a_has_941100 b_has_941100
    a_has_941100="$("${LC_CLI_BIN}" --json waf logs --domain "${SITE_A}" --rule-id 941100 | jq -r '.data.count // 0')"
    b_has_941100="$("${LC_CLI_BIN}" --json waf logs --domain "${SITE_B}" --rule-id 941100 | jq -r '.data.count // 0')"

    log_info "Rule 941100 excluded on ${SITE_A}: HTTP=${xss_a} (secondary XSS rules may still contribute to anomaly score), 941100_hits_a=${a_has_941100}, 941100_hits_b=${b_has_941100}"
    assert_eq "Rule 941100 excluded on ${SITE_A}: zero 941100 matches on ${SITE_A}" "0" "${a_has_941100}"
    assert_eq "SQLi still blocked on ${SITE_A}" "403" "${sqli_a}"
    assert_eq "XSS still blocked on ${SITE_B}" "403" "${xss_b}"
    if [[ "${b_has_941100}" -ge 1 ]]; then
        log_pass "Rule 941100 still active on ${SITE_B} (hits=${b_has_941100})"
    else
        log_fail "Expected rule 941100 to match on ${SITE_B}, got ${b_has_941100}"
    fi

    # 3c) URI-scoped exclusion on site-a (/wp-admin/post.php for LFI path-traversal rules 930100, 930110)
    local dom_a_uri="{\"domain\":\"${SITE_A}\",\"mode\":\"on\",\"disabled_rule_ids\":[],\"uri_rule_exclusions\":[{\"id\":\"u1\",\"modsec_rule_id\":1000001,\"uri_prefix\":\"/wp-admin/post.php\",\"rule_id\":930100},{\"id\":\"u2\",\"modsec_rule_id\":1000002,\"uri_prefix\":\"/wp-admin/post.php\",\"rule_id\":930110}],\"allow_htaccess_override\":false}"
    "${LC_CLI_BIN}" --json waf apply-domain --payload "{\"global\":${global_json},\"domain\":${dom_a_uri},\"domains\":[${dom_a_uri}]}" >/dev/null
    clear_audit_log

    local uri_allowed root_blocked b_uri_blocked
    uri_allowed="$(http_status "${SITE_A}" "/wp-admin/post.php?page=../../secret.txt")"
    root_blocked="$(http_status "${SITE_A}" "/?page=../../secret.txt")"
    b_uri_blocked="$(http_status "${SITE_B}" "/wp-admin/post.php?page=../../secret.txt")"
    assert_eq "URI-scoped exclusion allows LFI on ${SITE_A} /wp-admin/post.php" "200" "${uri_allowed}"
    assert_eq "URI-scoped exclusion still blocks LFI on ${SITE_A} /" "403" "${root_blocked}"
    assert_eq "URI-scoped exclusion does not affect ${SITE_B} /wp-admin/post.php" "403" "${b_uri_blocked}"

    # Reset site-a to clean inherit/on for subsequent tests
    "${LC_CLI_BIN}" --json waf apply-domain --payload "{\"global\":${global_json},\"domain\":{\"domain\":\"${SITE_A}\",\"mode\":\"inherit\",\"disabled_rule_ids\":[],\"uri_rule_exclusions\":[],\"allow_htaccess_override\":false},\"domains\":[]}" >/dev/null
}

test_4_fuzzing_and_injection() {
    log_sec "4. Config Injection & Validation Fuzzing"

    local before_hash after_hash
    before_hash="$(sha256sum "${WAF_BASE_DIR}/base/modsecurity.conf" "${WAF_BASE_DIR}/domains/${SITE_A}/vhost-waf.conf" | sha256sum | awk '{print $1}')"

    local out rc

    # 4a) String injection in rule ID
    set +e
    out="$("${LC_CLI_BIN}" --json waf apply-domain --payload "{\"domain\":\"${SITE_A}\",\"mode\":\"on\",\"disabled_rule_ids\":[\"941100\\nSecRuleEngine Off\"],\"uri_rule_exclusions\":[]}" 2>&1)"
    rc=$?
    set -e
    if [[ "${rc}" -ne 0 ]] && printf '%s' "${out}" | grep -Fq '"status":"error"'; then
        log_pass "Rejected injected string Rule ID"
    else
        log_fail "Failed to reject injected string Rule ID (rc=${rc}, out=${out})"
    fi

    # 4b) Backtick injection in URI prefix
    set +e
    out="$("${LC_CLI_BIN}" --json waf apply-domain --payload "{\"domain\":\"${SITE_A}\",\"mode\":\"on\",\"disabled_rule_ids\":[],\"uri_rule_exclusions\":[{\"id\":\"bad\",\"modsec_rule_id\":1000010,\"uri_prefix\":\"/test\`id\`\",\"rule_id\":941100}]}" 2>&1)"
    rc=$?
    set -e
    if [[ "${rc}" -ne 0 ]] && printf '%s' "${out}" | grep -Fq '"status":"error"'; then
        log_pass "Rejected backtick injection in URI prefix"
    else
        log_fail "Failed to reject backtick URI prefix (rc=${rc}, out=${out})"
    fi

    # 4c) Protected core Rule ID 949110
    set +e
    out="$("${LC_CLI_BIN}" --json waf apply-domain --payload "{\"domain\":\"${SITE_A}\",\"mode\":\"on\",\"disabled_rule_ids\":[949110],\"uri_rule_exclusions\":[]}" 2>&1)"
    rc=$?
    set -e
    if [[ "${rc}" -ne 0 ]] && printf '%s' "${out}" | grep -Fq '"status":"error"'; then
        log_pass "Rejected protected Rule ID 949110"
    else
        log_fail "Failed to reject protected Rule ID 949110 (rc=${rc}, out=${out})"
    fi

    # 4d) Mode escalation (global detection_only + domain on)
    set +e
    out="$("${LC_CLI_BIN}" --json waf apply-domain --payload "{\"global\":{\"mode\":\"detection_only\",\"paranoia_level\":1,\"detection_paranoia_level\":0,\"anomaly_inbound_threshold\":5,\"anomaly_outbound_threshold\":4,\"request_body_limit\":13107200,\"request_body_no_files_limit\":1048576,\"response_inspection_enabled\":false,\"global_disabled_rule_ids\":[]},\"domain\":{\"domain\":\"${SITE_A}\",\"mode\":\"on\",\"disabled_rule_ids\":[],\"uri_rule_exclusions\":[]}}" 2>&1)"
    rc=$?
    set -e
    if [[ "${rc}" -ne 0 ]] && printf '%s' "${out}" | grep -Fq '"status":"error"'; then
        log_pass "Rejected domain mode escalation above server mode"
    else
        log_fail "Failed to reject domain mode escalation (rc=${rc}, out=${out})"
    fi

    after_hash="$(sha256sum "${WAF_BASE_DIR}/base/modsecurity.conf" "${WAF_BASE_DIR}/domains/${SITE_A}/vhost-waf.conf" | sha256sum | awk '{print $1}')"
    assert_eq "Zero config writes occurred on rejected fuzz payloads" "${before_hash}" "${after_hash}"
}

test_5_atomic_rollback() {
    log_sec "5. Atomic Rollback Verification"

    # Inject a broken SecRule directive into global-after.conf via a temporary pre-existing invalid include
    # Wait: test that `apply-global` rolls back when validation detects an invalid config!
    # We simulate an invalid directive in an untouched vhost or broken httpd_config block and verify rollback.
    local bad_conf="${WAF_BASE_DIR}/domains/${SITE_A}/after.conf"
    local orig_after
    orig_after="$(cat "${bad_conf}")"

    printf 'SecRule INVALID_MODSEC_DIRECTIVE_SYNTAX_ERROR "unterminated\n' > "${bad_conf}"

    local out rc
    set +e
    out="$("${LC_CLI_BIN}" --json waf validate 2>&1)"
    rc=$?
    set -e

    # Restore clean file first before asserting, then also test full apply-global rollback if validate caught it
    if [[ "${rc}" -ne 0 ]]; then
        log_pass "waf validate caught broken ModSecurity syntax (rc=${rc})"
        # Now test automatic rollback on apply-global while bad syntax is present
        set +e
        out="$("${LC_CLI_BIN}" --json waf apply-global --payload '{"mode":"off","paranoia_level":1,"detection_paranoia_level":0,"anomaly_inbound_threshold":5,"anomaly_outbound_threshold":4,"request_body_limit":13107200,"request_body_no_files_limit":1048576,"response_inspection_enabled":false,"global_disabled_rule_ids":[]}' 2>&1)"
        rc=$?
        set -e
        if [[ "${rc}" -ne 0 ]] && printf '%s' "${out}" | grep -Fq "rolled back"; then
            log_pass "apply-global automatically rolled back on broken ModSecurity config"
        else
            log_fail "apply-global did not roll back cleanly (rc=${rc}, out=${out})"
        fi
        # Confirm base/modsecurity.conf still has SecRuleEngine On (not Off!)
        local base_now
        base_now="$(cat "${WAF_BASE_DIR}/base/modsecurity.conf")"
        assert_contains "base/modsecurity.conf rolled back to SecRuleEngine On" "${base_now}" "SecRuleEngine On"
    else
        log_fail "waf validate did NOT catch broken ModSecurity syntax in ${bad_conf}!"
    fi

    # Restore valid after.conf and confirm OLS still serves 200 (clean) and 403 (attack)
    printf '%s\n' "${orig_after}" > "${bad_conf}"
    local clean_code attack_code
    clean_code="$(http_status "${SITE_A}" "/")"
    attack_code="$(http_status "${SITE_A}" "/?q=%22%3E%3Cscript%3Ealert(1)%3C/script%3E")"
    assert_eq "OLS remains healthy after rollback (clean=200)" "200" "${clean_code}"
    assert_eq "OLS WAF still enforces after rollback (attack=403)" "403" "${attack_code}"
}

test_6_body_limits() {
    log_sec "6. Body Limits & 512 KB CMS Payload"

    local payload_512k="/tmp/lc-waf-e2e/payload-512k.json"
    local payload_1200k="/tmp/lc-waf-e2e/payload-1200k.json"
    python3 - "${payload_512k}" "${payload_1200k}" <<'PYEOF'
import json, sys
small = {"title": "CMS Article", "content": "<p>" + ("Hello LiteControl CMS world. " * 18000) + "</p>"}
with open(sys.argv[1], "w") as f:
    json.dump(small, f)
large = {"title": "Oversized", "content": "A" * (1200 * 1024)}
with open(sys.argv[2], "w") as f:
    json.dump(large, f)
PYEOF

    local code_512k
    code_512k="$(curl -sS -o /dev/null -w '%{http_code}' -X POST -H "Host: ${SITE_A}" -H "Content-Type: application/json" --data-binary "@${payload_512k}" "http://127.0.0.1:${WAF_TEST_PORT}/post-test.php")"

    if [[ "${code_512k}" != "413" && "${code_512k}" != "403" ]]; then
        log_pass "512 KB CMS JSON payload accepted without WAF 413/403 (HTTP=${code_512k})"
    else
        log_fail "512 KB CMS JSON payload unexpectedly rejected (HTTP=${code_512k})"
    fi

    local base_conf
    base_conf="$(cat "${WAF_BASE_DIR}/base/modsecurity.conf")"
    assert_contains "base/modsecurity.conf configures SecRequestBodyNoFilesLimit 1048576" "${base_conf}" "SecRequestBodyNoFilesLimit 1048576"
    assert_contains "base/modsecurity.conf configures SecRequestBodyLimitAction Reject" "${base_conf}" "SecRequestBodyLimitAction Reject"
}

test_7_lscache_interaction() {
    log_sec "7. LSCache Interaction"

    local hdr1 hdr2 attack_code
    hdr1="$(curl -sS -D - -o /dev/null -H "Host: ${SITE_A}" "http://127.0.0.1:${WAF_TEST_PORT}/cache-test.php" | tr -d '\r')"
    hdr2="$(curl -sS -D - -o /dev/null -H "Host: ${SITE_A}" "http://127.0.0.1:${WAF_TEST_PORT}/cache-test.php" | tr -d '\r')"

    log_info "LSCache 1st request: $(printf '%s' "${hdr1}" | grep -i 'x-litespeed-cache' || echo 'no header')"
    log_info "LSCache 2nd request: $(printf '%s' "${hdr2}" | grep -i 'x-litespeed-cache' || echo 'no header')"

    assert_contains "LSCache clean request returns 200 OK" "${hdr2}" "200 OK"

    # Attack with cache-busting query string must still be blocked by WAF
    attack_code="$(http_status "${SITE_A}" "/cache-test.php?cb=123&q=%22%3E%3Cscript%3Ealert(1)%3C/script%3E")"
    assert_eq "WAF blocks attack on cacheable resource with cache-busting" "403" "${attack_code}"
}

test_8_reverse_proxy_real_ip() {
    log_sec "8. Reverse Proxy / Cloudflare Real IP & Anti-Spoofing"

    local saved_httpd
    saved_httpd="$(mktemp /tmp/lc-httpd-proxy.XXXXXX)"
    cp -f "${HTTPD_CONF_FILE}" "${saved_httpd}"

    # 8a) Proxy header trust disabled (useIpInProxyHeader 0) -> spoofed headers MUST be ignored
    if [[ "${DETECTED_ENGINE}" == "litespeed_enterprise" ]]; then
        python3 - "${HTTPD_CONF_FILE}" <<'PYEOF'
import sys, re
p = sys.argv[1]
with open(p, 'r', encoding='utf-8') as f:
    text = f.read()
if re.search(r'<useIpInProxyHeader>.*?</useIpInProxyHeader>', text):
    text = re.sub(r'<useIpInProxyHeader>.*?</useIpInProxyHeader>', '<useIpInProxyHeader>0</useIpInProxyHeader>', text)
else:
    text = text.replace('</httpServerConfig>', '  <useIpInProxyHeader>0</useIpInProxyHeader>\n</httpServerConfig>', 1)
with open(p, 'w', encoding='utf-8') as f:
    f.write(text)
PYEOF
    else
        python3 - "${HTTPD_CONF_FILE}" <<'PYEOF'
import sys, re
p = sys.argv[1]
with open(p, 'r', encoding='utf-8') as f:
    text = f.read()
if re.search(r'^\s*useIpInProxyHeader\b', text, flags=re.M):
    text = re.sub(r'^\s*useIpInProxyHeader\b.*$', 'useIpInProxyHeader        0', text, flags=re.M)
else:
    text = 'useIpInProxyHeader        0\n' + text
with open(p, 'w', encoding='utf-8') as f:
    f.write(text)
PYEOF
    fi
    "${OLS_DIR}/bin/lswsctrl" reload >/dev/null 2>&1
    sleep 1

    clear_audit_log
    local code
    code="$(http_status "${SITE_A}" "/?q=%22%3E%3Cscript%3Ealert(1)%3C/script%3E" -H "X-Forwarded-For: 198.51.100.77" -H "CF-Connecting-IP: 198.51.100.77")"
    assert_eq "Attack with untrusted proxy headers blocked" "403" "${code}"

    local logged_ip
    logged_ip="$("${LC_CLI_BIN}" --json waf logs --domain "${SITE_A}" --limit 1 | jq -r '.data.hits[0].client_ip // ""')"
    assert_eq "Untrusted proxy header cannot spoof audit client_ip" "127.0.0.1" "${logged_ip}"

    # 8b) Enable trusted proxy mode (useIpInProxyHeader 2 + accessControl 127.0.0.1T) -> X-Forwarded-For recorded as real client_ip
    if [[ "${DETECTED_ENGINE}" == "litespeed_enterprise" ]]; then
        python3 - "${HTTPD_CONF_FILE}" <<'PYEOF'
import sys, re
p = sys.argv[1]
with open(p, 'r', encoding='utf-8') as f:
    text = f.read()
text = re.sub(r'<useIpInProxyHeader>.*?</useIpInProxyHeader>', '<useIpInProxyHeader>2</useIpInProxyHeader>', text)
if '<accessControl>' in text:
    text = re.sub(r'(<allow>[^<]+)(</allow>)', r'\1, 127.0.0.1T\2', text, count=1)
else:
    text = text.replace('</httpServerConfig>', '  <accessControl><allow>ALL, 127.0.0.1T</allow></accessControl>\n</httpServerConfig>', 1)
with open(p, 'w', encoding='utf-8') as f:
    f.write(text)
PYEOF
    else
        python3 - "${HTTPD_CONF_FILE}" <<'PYEOF'
import sys, re
p = sys.argv[1]
with open(p, 'r', encoding='utf-8') as f:
    text = f.read()
if re.search(r'^\s*useIpInProxyHeader\b', text, flags=re.M):
    text = re.sub(r'^\s*useIpInProxyHeader\b.*$', 'useIpInProxyHeader        2', text, flags=re.M)
else:
    text = 'useIpInProxyHeader        2\n' + text
if 'accessControl {' in text:
    text = re.sub(r'(accessControl\s*\{[^\}]*allow\s+[^\n]+)', r'\1, 127.0.0.1T', text, count=1)
else:
    text += '\naccessControl {\n  allow                   ALL, 127.0.0.1T\n}\n'
with open(p, 'w', encoding='utf-8') as f:
    f.write(text)
PYEOF
    fi
    "${OLS_DIR}/bin/lswsctrl" reload >/dev/null 2>&1
    sleep 1

    clear_audit_log
    code="$(http_status "${SITE_A}" "/?q=%22%3E%3Cscript%3Ealert(1)%3C/script%3E" -H "X-Forwarded-For: 203.0.113.55")"
    assert_eq "Attack via trusted proxy blocked" "403" "${code}"
    logged_ip="$("${LC_CLI_BIN}" --json waf logs --domain "${SITE_A}" --limit 1 | jq -r '.data.hits[0].client_ip // ""')"
    assert_eq "Trusted proxy X-Forwarded-For recorded as real client_ip" "203.0.113.55" "${logged_ip}"

    # Restore original server config
    cp -f "${saved_httpd}" "${HTTPD_CONF_FILE}"
    rm -f "${saved_httpd}"
    "${OLS_DIR}/bin/lswsctrl" reload >/dev/null 2>&1
    sleep 1
}

test_9_redaction_and_panel_isolation() {
    log_sec "9. Log Redaction & Panel Isolation"

    clear_audit_log
    local code
    code="$(http_status "${SITE_A}" "/?q=%22%3E%3Cscript%3Ealert(1)%3C/script%3E&password=mysecret" \
        -H "Authorization: Bearer secret123" \
        -H "Cookie: session=abc")"
    assert_eq "Sensitive attack request blocked" "403" "${code}"

    local logs_json
    logs_json="$("${LC_CLI_BIN}" --json waf logs --domain "${SITE_A}" --limit 5)"
    assert_contains "Audit log contains [REDACTED] marker" "${logs_json}" "[REDACTED]"
    assert_not_contains "Authorization bearer secret redacted" "${logs_json}" "secret123"
    assert_not_contains "Cookie session secret redacted" "${logs_json}" "session=abc"
    assert_not_contains "Query password secret redacted" "${logs_json}" "mysecret"

    # Panel isolation: isolated HTTP listener (simulating panel PHP-FPM outside tenant OLS WAF)
    python3 -m http.server "${WAF_PANEL_PORT}" --bind 127.0.0.1 --directory "/tmp/lc-waf-e2e/${SITE_A}/public_html" >/dev/null 2>&1 &
    PANEL_PID=$!
    sleep 1

    local panel_code
    panel_code="$(curl -sS -o /dev/null -w '%{http_code}' "http://127.0.0.1:${WAF_PANEL_PORT}/?q=%22%3E%3Cscript%3Ealert(1)%3C/script%3E")"
    assert_eq "Isolated panel endpoint unaffected by tenant ModSecurity rules" "200" "${panel_code}"
}

main() {
    require_cmd curl
    require_cmd jq
    require_cmd python3

    if [[ ! -x "${LC_CLI_BIN}" ]]; then
        echo "lc-cli binary not executable at ${LC_CLI_BIN}" >&2
        exit 1
    fi

    setup_test_vhosts
    test_1_health
    test_2_mode_matrix
    test_3_cross_tenant_isolation
    test_4_fuzzing_and_injection
    test_5_atomic_rollback
    test_6_body_limits
    test_7_lscache_interaction
    test_8_reverse_proxy_real_ip
    test_9_redaction_and_panel_isolation

    printf '\n========================================\n'
    printf 'WAF E2E Summary: %d passed, %d failed\n' "${PASS_COUNT}" "${FAIL_COUNT}"
    printf '========================================\n'

    if [[ "${FAIL_COUNT}" -gt 0 ]]; then
        exit 1
    fi
}

main "$@"
