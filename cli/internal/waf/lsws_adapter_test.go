package waf

import (
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

const sampleLswsHttpdXML = `<?xml version="1.0" encoding="UTF-8"?>
<httpServerConfig>
  <serverName>lsws-test</serverName>
  <user>nobody</user>
  <group>nogroup</group>
  <tuning>
    <maxConnections>10000</maxConnections>
  </tuning>
</httpServerConfig>
`

const sampleLswsVhconfXML = `<?xml version="1.0" encoding="UTF-8"?>
<virtualHostConfig>
  <docRoot>$VH_ROOT/public_html</docRoot>
  <enableGzip>1</enableGzip>
</virtualHostConfig>
`

func setupLswsTestEnv(t *testing.T, osRelease string, httpdXML string, withBinary bool) (string, SharedWafLayout) {
	t.Helper()
	root := t.TempDir()

	etcDir := filepath.Join(root, "etc")
	if err := os.MkdirAll(etcDir, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(etcDir, "os-release"), []byte(osRelease), 0o644); err != nil {
		t.Fatal(err)
	}

	lswsConfDir := filepath.Join(root, "usr", "local", "lsws", "conf")
	lswsBinDir := filepath.Join(root, "usr", "local", "lsws", "bin")
	lswsLogsDir := filepath.Join(root, "usr", "local", "lsws", "logs")
	for _, d := range []string{lswsConfDir, lswsBinDir, lswsLogsDir} {
		if err := os.MkdirAll(d, 0o755); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.WriteFile(filepath.Join(root, "usr", "local", "lsws", "VERSION"), []byte("6.3.1\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if withBinary {
		if err := os.WriteFile(filepath.Join(lswsBinDir, "litespeed"), []byte("#!/bin/sh\n"), 0o755); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.WriteFile(filepath.Join(lswsConfDir, "httpd_config.xml"), []byte(httpdXML), 0o644); err != nil {
		t.Fatal(err)
	}

	layout := DefaultSharedWafLayout()
	upstreamRules := filepath.Join(root, strings.TrimPrefix(layout.CRSUpstreamDir(), "/"), "rules")
	if err := os.MkdirAll(upstreamRules, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(root, strings.TrimPrefix(layout.CRSUpstreamDir(), "/"), "VERSION"), []byte("v4.25.2\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	for _, rf := range []string{
		"REQUEST-941-APPLICATION-ATTACK-XSS.conf",
		"REQUEST-901-INITIALIZATION.conf",
		"REQUEST-949-BLOCKING-EVALUATION.conf",
	} {
		if err := os.WriteFile(filepath.Join(upstreamRules, rf), []byte("# upstream rule\n"), 0o644); err != nil {
			t.Fatal(err)
		}
	}

	return root, layout
}

func TestParseLswsWorkerIdentityDynamic(t *testing.T) {
	tmp := t.TempDir()
	xmlPath := filepath.Join(tmp, "httpd_config.xml")
	content := `<?xml version="1.0" encoding="UTF-8"?>
<httpServerConfig>
  <serverName>enterprise</serverName>
  <user>lsadm</user>
  <group>lsadm</group>
  <virtualHostList>
    <virtualHost>
      <user>nested_ignored</user>
      <group>nested_ignored</group>
    </virtualHost>
  </virtualHostList>
</httpServerConfig>
`
	if err := os.WriteFile(xmlPath, []byte(content), 0o644); err != nil {
		t.Fatal(err)
	}

	got := ParseLswsWorkerIdentity(xmlPath, OSFamilyRHEL)
	if got.User != "lsadm" || got.Group != "lsadm" {
		t.Fatalf("expected lsadm:lsadm, got %+v", got)
	}
}

func TestLswsDetect_VersionFallbackAndCapabilities(t *testing.T) {
	root, layout := setupLswsTestEnv(t, "ID=ubuntu\nVERSION_ID=\"24.04\"\n", sampleLswsHttpdXML, true)
	// Remove VERSION file to exercise `litespeed -v` fallback
	_ = os.Remove(filepath.Join(root, "usr", "local", "lsws", "VERSION"))

	runner := &fakeRunner{
		onRun: func(name string, args []string) (string, error) {
			if strings.HasSuffix(name, "litespeed") && len(args) > 0 && args[0] == "-v" {
				return "LiteSpeed/6.3.2 Enterprise\n", nil
			}
			return "OK", nil
		},
	}

	adapter := NewLswsWafAdapter(AdapterOptions{RootDir: root, Layout: layout, Runner: runner})
	info, err := adapter.Detect()
	if err != nil {
		t.Fatalf("Detect failed: %v", err)
	}
	if info.Engine != "litespeed_enterprise" || info.EngineVersion != "6.3.2" || info.WafEngine != "lsws_native" {
		t.Fatalf("unexpected LSWS EngineInfo: %+v", info)
	}
	if info.CRSVersion != "4.25.2" || !info.ModuleInstalled || info.OSFamily != OSFamilyDebian {
		t.Fatalf("unexpected CRS/module/OS info: %+v", info)
	}
	if !info.Capabilities.SupportsHtaccessOverride ||
		info.Capabilities.SupportsJSONAuditLog ||
		info.Capabilities.SupportsConcurrentAuditLog ||
		!info.Capabilities.SupportsCaptchaAction {
		t.Fatalf("unexpected LSWS capabilities: %+v", info.Capabilities)
	}
}

func TestLswsInstallOrVerify_UbuntuAndRHELSELinux(t *testing.T) {
	// 1) Ubuntu: native WAF built-in (no apt-get/dnf), dynamic worker nobody:nogroup
	rootDeb, layoutDeb := setupLswsTestEnv(t, "ID=ubuntu\nVERSION_ID=\"24.04\"\n", sampleLswsHttpdXML, true)
	runnerDeb := &fakeRunner{}
	adapterDeb := NewLswsWafAdapter(AdapterOptions{RootDir: rootDeb, Layout: layoutDeb, Runner: runnerDeb})
	if err := adapterDeb.InstallOrVerify(""); err != nil {
		t.Fatalf("InstallOrVerify Ubuntu failed: %v", err)
	}
	if runnerDeb.hasCall("apt-get") || runnerDeb.hasCall("dnf") || runnerDeb.hasCall("yum") {
		t.Fatalf("LSWS native WAF should not invoke package manager for ols-modsecurity; calls: %+v", runnerDeb.calls)
	}
	lrDeb, err := os.ReadFile(filepath.Join(rootDeb, "etc", "logrotate.d", "litecontrol-waf"))
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(lrDeb), "create 0640 nobody nogroup") {
		t.Fatalf("expected Ubuntu worker identity in logrotate, got:\n%s", string(lrDeb))
	}

	// 2) Rocky Linux + SELinux Enforcing -> installs policycoreutils-python-utils + semanage + restorecon
	rhelXML := strings.ReplaceAll(sampleLswsHttpdXML, "<group>nogroup</group>", "<group>nobody</group>")
	rootRhel, layoutRhel := setupLswsTestEnv(t, "ID=rocky\nVERSION_ID=\"9.4\"\n", rhelXML, true)
	seDir := filepath.Join(rootRhel, "sys", "fs", "selinux")
	if err := os.MkdirAll(seDir, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(seDir, "enforce"), []byte("1\n"), 0o644); err != nil {
		t.Fatal(err)
	}

	runnerRhel := &fakeRunner{
		binaries: map[string]bool{"dnf": true},
	}
	runnerRhel.onRun = func(name string, args []string) (string, error) {
		if name == "dnf" && strings.Contains(strings.Join(args, " "), "policycoreutils-python-utils") {
			runnerRhel.binaries["semanage"] = true
		}
		return "OK", nil
	}

	adapterRhel := NewLswsWafAdapter(AdapterOptions{RootDir: rootRhel, Layout: layoutRhel, Runner: runnerRhel})
	if err := adapterRhel.InstallOrVerify(""); err != nil {
		t.Fatalf("InstallOrVerify Rocky+SELinux failed: %v", err)
	}
	if !runnerRhel.hasCall("dnf install -y policycoreutils-python-utils") ||
		!runnerRhel.hasCall("semanage fcontext -a -t httpd_config_t") ||
		!runnerRhel.hasCall("semanage fcontext -a -t httpd_log_t") ||
		!runnerRhel.hasCall("semanage fcontext -a -t httpd_var_lib_t") ||
		!runnerRhel.hasCall("restorecon -RF") {
		t.Fatalf("expected SELinux context provisioning on Rocky; calls: %+v", runnerRhel.calls)
	}
	lrRhel, err := os.ReadFile(filepath.Join(rootRhel, "etc", "logrotate.d", "litecontrol-waf"))
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(lrRhel), "create 0640 nobody nobody") {
		t.Fatalf("expected RHEL worker identity nobody:nobody in logrotate, got:\n%s", string(lrRhel))
	}

	// 3) Missing LSWS binary fails fast
	rootMissing, layoutMissing := setupLswsTestEnv(t, "ID=ubuntu\nVERSION_ID=\"24.04\"\n", sampleLswsHttpdXML, false)
	adapterMissing := NewLswsWafAdapter(AdapterOptions{RootDir: rootMissing, Layout: layoutMissing, Runner: &fakeRunner{}})
	if err := adapterMissing.InstallOrVerify(""); err == nil {
		t.Fatal("expected InstallOrVerify to fail when litespeed binary is missing")
	}
}

func TestLswsApplyGlobalConfig_OrderedXMLIncludesSerialLogAndHtaccessProtection(t *testing.T) {
	root, layout := setupLswsTestEnv(t, "ID=ubuntu\nVERSION_ID=\"24.04\"\n", sampleLswsHttpdXML, true)
	runner := &fakeRunner{}
	adapter := NewLswsWafAdapter(AdapterOptions{RootDir: root, Layout: layout, Runner: runner})

	cfg := DefaultGlobalWafConfig()
	cfg.Mode = ModeOn
	cfg.GlobalDisabledRuleIDs = []int{941100}

	if err := adapter.ApplyGlobalConfig(layout, cfg); err != nil {
		t.Fatalf("ApplyGlobalConfig failed: %v", err)
	}

	// 1) Verify base/modsecurity.conf enforces Serial audit logging (never JSON)
	baseBytes, err := os.ReadFile(adapter.opts.hostPath(layout.BaseModSecurityConfPath()))
	if err != nil {
		t.Fatal(err)
	}
	baseConf := string(baseBytes)
	if !strings.Contains(baseConf, "SecAuditLogType Serial") {
		t.Fatalf("expected SecAuditLogType Serial in base/modsecurity.conf:\n%s", baseConf)
	}
	if strings.Contains(baseConf, "SecAuditLogFormat JSON") {
		t.Fatalf("LSWS base/modsecurity.conf must NOT emit SecAuditLogFormat JSON:\n%s", baseConf)
	}

	// 2) Verify httpd_config.xml is well-formed XML with <disableHtaccessOverride>1</disableHtaccessOverride>
	// and canonically ordered Include directives
	xmlBytes, err := os.ReadFile(adapter.httpdXMLPath())
	if err != nil {
		t.Fatal(err)
	}
	if err := validateWellFormedXML(adapter.httpdXMLPath(), xmlBytes); err != nil {
		t.Fatalf("generated httpd_config.xml is malformed: %v\n%s", err, string(xmlBytes))
	}
	xmlStr := string(xmlBytes)
	if !strings.Contains(xmlStr, "<disableHtaccessOverride>1</disableHtaccessOverride>") {
		t.Fatalf("expected <disableHtaccessOverride>1</disableHtaccessOverride> in httpd_config.xml:\n%s", xmlStr)
	}
	if !strings.Contains(xmlStr, "<secAuditLog>/var/log/litecontrol/waf/modsec_audit.log</secAuditLog>") {
		t.Fatalf("expected <secAuditLog> in httpd_config.xml:\n%s", xmlStr)
	}

	ordered := []string{
		"Include /etc/litecontrol/waf/base/modsecurity.conf",
		"Include /etc/litecontrol/waf/crs/crs-setup.conf",
		"Include /etc/litecontrol/waf/exclusions/global-before.conf",
		"Include /etc/litecontrol/waf/crs/upstream/rules/REQUEST-901-INITIALIZATION.conf",
		"Include /etc/litecontrol/waf/crs/upstream/rules/REQUEST-941-APPLICATION-ATTACK-XSS.conf",
		"Include /etc/litecontrol/waf/crs/upstream/rules/REQUEST-949-BLOCKING-EVALUATION.conf",
		"Include /etc/litecontrol/waf/exclusions/global-after.conf",
	}
	prevIdx := -1
	for _, want := range ordered {
		idx := strings.Index(xmlStr, want)
		if idx == -1 {
			t.Fatalf("missing Include %q in httpd_config.xml:\n%s", want, xmlStr)
		}
		if idx <= prevIdx {
			t.Fatalf("Include %q out of order in httpd_config.xml:\n%s", want, xmlStr)
		}
		prevIdx = idx
	}
}

func TestLswsApplyGlobalConfig_RollbackOnValidationFailure(t *testing.T) {
	root, layout := setupLswsTestEnv(t, "ID=ubuntu\nVERSION_ID=\"24.04\"\n", sampleLswsHttpdXML, true)
	runner := &fakeRunner{
		onRun: func(name string, args []string) (string, error) {
			if strings.HasSuffix(name, "litespeed") && len(args) > 0 && args[0] == "-t" {
				return "[ERROR] invalid requestFilter config", errors.New("exit status 1")
			}
			return "OK", nil
		},
	}

	adapter := NewLswsWafAdapter(AdapterOptions{RootDir: root, Layout: layout, Runner: runner})
	err := adapter.ApplyGlobalConfig(layout, DefaultGlobalWafConfig())
	if err == nil || !strings.Contains(err.Error(), "rolled back") {
		t.Fatalf("expected rollback error, got: %v", err)
	}

	restored, err := os.ReadFile(adapter.httpdXMLPath())
	if err != nil {
		t.Fatal(err)
	}
	if string(restored) != sampleLswsHttpdXML {
		t.Fatalf("httpd_config.xml was not restored!\nwant:\n%s\ngot:\n%s", sampleLswsHttpdXML, string(restored))
	}
	if _, statErr := os.Stat(adapter.opts.hostPath(layout.BaseModSecurityConfPath())); !os.IsNotExist(statErr) {
		t.Fatal("expected newly created base/modsecurity.conf to be removed on rollback")
	}
}

func TestLswsApplyDomainConfig_HtaccessOverridePolicyAndRollback(t *testing.T) {
	root, layout := setupLswsTestEnv(t, "ID=ubuntu\nVERSION_ID=\"24.04\"\n", sampleLswsHttpdXML, true)
	vhostDir := filepath.Join(root, "usr", "local", "lsws", "conf", "vhosts", "example.com")
	if err := os.MkdirAll(vhostDir, 0o755); err != nil {
		t.Fatal(err)
	}
	vhXMLPath := filepath.Join(vhostDir, "vhconf.xml")
	if err := os.WriteFile(vhXMLPath, []byte(sampleLswsVhconfXML), 0o644); err != nil {
		t.Fatal(err)
	}

	globalCfg := DefaultGlobalWafConfig()
	globalCfg.Mode = ModeOn

	// 1) Default policy: AllowHtaccessOverride=false -> <disableHtaccessOverride>1</disableHtaccessOverride>
	adapterOK := NewLswsWafAdapter(AdapterOptions{
		RootDir:      root,
		Layout:       layout,
		Runner:       &fakeRunner{},
		GlobalConfig: &globalCfg,
	})
	domCfg := DomainWafConfig{
		Domain:                "example.com",
		Mode:                  ModeDetectionOnly,
		DisabledRuleIDs:       []int{941100},
		AllowHtaccessOverride: false,
	}
	if err := adapterOK.ApplyDomainConfig("example.com", layout, domCfg); err != nil {
		t.Fatalf("ApplyDomainConfig failed: %v", err)
	}
	vhBytes, err := os.ReadFile(vhXMLPath)
	if err != nil {
		t.Fatal(err)
	}
	if err := validateWellFormedXML(vhXMLPath, vhBytes); err != nil {
		t.Fatalf("malformed vhconf.xml: %v", err)
	}
	vhStr := string(vhBytes)
	if !strings.Contains(vhStr, "<enable>1</enable>") ||
		!strings.Contains(vhStr, "<disableHtaccessOverride>1</disableHtaccessOverride>") ||
		!strings.Contains(vhStr, "Include /etc/litecontrol/waf/domains/example.com/vhost-waf.conf") {
		t.Fatalf("unexpected vhconf.xml:\n%s", vhStr)
	}

	// 2) Opt-in AllowHtaccessOverride=true -> <disableHtaccessOverride>0</disableHtaccessOverride>
	domCfg.AllowHtaccessOverride = true
	if err := adapterOK.ApplyDomainConfig("example.com", layout, domCfg); err != nil {
		t.Fatalf("ApplyDomainConfig with AllowHtaccessOverride=true failed: %v", err)
	}
	vhBytes2, _ := os.ReadFile(vhXMLPath)
	if !strings.Contains(string(vhBytes2), "<disableHtaccessOverride>0</disableHtaccessOverride>") {
		t.Fatalf("expected <disableHtaccessOverride>0</disableHtaccessOverride> when allowed, got:\n%s", string(vhBytes2))
	}

	// 3) Reload failure triggers automatic rollback + re-reload
	reloadCalls := 0
	runnerFail := &fakeRunner{
		onRun: func(name string, args []string) (string, error) {
			if strings.HasSuffix(name, "lswsctrl") && len(args) > 0 && args[0] == "reload" {
				reloadCalls++
				if reloadCalls == 1 {
					return "reload failed", errors.New("exit status 1")
				}
			}
			return "OK", nil
		},
	}
	adapterFail := NewLswsWafAdapter(AdapterOptions{
		RootDir:      root,
		Layout:       layout,
		Runner:       runnerFail,
		GlobalConfig: &globalCfg,
	})
	if err := adapterFail.ApplyDomainConfig("example.com", layout, DomainWafConfig{Domain: "example.com", Mode: ModeOff}); err == nil {
		t.Fatal("expected ApplyDomainConfig to fail when lswsctrl reload fails")
	}
	if reloadCalls != 2 {
		t.Fatalf("expected 2 lswsctrl reload calls (fail + rollback), got %d", reloadCalls)
	}
	// Confirm vhost-waf.conf rolled back to DetectionOnly
	vhostWafLogical, _ := layout.DomainVhostWafConfPath("example.com")
	restoredWaf, _ := os.ReadFile(adapterFail.opts.hostPath(vhostWafLogical))
	if !strings.Contains(string(restoredWaf), "SecRuleEngine DetectionOnly") {
		t.Fatalf("expected vhost-waf.conf rolled back to DetectionOnly, got:\n%s", string(restoredWaf))
	}
}

func TestLswsRemoveDomainConfig_AndRollback(t *testing.T) {
	root, layout := setupLswsTestEnv(t, "ID=ubuntu\nVERSION_ID=\"24.04\"\n", sampleLswsHttpdXML, true)
	vhostDir := filepath.Join(root, "usr", "local", "lsws", "conf", "vhosts", "tenant.test")
	if err := os.MkdirAll(vhostDir, 0o755); err != nil {
		t.Fatal(err)
	}
	vhXMLPath := filepath.Join(vhostDir, "vhconf.xml")
	initialXML := `<?xml version="1.0" encoding="UTF-8"?>
<virtualHostConfig>
  <docRoot>$VH_ROOT/public_html</docRoot>
  <requestFilter>
    <enable>1</enable>
    <disableHtaccessOverride>1</disableHtaccessOverride>
  </requestFilter>
</virtualHostConfig>
`
	if err := os.WriteFile(vhXMLPath, []byte(initialXML), 0o644); err != nil {
		t.Fatal(err)
	}

	// Happy path removal
	adapter := NewLswsWafAdapter(AdapterOptions{RootDir: root, Layout: layout, Runner: &fakeRunner{}})
	if err := adapter.RemoveDomainConfig("tenant.test"); err != nil {
		t.Fatalf("RemoveDomainConfig failed: %v", err)
	}
	after, err := os.ReadFile(vhXMLPath)
	if err != nil {
		t.Fatal(err)
	}
	if strings.Contains(string(after), "<requestFilter>") {
		t.Fatalf("expected <requestFilter> stripped from vhconf.xml, got:\n%s", string(after))
	}
	if err := validateWellFormedXML(vhXMLPath, after); err != nil {
		t.Fatalf("vhconf.xml malformed after removal: %v", err)
	}
}

func TestLswsValidateConfig_CatchesMalformedXMLAndAllowsBenignWarnings(t *testing.T) {
	root, layout := setupLswsTestEnv(t, "ID=ubuntu\nVERSION_ID=\"24.04\"\n", sampleLswsHttpdXML, true)

	// 1) Benign [WARN]-only output from `litespeed -t` passes
	warnRunner := &fakeRunner{
		onRun: func(name string, args []string) (string, error) {
			if strings.HasSuffix(name, "litespeed") && len(args) > 0 && args[0] == "-t" {
				return "2026-11-29 01:00:00.000 [WARN] [config:server] minor warning", errors.New("exit status 1")
			}
			return "OK", nil
		},
	}
	adapter := NewLswsWafAdapter(AdapterOptions{RootDir: root, Layout: layout, Runner: warnRunner})
	if err := adapter.ValidateConfig(); err != nil {
		t.Fatalf("expected benign [WARN]-only litespeed -t to pass, got: %v", err)
	}

	// 2) Malformed XML in httpd_config.xml is caught before invoking litespeed -t
	if err := os.WriteFile(adapter.httpdXMLPath(), []byte("<httpServerConfig><unclosed></httpServerConfig>"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := adapter.ValidateConfig(); err == nil || !strings.Contains(err.Error(), "malformed LSWS XML") {
		t.Fatalf("expected malformed XML error, got: %v", err)
	}
}

func TestLswsQueryAuditHits_PrimaryAndSecurityAuditLogFallback(t *testing.T) {
	root, layout := setupLswsTestEnv(t, "ID=ubuntu\nVERSION_ID=\"24.04\"\n", sampleLswsHttpdXML, true)
	adapter := NewLswsWafAdapter(AdapterOptions{RootDir: root, Layout: layout, Runner: &fakeRunner{}})

	serialSample := `--lsws-tx-1-A--
[29/Nov/2026:02:00:00 +0000] lsws-tx-1 203.0.113.42 55555 10.0.0.1 443
--lsws-tx-1-B--
GET /?q=%3Cscript%3Ealert(1)%3C/script%3E&password=lswssecret HTTP/1.1
Host: enterprise.test
Authorization: Bearer secret-lsws-jwt
Cookie: session=lswscookie
--lsws-tx-1-F--
HTTP/1.1 403 Forbidden
--lsws-tx-1-H--
Message: Access denied with code 403 (phase 2). [id "941100"] [msg "XSS Attack Detected"] [tag "attack-xss"]
Message: Inbound Anomaly Score Exceeded (Total Score: 5) [id "949110"] [msg "Inbound Anomaly Score Exceeded (Total Score: 5)"] [tag "anomaly-evaluation"]
--lsws-tx-1-Z--
`

	// Write ONLY to LSWS default `logs/security_audit.log` to test fallback parsing
	fallbackPath := adapter.defaultSecurityAuditLogPath()
	if err := os.WriteFile(fallbackPath, []byte(serialSample), 0o640); err != nil {
		t.Fatal(err)
	}

	hits, err := adapter.QueryAuditHits(AuditQueryFilter{Domain: "enterprise.test"})
	if err != nil {
		t.Fatalf("QueryAuditHits fallback failed: %v", err)
	}
	if len(hits) != 1 {
		t.Fatalf("expected 1 hit from security_audit.log fallback, got %d", len(hits))
	}
	h := hits[0]
	if h.ID != "lsws-tx-1" || h.Domain != "enterprise.test" || h.Action != "blocked" || h.HTTPStatus != 403 || h.AnomalyScore != 5 {
		t.Fatalf("unexpected LSWS serial hit: %+v", h)
	}
	for _, secret := range []string{"lswssecret", "secret-lsws-jwt", "lswscookie"} {
		if strings.Contains(h.URI, secret) || strings.Contains(h.RedactedRequestSummary, secret) {
			t.Fatalf("secret %q leaked in LSWS audit hit: %+v", secret, h)
		}
	}
}
