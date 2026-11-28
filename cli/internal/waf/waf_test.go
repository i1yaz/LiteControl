package waf

import (
	"strings"
	"testing"
)

func TestRenderBaseModSecurityConf_DefaultsAndSerialAuditLog(t *testing.T) {
	layout := DefaultSharedWafLayout()
	cfg := DefaultGlobalWafConfig()

	out, err := RenderBaseModSecurityConf(layout, cfg, RenderOptions{})
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}

	required := []string{
		"SecRuleEngine DetectionOnly",
		"SecRequestBodyAccess On",
		"SecRequestBodyLimit 13107200",
		"SecRequestBodyNoFilesLimit 1048576",
		"SecRequestBodyLimitAction Reject",
		"SecResponseBodyAccess Off",
		"SecAuditEngine RelevantOnly",
		"SecAuditLogRelevantStatus \"^(?:5|4(?!04))\"",
		"SecAuditLogParts ABIJDEFHZ",
		"SecAuditLogType Serial",
		"SecAuditLog /var/log/litecontrol/waf/modsec_audit.log",
		"SecTmpDir /var/lib/litecontrol/waf/tmp",
		"SecDataDir /var/lib/litecontrol/waf/data",
	}
	for _, want := range required {
		if !strings.Contains(out, want) {
			t.Errorf("expected base/modsecurity.conf to contain %q\ngot:\n%s", want, out)
		}
	}

	// Default MUST NOT hardcode SecAuditLogFormat JSON without YAJL verification.
	if strings.Contains(out, "SecAuditLogFormat JSON") {
		t.Errorf("expected SecAuditLogFormat JSON to be omitted by default")
	}

	assertEngineAgnostic(t, "base/modsecurity.conf", out)

	// When engine confirms JSON audit log capability, include SecAuditLogFormat JSON.
	outJSON, err := RenderBaseModSecurityConf(layout, cfg, RenderOptions{UseJSONAuditLog: true})
	if err != nil {
		t.Fatalf("unexpected error with JSON audit log: %v", err)
	}
	if !strings.Contains(outJSON, "SecAuditLogFormat JSON") {
		t.Errorf("expected SecAuditLogFormat JSON when UseJSONAuditLog is true")
	}
}

func TestRenderCrsSetupConf_ResponseInspectionOptOutAndPLInvariants(t *testing.T) {
	cfg := DefaultGlobalWafConfig()
	cfg.ParanoiaLevel = 2
	cfg.DetectionParanoiaLevel = 3
	cfg.ResponseInspectionEnabled = false

	out, err := RenderCrsSetupConf(cfg, RenderOptions{})
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}

	required := []string{
		"ver:'OWASP_CRS/4.25.2'",
		"setvar:tx.blocking_paranoia_level=2",
		"setvar:tx.detection_paranoia_level=3",
		"setvar:tx.inbound_anomaly_score_threshold=5",
		"setvar:tx.outbound_anomaly_score_threshold=4",
		"id:900500",
		"setvar:tx.crs_skip_response_analysis=1",
		"setvar:tx.crs_setup_version=4252",
		"tx.allow_method_override_parameter",
	}
	for _, want := range required {
		if !strings.Contains(out, want) {
			t.Errorf("expected crs-setup.conf to contain %q\ngot:\n%s", want, out)
		}
	}
	assertEngineAgnostic(t, "crs-setup.conf", out)

	// When response inspection is enabled, 900500 opt-out must NOT be rendered.
	cfg.ResponseInspectionEnabled = true
	outRespOn, err := RenderCrsSetupConf(cfg, RenderOptions{})
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	if strings.Contains(outRespOn, "tx.crs_skip_response_analysis=1") {
		t.Errorf("expected 900500 opt-out to be omitted when response_inspection_enabled=true")
	}

	// Invalid detection_paranoia_level < paranoia_level must be rejected.
	cfg.ParanoiaLevel = 3
	cfg.DetectionParanoiaLevel = 2
	if _, err := RenderCrsSetupConf(cfg, RenderOptions{}); err == nil {
		t.Fatalf("expected error when detection_paranoia_level < paranoia_level")
	}
}

func TestRenderDeterminismAndRulePlacement(t *testing.T) {
	layout := DefaultSharedWafLayout()
	globalA := DefaultGlobalWafConfig()
	globalA.Mode = ModeOn
	globalA.GlobalDisabledRuleIDs = []int{942100, 941100, 942100}

	globalB := DefaultGlobalWafConfig()
	globalB.Mode = ModeOn
	globalB.GlobalDisabledRuleIDs = []int{941100, 942100}

	afterA, err := RenderGlobalAfterConf(globalA)
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	afterB, err := RenderGlobalAfterConf(globalB)
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	if afterA != afterB {
		t.Fatalf("expected deterministic global-after.conf:\nA:\n%s\nB:\n%s", afterA, afterB)
	}
	if strings.Index(afterA, "SecRuleRemoveById 941100") >= strings.Index(afterA, "SecRuleRemoveById 942100") {
		t.Errorf("expected sorted SecRuleRemoveById directives in global-after.conf")
	}
	assertEngineAgnostic(t, "global-after.conf", afterA)

	domA := DomainWafConfig{
		Domain:          "example.com",
		Mode:            ModeInherit,
		DisabledRuleIDs: []int{942100, 941100},
		URIExclusions: []URIExclusion{
			{ID: "u2", ModSecRuleID: 1000002, URIPrefix: "/api/webhook", RuleID: 920420},
			{ID: "u1", ModSecRuleID: 1000001, URIPrefix: "/wp-admin/post.php", RuleID: 941160},
		},
	}
	domB := DomainWafConfig{
		Domain:          "example.com",
		Mode:            ModeInherit,
		DisabledRuleIDs: []int{941100, 942100},
		URIExclusions: []URIExclusion{
			{ID: "u1", ModSecRuleID: 1000001, URIPrefix: "/wp-admin/post.php", RuleID: 941160},
			{ID: "u2", ModSecRuleID: 1000002, URIPrefix: "/api/webhook", RuleID: 920420},
		},
	}

	beforeA, err := RenderDomainBeforeConf(globalA, domA)
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	beforeB, err := RenderDomainBeforeConf(globalA, domB)
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	if beforeA != beforeB {
		t.Fatalf("expected deterministic domain before.conf:\nA:\n%s\nB:\n%s", beforeA, beforeB)
	}
	if !strings.Contains(beforeA, `SecRule REQUEST_URI "@beginsWith /wp-admin/post.php" "id:1000001,phase:1,pass,nolog,ctl:ruleRemoveById=941160"`) {
		t.Errorf("unexpected domain before.conf:\n%s", beforeA)
	}
	assertEngineAgnostic(t, "domain before.conf", beforeA)

	domAfter, err := RenderDomainAfterConf(globalA, domA)
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	if !strings.Contains(domAfter, "SecRuleRemoveById 941100\nSecRuleRemoveById 942100") {
		t.Errorf("unexpected domain after.conf:\n%s", domAfter)
	}
	assertEngineAgnostic(t, "domain after.conf", domAfter)

	vhostWaf, err := RenderDomainVhostWafConf(layout, globalA, domA)
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	for _, want := range []string{
		"SecRuleEngine On",
		"Include /etc/litecontrol/waf/domains/example.com/before.conf",
		"Include /etc/litecontrol/waf/domains/example.com/after.conf",
	} {
		if !strings.Contains(vhostWaf, want) {
			t.Errorf("expected vhost-waf.conf to contain %q\ngot:\n%s", want, vhostWaf)
		}
	}
	assertEngineAgnostic(t, "vhost-waf.conf", vhostWaf)

	// Host-conditioned pre-CRS global-before.conf for OLS phase:1 911xxx/920xxx ordering.
	globalBefore, err := RenderGlobalBeforeConf(globalA, []DomainWafConfig{domA})
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	if !strings.Contains(globalBefore, `SecRule REQUEST_HEADERS:Host "@rx ^(?i:example\.com)(?::[0-9]+)?$"`) ||
		!strings.Contains(globalBefore, `"id:1000001,phase:1,pass,nolog,chain"`) ||
		!strings.Contains(globalBefore, `SecRule REQUEST_URI "@beginsWith /wp-admin/post.php" "ctl:ruleRemoveById=941160"`) {
		t.Errorf("unexpected global-before.conf:\n%s", globalBefore)
	}
	assertEngineAgnostic(t, "global-before.conf", globalBefore)
}

func TestModeHierarchyEnforcement(t *testing.T) {
	cases := []struct {
		server  WafMode
		domain  WafMode
		want    WafMode
		wantErr bool
	}{
		{ModeOn, ModeInherit, ModeOn, false},
		{ModeOn, ModeOn, ModeOn, false},
		{ModeOn, ModeDetectionOnly, ModeDetectionOnly, false},
		{ModeOn, ModeOff, ModeOff, false},
		{ModeDetectionOnly, ModeInherit, ModeDetectionOnly, false},
		{ModeDetectionOnly, ModeDetectionOnly, ModeDetectionOnly, false},
		{ModeDetectionOnly, ModeOff, ModeOff, false},
		{ModeDetectionOnly, ModeOn, "", true},
		{ModeOff, ModeInherit, ModeOff, false},
		{ModeOff, ModeOff, ModeOff, false},
		{ModeOff, ModeDetectionOnly, "", true},
		{ModeOff, ModeOn, "", true},
	}

	for _, tc := range cases {
		got, err := ResolveEffectiveMode(tc.server, tc.domain)
		if tc.wantErr {
			if err == nil {
				t.Errorf("ResolveEffectiveMode(%q, %q): expected error, got %q", tc.server, tc.domain, got)
			}
			continue
		}
		if err != nil {
			t.Errorf("ResolveEffectiveMode(%q, %q): unexpected error: %v", tc.server, tc.domain, err)
		}
		if got != tc.want {
			t.Errorf("ResolveEffectiveMode(%q, %q) = %q, want %q", tc.server, tc.domain, got, tc.want)
		}
	}
}

func TestProtectedRuleIDsAndPrivateExclusionRange(t *testing.T) {
	protected := []int{
		900000, 900110, 900500, 900990, 901001, 901999,
		949110, 959100, 980130, 980140,
		0, -1, 99999, 1000000,
	}
	for _, id := range protected {
		if err := ValidateRuleID(id); err == nil {
			t.Errorf("expected ValidateRuleID(%d) to fail", id)
		}
	}

	allowed := []int{911100, 920350, 930100, 932100, 941100, 942100}
	for _, id := range allowed {
		if err := ValidateRuleID(id); err != nil {
			t.Errorf("expected ValidateRuleID(%d) to succeed, got: %v", id, err)
		}
	}

	// Private modsec_rule_id range 1000000..1999999
	for _, bad := range []int{0, 941100, 999999, 2000000} {
		if err := ValidateModSecExclusionID(bad); err == nil {
			t.Errorf("expected ValidateModSecExclusionID(%d) to fail", bad)
		}
	}
	for _, good := range []int{1000000, 1000042, 1999999} {
		if err := ValidateModSecExclusionID(good); err != nil {
			t.Errorf("expected ValidateModSecExclusionID(%d) to succeed, got: %v", good, err)
		}
	}
}

func TestInjectionAndPathTraversalFuzzing(t *testing.T) {
	badURIs := []string{
		"",
		"wp-admin/post.php",
		"/test`SecRuleEngine Off`",
		"/test\" id:999",
		"/test' OR '1'='1",
		"/test\nSecRuleEngine Off",
		"/test\r\nSecRuleEngine Off",
		"/test;rm -rf /",
		"/test\\escaped",
		"/test with spaces",
		"/../etc/passwd",
		"/wp-admin/../../secret",
		"/" + strings.Repeat("a", MaxURIPrefixLength),
	}
	for _, uri := range badURIs {
		if err := ValidateURIPrefix(uri); err == nil {
			t.Errorf("expected ValidateURIPrefix(%q) to fail", uri)
		}
	}

	goodURIs := []string{"/", "/wp-admin/post.php", "/api/v1/webhooks/stripe", "/files/upload_handler.php"}
	for _, uri := range goodURIs {
		if err := ValidateURIPrefix(uri); err != nil {
			t.Errorf("expected ValidateURIPrefix(%q) to succeed, got: %v", uri, err)
		}
	}

	badDomains := []string{
		"",
		"../etc/passwd",
		"example.com/../../etc",
		"EXAMPLE.COM",
		"example.com\nSecRuleEngine Off",
		"example.com`id`",
		"localhost",
		"-bad.example.com",
	}
	for _, d := range badDomains {
		if err := ValidateDomainName(d); err == nil {
			t.Errorf("expected ValidateDomainName(%q) to fail", d)
		}
	}
}

func TestCRSUpstreamReadOnlyIsolation(t *testing.T) {
	layout := DefaultSharedWafLayout()

	if err := AssertWritablePath(layout, "/etc/litecontrol/waf/crs/upstream"); err == nil {
		t.Errorf("expected crs/upstream root to be read-only")
	}
	if err := AssertWritablePath(layout, "/etc/litecontrol/waf/crs/upstream/rules/REQUEST-941-APPLICATION-ATTACK-XSS.conf"); err == nil {
		t.Errorf("expected file inside crs/upstream to be read-only")
	}
	if err := AssertWritablePath(layout, layout.CRSSetupConfPath()); err != nil {
		t.Errorf("expected crs-setup.conf to be writable, got: %v", err)
	}
	if err := AssertWritablePath(layout, layout.BaseModSecurityConfPath()); err != nil {
		t.Errorf("expected base/modsecurity.conf to be writable, got: %v", err)
	}
}

func assertEngineAgnostic(t *testing.T, name, content string) {
	t.Helper()
	forbidden := []string{
		"module mod_security",
		"modsecurity_rules",
		"`",
		"vhconf.conf",
		"httpd_config.conf",
		"<security>",
		"</security>",
	}
	for _, f := range forbidden {
		if strings.Contains(content, f) {
			t.Errorf("%s contains engine-specific syntax %q", name, f)
		}
	}
}
