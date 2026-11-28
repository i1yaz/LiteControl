package waf

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

type recordedCall struct {
	name string
	args []string
}

type fakeRunner struct {
	calls    []recordedCall
	binaries map[string]bool
	onRun    func(name string, args []string) (string, error)
}

func (f *fakeRunner) Run(_ context.Context, name string, args ...string) (string, error) {
	f.calls = append(f.calls, recordedCall{name: name, args: append([]string{}, args...)})
	if f.onRun != nil {
		return f.onRun(name, args)
	}
	return "OK", nil
}

func (f *fakeRunner) LookPath(file string) (string, error) {
	if f.binaries != nil && f.binaries[file] {
		return "/usr/bin/" + file, nil
	}
	return "", fmt.Errorf("executable %q not found", file)
}

func (f *fakeRunner) hasCall(prefix string) bool {
	for _, c := range f.calls {
		full := strings.TrimSpace(c.name + " " + strings.Join(c.args, " "))
		if strings.HasPrefix(full, prefix) {
			return true
		}
	}
	return false
}

func setupTestEnv(t *testing.T, osRelease string, httpdConf string, withModSo bool) (string, SharedWafLayout) {
	t.Helper()
	root := t.TempDir()

	// /etc/os-release
	etcDir := filepath.Join(root, "etc")
	if err := os.MkdirAll(etcDir, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(etcDir, "os-release"), []byte(osRelease), 0o644); err != nil {
		t.Fatal(err)
	}

	// /usr/local/lsws structure
	olsConfDir := filepath.Join(root, "usr", "local", "lsws", "conf")
	olsModDir := filepath.Join(root, "usr", "local", "lsws", "modules")
	olsBinDir := filepath.Join(root, "usr", "local", "lsws", "bin")
	for _, d := range []string{olsConfDir, olsModDir, olsBinDir} {
		if err := os.MkdirAll(d, 0o755); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.WriteFile(filepath.Join(root, "usr", "local", "lsws", "VERSION"), []byte("1.8.2\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(olsBinDir, "openlitespeed"), []byte("#!/bin/sh\n"), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(olsConfDir, "httpd_config.conf"), []byte(httpdConf), 0o644); err != nil {
		t.Fatal(err)
	}
	if withModSo {
		if err := os.WriteFile(filepath.Join(olsModDir, "mod_security.so"), []byte("ELF"), 0o755); err != nil {
			t.Fatal(err)
		}
	}

	// Upstream CRS 4.25.2 read-only files
	layout := DefaultSharedWafLayout()
	upstreamRules := filepath.Join(root, strings.TrimPrefix(layout.CRSUpstreamDir(), "/"), "rules")
	if err := os.MkdirAll(upstreamRules, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(root, strings.TrimPrefix(layout.CRSUpstreamDir(), "/"), "VERSION"), []byte("v4.25.2\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	for _, rf := range []string{"REQUEST-941-APPLICATION-ATTACK-XSS.conf", "REQUEST-901-INITIALIZATION.conf", "REQUEST-949-BLOCKING-EVALUATION.conf"} {
		if err := os.WriteFile(filepath.Join(upstreamRules, rf), []byte("# upstream rule\n"), 0o644); err != nil {
			t.Fatal(err)
		}
	}

	return root, layout
}

func TestParseOlsWorkerIdentityDynamic(t *testing.T) {
	tmp := t.TempDir()
	conf := filepath.Join(tmp, "httpd_config.conf")
	content := `# comment
serverName test
user                      lsadm
group                     lsadm
virtualhost Example {
  user                    nested_ignored
  group                   nested_ignored
}
`
	if err := os.WriteFile(conf, []byte(content), 0o644); err != nil {
		t.Fatal(err)
	}

	got := ParseOlsWorkerIdentity(conf, OSFamilyRHEL)
	if got.User != "lsadm" || got.Group != "lsadm" {
		t.Fatalf("expected lsadm:lsadm, got %+v", got)
	}
}

func TestAdapterFactoryAndLswsStub(t *testing.T) {
	root := t.TempDir()
	lswsBinDir := filepath.Join(root, "usr", "local", "lsws", "bin")
	if err := os.MkdirAll(lswsBinDir, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(lswsBinDir, "litespeed"), []byte("bin"), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(root, "usr", "local", "lsws", "VERSION"), []byte("6.3.1\n"), 0o644); err != nil {
		t.Fatal(err)
	}

	adapter := NewAdapter(AdapterOptions{RootDir: root})
	lsws, ok := adapter.(*LswsWafAdapter)
	if !ok {
		t.Fatalf("expected *LswsWafAdapter, got %T", adapter)
	}

	info, err := lsws.Detect()
	if err != nil {
		t.Fatalf("Detect failed: %v", err)
	}
	if info.Engine != "litespeed_enterprise" || !info.Capabilities.SupportsHtaccessOverride || !info.Capabilities.SupportsCaptchaAction {
		t.Fatalf("unexpected LSWS EngineInfo: %+v", info)
	}

	if err := lsws.InstallOrVerify(OSFamilyDebian); !errors.Is(err, ErrEngineAdapterNotImplemented) {
		t.Fatalf("expected ErrEngineAdapterNotImplemented, got %v", err)
	}
	if err := lsws.ApplyGlobalConfig(DefaultSharedWafLayout(), DefaultGlobalWafConfig()); !errors.Is(err, ErrEngineAdapterNotImplemented) {
		t.Fatalf("expected ErrEngineAdapterNotImplemented, got %v", err)
	}
	if _, err := lsws.QueryAuditHits(AuditQueryFilter{}); !errors.Is(err, ErrEngineAdapterNotImplemented) {
		t.Fatalf("expected ErrEngineAdapterNotImplemented, got %v", err)
	}
}

func TestOlsInstallOrVerify_SkipsPackageManagerWhenModSoPresent(t *testing.T) {
	root, layout := setupTestEnv(t, "ID=ubuntu\nVERSION_ID=\"24.04\"\n", "user nobody\ngroup nogroup\n", true)
	runner := &fakeRunner{}
	adapter := NewOlsWafAdapter(AdapterOptions{RootDir: root, Layout: layout, Runner: runner})

	if err := adapter.InstallOrVerify(""); err != nil {
		t.Fatalf("InstallOrVerify failed: %v", err)
	}

	if runner.hasCall("apt-get") || runner.hasCall("dnf") || runner.hasCall("yum") {
		t.Fatalf("expected package manager to be skipped when mod_security.so exists; calls: %+v", runner.calls)
	}

	// Verify logrotate config created with dynamic worker identity
	lr, err := os.ReadFile(filepath.Join(root, "etc", "logrotate.d", "litecontrol-waf"))
	if err != nil {
		t.Fatalf("expected logrotate config: %v", err)
	}
	if !strings.Contains(string(lr), "create 0640 nobody nogroup") {
		t.Fatalf("unexpected logrotate content:\n%s", string(lr))
	}
}

func TestOlsInstallOrVerify_DebianInstallsPackageWhenMissing(t *testing.T) {
	root, layout := setupTestEnv(t, "ID=debian\nVERSION_ID=\"12\"\n", "user nobody\ngroup nogroup\n", false)
	modSoPath := filepath.Join(root, "usr", "local", "lsws", "modules", "mod_security.so")

	runner := &fakeRunner{
		onRun: func(name string, args []string) (string, error) {
			if name == "apt-get" && len(args) > 0 && args[0] == "install" {
				_ = os.WriteFile(modSoPath, []byte("ELF"), 0o755)
			}
			return "OK", nil
		},
	}

	adapter := NewOlsWafAdapter(AdapterOptions{RootDir: root, Layout: layout, Runner: runner})
	if err := adapter.InstallOrVerify(""); err != nil {
		t.Fatalf("InstallOrVerify Debian failed: %v", err)
	}

	if !runner.hasCall("apt-get update -qq") || !runner.hasCall("apt-get install -y -qq ols-modsecurity") {
		t.Fatalf("expected apt-get install calls; got: %+v", runner.calls)
	}
}

func TestOlsInstallOrVerify_RHELWithSELinuxEnforcing(t *testing.T) {
	root, layout := setupTestEnv(t, "ID=rocky\nVERSION_ID=\"9.4\"\n", "user nobody\ngroup nobody\n", false)
	modSoPath := filepath.Join(root, "usr", "local", "lsws", "modules", "mod_security.so")

	// Simulate SELinux Enforcing via /sys/fs/selinux/enforce = 1
	seDir := filepath.Join(root, "sys", "fs", "selinux")
	if err := os.MkdirAll(seDir, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(seDir, "enforce"), []byte("1\n"), 0o644); err != nil {
		t.Fatal(err)
	}

	runner := &fakeRunner{
		binaries: map[string]bool{
			"dnf": true,
			// semanage initially missing, should install policycoreutils-python-utils!
		},
	}
	runner.onRun = func(name string, args []string) (string, error) {
		if name == "dnf" && strings.Contains(strings.Join(args, " "), "ols-modsecurity") {
			_ = os.WriteFile(modSoPath, []byte("ELF"), 0o755)
		}
		if name == "dnf" && strings.Contains(strings.Join(args, " "), "policycoreutils-python-utils") {
			runner.binaries["semanage"] = true
		}
		return "OK", nil
	}

	adapter := NewOlsWafAdapter(AdapterOptions{RootDir: root, Layout: layout, Runner: runner})
	if err := adapter.InstallOrVerify(""); err != nil {
		t.Fatalf("InstallOrVerify RHEL+SELinux failed: %v", err)
	}

	if !runner.hasCall("dnf install -y ols-modsecurity") {
		t.Fatalf("expected dnf install ols-modsecurity; calls: %+v", runner.calls)
	}
	if !runner.hasCall("dnf install -y policycoreutils-python-utils") {
		t.Fatalf("expected policycoreutils-python-utils install when semanage missing; calls: %+v", runner.calls)
	}
	if !runner.hasCall("semanage fcontext -a -t httpd_config_t") ||
		!runner.hasCall("semanage fcontext -a -t httpd_log_t") ||
		!runner.hasCall("semanage fcontext -a -t httpd_var_lib_t") ||
		!runner.hasCall("restorecon -RF") {
		t.Fatalf("expected semanage fcontext + restorecon calls; got: %+v", runner.calls)
	}

	// Verify logrotate uses RHEL worker identity (nobody:nobody)
	lr, err := os.ReadFile(filepath.Join(root, "etc", "logrotate.d", "litecontrol-waf"))
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(lr), "create 0640 nobody nobody") {
		t.Fatalf("expected RHEL worker group nobody in logrotate, got:\n%s", string(lr))
	}
}

func TestOlsApplyGlobalConfig_OrderedDirectivesAndNoBackticks(t *testing.T) {
	legacyHttpd := `serverName test
user nobody
group nogroup

module mod_security {
  ls_enabled 1
  modsecurity on
  modsecurity_rules ` + "`" + `
SecRuleEngine On
` + "`" + `
}
`
	root, layout := setupTestEnv(t, "ID=ubuntu\nVERSION_ID=\"24.04\"\n", legacyHttpd, true)
	runner := &fakeRunner{}
	adapter := NewOlsWafAdapter(AdapterOptions{RootDir: root, Layout: layout, Runner: runner})

	cfg := DefaultGlobalWafConfig()
	cfg.Mode = ModeOn
	cfg.GlobalDisabledRuleIDs = []int{941100}

	if err := adapter.ApplyGlobalConfig(layout, cfg); err != nil {
		t.Fatalf("ApplyGlobalConfig failed: %v", err)
	}

	rawHttpd, err := os.ReadFile(adapter.httpdConfPath())
	if err != nil {
		t.Fatal(err)
	}
	httpd := string(rawHttpd)
	if strings.Contains(httpd, "`") {
		t.Fatalf("httpd_config.conf must not contain backtick inline blocks:\n%s", httpd)
	}

	// Verify canonical include order: base -> crs-setup -> global-before -> sorted CRS rules -> global-after
	ordered := []string{
		"modsecurity_rules_file  /etc/litecontrol/waf/base/modsecurity.conf",
		"modsecurity_rules_file  /etc/litecontrol/waf/crs/crs-setup.conf",
		"modsecurity_rules_file  /etc/litecontrol/waf/exclusions/global-before.conf",
		"modsecurity_rules_file  /etc/litecontrol/waf/crs/upstream/rules/REQUEST-901-INITIALIZATION.conf",
		"modsecurity_rules_file  /etc/litecontrol/waf/crs/upstream/rules/REQUEST-941-APPLICATION-ATTACK-XSS.conf",
		"modsecurity_rules_file  /etc/litecontrol/waf/crs/upstream/rules/REQUEST-949-BLOCKING-EVALUATION.conf",
		"modsecurity_rules_file  /etc/litecontrol/waf/exclusions/global-after.conf",
	}
	prevIdx := -1
	for _, want := range ordered {
		idx := strings.Index(httpd, want)
		if idx == -1 {
			t.Fatalf("missing directive %q in httpd_config.conf:\n%s", want, httpd)
		}
		if idx <= prevIdx {
			t.Fatalf("directive %q out of order in httpd_config.conf:\n%s", want, httpd)
		}
		prevIdx = idx
	}
}

func TestOlsApplyGlobalConfig_RollbackOnValidationFailure(t *testing.T) {
	originalHttpd := "serverName original\nuser nobody\ngroup nogroup\n"
	root, layout := setupTestEnv(t, "ID=ubuntu\nVERSION_ID=\"24.04\"\n", originalHttpd, true)

	runner := &fakeRunner{
		onRun: func(name string, args []string) (string, error) {
			if strings.HasSuffix(name, "openlitespeed") && len(args) > 0 && args[0] == "-t" {
				return "[ERROR] simulated syntax error", errors.New("exit status 1")
			}
			return "OK", nil
		},
	}

	adapter := NewOlsWafAdapter(AdapterOptions{RootDir: root, Layout: layout, Runner: runner})
	err := adapter.ApplyGlobalConfig(layout, DefaultGlobalWafConfig())
	if err == nil {
		t.Fatal("expected ApplyGlobalConfig to fail when openlitespeed -t fails")
	}
	if !strings.Contains(err.Error(), "rolled back") {
		t.Fatalf("expected rollback message, got: %v", err)
	}

	// Verify httpd_config.conf was restored verbatim
	restored, readErr := os.ReadFile(adapter.httpdConfPath())
	if readErr != nil {
		t.Fatal(readErr)
	}
	if string(restored) != originalHttpd {
		t.Fatalf("httpd_config.conf was not rolled back!\nwant: %q\ngot:  %q", originalHttpd, string(restored))
	}

	// Verify newly created base/modsecurity.conf was removed during rollback
	if _, statErr := os.Stat(adapter.opts.hostPath(layout.BaseModSecurityConfPath())); !os.IsNotExist(statErr) {
		t.Fatalf("expected newly created base/modsecurity.conf to be removed on rollback")
	}
}

func TestOlsApplyDomainConfig_AndRollbackOnReloadFailure(t *testing.T) {
	root, layout := setupTestEnv(t, "ID=ubuntu\nVERSION_ID=\"24.04\"\n", "user nobody\ngroup nogroup\n", true)
	vhostDir := filepath.Join(root, "usr", "local", "lsws", "conf", "vhosts", "example.com")
	if err := os.MkdirAll(vhostDir, 0o755); err != nil {
		t.Fatal(err)
	}
	originalVhconf := "docRoot $VH_ROOT/public_html\n"
	vhconfPath := filepath.Join(vhostDir, "vhconf.conf")
	if err := os.WriteFile(vhconfPath, []byte(originalVhconf), 0o644); err != nil {
		t.Fatal(err)
	}

	globalCfg := DefaultGlobalWafConfig()
	globalCfg.Mode = ModeOn

	// 1) Happy path
	runnerOK := &fakeRunner{}
	adapterOK := NewOlsWafAdapter(AdapterOptions{
		RootDir:      root,
		Layout:       layout,
		Runner:       runnerOK,
		GlobalConfig: &globalCfg,
	})
	domCfg := DomainWafConfig{
		Domain:          "example.com",
		Mode:            ModeDetectionOnly,
		DisabledRuleIDs: []int{941100},
		URIExclusions: []URIExclusion{
			{ID: "u1", ModSecRuleID: 1000001, URIPrefix: "/wp-admin/post.php", RuleID: 941100},
		},
	}
	if err := adapterOK.ApplyDomainConfig("example.com", layout, domCfg); err != nil {
		t.Fatalf("ApplyDomainConfig failed: %v", err)
	}
	vhBytes, err := os.ReadFile(vhconfPath)
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(vhBytes), "modsecurity_rules_file  /etc/litecontrol/waf/domains/example.com/vhost-waf.conf") {
		t.Fatalf("vhconf.conf missing modsecurity_rules_file:\n%s", string(vhBytes))
	}

	// 2) Reload failure rolls back vhconf.conf to previous good state and re-reloads OLS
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
	adapterFail := NewOlsWafAdapter(AdapterOptions{
		RootDir:      root,
		Layout:       layout,
		Runner:       runnerFail,
		GlobalConfig: &globalCfg,
	})
	domCfg2 := DomainWafConfig{
		Domain: "example.com",
		Mode:   ModeOff,
	}
	if err := adapterFail.ApplyDomainConfig("example.com", layout, domCfg2); err == nil {
		t.Fatal("expected ApplyDomainConfig to fail when lswsctrl reload fails")
	}
	if reloadCalls != 2 {
		t.Fatalf("expected 2 lswsctrl reload calls (initial fail + rollback restore), got %d", reloadCalls)
	}

	// Confirm vhost-waf.conf rolled back to DetectionOnly (not Off)
	vhostWafLogical, _ := layout.DomainVhostWafConfPath("example.com")
	restoredVhostWaf, err := os.ReadFile(adapterFail.opts.hostPath(vhostWafLogical))
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(restoredVhostWaf), "SecRuleEngine DetectionOnly") {
		t.Fatalf("expected vhost-waf.conf rolled back to DetectionOnly, got:\n%s", string(restoredVhostWaf))
	}
}

func TestAuditLogParsingAndRedaction_JSONAndSerial(t *testing.T) {
	tmp := t.TempDir()
	logPath := filepath.Join(tmp, "modsec_audit.log")

	sample := `{"transaction":{"id":"tx-json-1","time_stamp":"2026-11-29T01:10:00Z","client_ip":"203.0.113.10","request":{"method":"POST","uri":"/login?password=supersecret123&token=abc999","headers":{"Host":"site-a.test","Authorization":"Bearer topsecretjwt","Cookie":"session=mycookie","X-Api-Key":"key-12345","User-Agent":"curl/8.0"}},"response":{"http_code":403},"messages":[{"message":"XSS Attack Detected","details":{"ruleId":"941100","tags":["attack-xss"]}},{"message":"Inbound Anomaly Score Exceeded (Total Score: 5)","details":{"ruleId":"949110","tags":["anomaly-evaluation"]}}]}}
--tx-ser-2-A--
[29/Nov/2026:01:05:00 +0000] tx-ser-2 198.51.100.22 54321 10.0.0.1 443
--tx-ser-2-B--
GET /search?q=1&secret=hiddenval HTTP/1.1
Host: site-b.test:443
Authorization: Basic dXNlcjpwYXNz
Cookie: sid=xyz
--tx-ser-2-F--
HTTP/1.1 200 OK
--tx-ser-2-H--
Message: Warning. Pattern match "union select" at ARGS:q. [id "942100"] [msg "SQL Injection Attack Detected"] [tag "attack-sqli"]
--tx-ser-2-Z--
`
	if err := os.WriteFile(logPath, []byte(sample), 0o640); err != nil {
		t.Fatal(err)
	}

	hits, err := QueryAuditLogFile(logPath, AuditQueryFilter{})
	if err != nil {
		t.Fatalf("QueryAuditLogFile failed: %v", err)
	}
	if len(hits) != 2 {
		t.Fatalf("expected 2 hits, got %d", len(hits))
	}

	// Sorted newest first: tx-json-1 then tx-ser-2
	h1 := hits[0]
	if h1.Domain != "site-a.test" || h1.Action != "blocked" || h1.AnomalyScore != 5 || h1.HTTPStatus != 403 {
		t.Fatalf("unexpected JSON hit: %+v", h1)
	}
	for _, leak := range []string{"supersecret123", "abc999", "topsecretjwt", "mycookie", "key-12345"} {
		if strings.Contains(h1.URI, leak) || strings.Contains(h1.RedactedRequestSummary, leak) {
			t.Fatalf("secret %q leaked in JSON hit: uri=%q summary=%q", leak, h1.URI, h1.RedactedRequestSummary)
		}
	}

	h2 := hits[1]
	if h2.Domain != "site-b.test" || h2.Action != "detected" || h2.HTTPStatus != 200 || len(h2.Rules) != 1 || h2.Rules[0].ID != 942100 {
		t.Fatalf("unexpected Serial hit: %+v", h2)
	}
	for _, leak := range []string{"hiddenval", "dXNlcjpwYXNz", "sid=xyz"} {
		if strings.Contains(h2.URI, leak) || strings.Contains(h2.RedactedRequestSummary, leak) {
			t.Fatalf("secret %q leaked in Serial hit: uri=%q summary=%q", leak, h2.URI, h2.RedactedRequestSummary)
		}
	}

	// Filter by domain + rule_id
	filtered, err := QueryAuditLogFile(logPath, AuditQueryFilter{Domain: "site-b.test", RuleID: 942100})
	if err != nil {
		t.Fatal(err)
	}
	if len(filtered) != 1 || filtered[0].ID != "tx-ser-2" {
		t.Fatalf("unexpected filtered hits: %+v", filtered)
	}
}

func TestOlsInstallOrVerify_RHELYumFallbackAndSemanageModify(t *testing.T) {
	root, layout := setupTestEnv(t, "ID=almalinux\nVERSION_ID=\"8.10\"\nID_LIKE=\"rhel centos fedora\"\n", "user nobody\ngroup nobody\n", false)
	modSoPath := filepath.Join(root, "usr", "local", "lsws", "modules", "mod_security.so")

	seDir := filepath.Join(root, "sys", "fs", "selinux")
	if err := os.MkdirAll(seDir, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(seDir, "enforce"), []byte("1\n"), 0o644); err != nil {
		t.Fatal(err)
	}

	runner := &fakeRunner{
		binaries: map[string]bool{
			"yum":      true,
			"semanage": true,
		},
		onRun: func(name string, args []string) (string, error) {
			if name == "yum" && strings.Contains(strings.Join(args, " "), "ols-modsecurity") {
				_ = os.WriteFile(modSoPath, []byte("ELF"), 0o755)
				return "Installed", nil
			}
			// Simulate existing fcontext rule so -a fails and adapter must fall back to -m
			if name == "semanage" && len(args) >= 2 && args[0] == "fcontext" && args[1] == "-a" {
				return "File context already defined", errors.New("exit status 1")
			}
			return "OK", nil
		},
	}

	adapter := NewOlsWafAdapter(AdapterOptions{RootDir: root, Layout: layout, Runner: runner})
	if err := adapter.InstallOrVerify(""); err != nil {
		t.Fatalf("InstallOrVerify AlmaLinux yum fallback failed: %v", err)
	}

	if !runner.hasCall("yum install -y ols-modsecurity") {
		t.Fatalf("expected yum install fallback; calls: %+v", runner.calls)
	}
	if runner.hasCall("dnf") {
		t.Fatalf("unexpected dnf call when dnf is absent; calls: %+v", runner.calls)
	}
	if !runner.hasCall("semanage fcontext -m -t httpd_config_t") ||
		!runner.hasCall("semanage fcontext -m -t httpd_log_t") ||
		!runner.hasCall("semanage fcontext -m -t httpd_var_lib_t") ||
		!runner.hasCall("restorecon -RF") {
		t.Fatalf("expected semanage fcontext -m fallback + restorecon; calls: %+v", runner.calls)
	}
}

func TestOlsInstallOrVerify_RHELSELinuxFailsFastWhenSemanageUnavailable(t *testing.T) {
	root, layout := setupTestEnv(t, "ID=rhel\nVERSION_ID=\"9.3\"\n", "user nobody\ngroup nobody\n", true)

	seDir := filepath.Join(root, "sys", "fs", "selinux")
	if err := os.MkdirAll(seDir, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(seDir, "enforce"), []byte("1\n"), 0o644); err != nil {
		t.Fatal(err)
	}

	// Neither semanage nor dnf/yum exists
	runner := &fakeRunner{binaries: map[string]bool{}}
	adapter := NewOlsWafAdapter(AdapterOptions{RootDir: root, Layout: layout, Runner: runner})
	err := adapter.InstallOrVerify("")
	if err == nil {
		t.Fatal("expected fail-fast error when SELinux is Enforcing and semanage + dnf/yum are missing")
	}
	if !strings.Contains(err.Error(), "policycoreutils-python-utils") {
		t.Fatalf("expected actionable error mentioning policycoreutils-python-utils, got: %v", err)
	}
}

func TestOlsInstallOrVerify_RHELSkipsSELinuxWhenPermissive(t *testing.T) {
	root, layout := setupTestEnv(t, "ID=rocky\nVERSION_ID=\"9.4\"\n", "user nobody\ngroup nobody\n", true)

	seDir := filepath.Join(root, "sys", "fs", "selinux")
	if err := os.MkdirAll(seDir, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(seDir, "enforce"), []byte("0\n"), 0o644); err != nil {
		t.Fatal(err)
	}

	runner := &fakeRunner{}
	adapter := NewOlsWafAdapter(AdapterOptions{RootDir: root, Layout: layout, Runner: runner})
	if err := adapter.InstallOrVerify(""); err != nil {
		t.Fatalf("InstallOrVerify Rocky permissive failed: %v", err)
	}
	if runner.hasCall("semanage") || runner.hasCall("restorecon") {
		t.Fatalf("expected SELinux commands to be skipped when permissive; calls: %+v", runner.calls)
	}
}

func TestOlsRemoveDomainConfig_AndRollbackOnValidationFailure(t *testing.T) {
	root, layout := setupTestEnv(t, "ID=ubuntu\nVERSION_ID=\"24.04\"\n", "user nobody\ngroup nogroup\n", true)
	vhostDir := filepath.Join(root, "usr", "local", "lsws", "conf", "vhosts", "tenant.test")
	if err := os.MkdirAll(vhostDir, 0o755); err != nil {
		t.Fatal(err)
	}
	vhconfPath := filepath.Join(vhostDir, "vhconf.conf")
	initialVh := "docRoot $VH_ROOT/public_html\n\nmodule mod_security {\n  ls_enabled              1\n  modsecurity             on\n  modsecurity_rules_file  /etc/litecontrol/waf/domains/tenant.test/vhost-waf.conf\n}\n"
	if err := os.WriteFile(vhconfPath, []byte(initialVh), 0o644); err != nil {
		t.Fatal(err)
	}

	// 1) Rollback when openlitespeed -t fails during removal
	failRunner := &fakeRunner{
		onRun: func(name string, args []string) (string, error) {
			if strings.HasSuffix(name, "openlitespeed") && len(args) > 0 && args[0] == "-t" {
				return "syntax error", errors.New("exit status 1")
			}
			return "OK", nil
		},
	}
	adapterFail := NewOlsWafAdapter(AdapterOptions{RootDir: root, Layout: layout, Runner: failRunner})
	if err := adapterFail.RemoveDomainConfig("tenant.test"); err == nil {
		t.Fatal("expected RemoveDomainConfig to fail and roll back when validation fails")
	}
	afterRollback, _ := os.ReadFile(vhconfPath)
	if !strings.Contains(string(afterRollback), "module mod_security") {
		t.Fatalf("expected vhconf.conf to be restored on rollback, got:\n%s", string(afterRollback))
	}

	// 2) Happy path removal
	okRunner := &fakeRunner{}
	adapterOK := NewOlsWafAdapter(AdapterOptions{RootDir: root, Layout: layout, Runner: okRunner})
	if err := adapterOK.RemoveDomainConfig("tenant.test"); err != nil {
		t.Fatalf("RemoveDomainConfig happy path failed: %v", err)
	}
	afterRemove, _ := os.ReadFile(vhconfPath)
	if strings.Contains(string(afterRemove), "module mod_security") {
		t.Fatalf("expected module mod_security to be stripped from vhconf.conf, got:\n%s", string(afterRemove))
	}
}

func TestAuditLogParsing_LibModSecurityV3TripleDashAndDetectionOnly(t *testing.T) {
	tmp := t.TempDir()
	logPath := filepath.Join(tmp, "modsec_audit.log")

	sample := `---dHH1Rd3G---A--
[28/Nov/2026:20:35:33 +0000] 179589813335.838718 127.0.0.1 46432 127.0.0.1 8088
---dHH1Rd3G---B--
GET /?q=%3Cscript%3Ealert(1)%3C/script%3E&password=mysecret HTTP/1.1
host: site-a.test
authorization: Bearer topsecret123
cookie: session=abc
---dHH1Rd3G---F--
HTTP/1.1 200 OK
---dHH1Rd3G---H--
ModSecurity: Warning. detected XSS using libinjection. [id "941100"] [msg "XSS Attack Detected via libinjection"] [tag "attack-xss"]
ModSecurity: Warning. Matched "Operator Ge" against TX:BLOCKING_INBOUND_ANOMALY_SCORE. [id "949110"] [msg "Inbound Anomaly Score Exceeded (Total Score: 5)"] [tag "anomaly-evaluation"]
---dHH1Rd3G---Z--
`
	if err := os.WriteFile(logPath, []byte(sample), 0o640); err != nil {
		t.Fatal(err)
	}

	hits, err := QueryAuditLogFile(logPath, AuditQueryFilter{Domain: "site-a.test", Action: "detected"})
	if err != nil {
		t.Fatalf("QueryAuditLogFile failed: %v", err)
	}
	if len(hits) != 1 {
		t.Fatalf("expected 1 detected hit, got %d", len(hits))
	}
	h := hits[0]
	if h.ID != "179589813335.838718" || h.Action != "detected" || h.HTTPStatus != 200 || h.AnomalyScore != 5 || len(h.Rules) != 2 {
		t.Fatalf("unexpected libmodsecurity v3 DetectionOnly hit: %+v", h)
	}
	for _, secret := range []string{"mysecret", "topsecret123", "session=abc"} {
		if strings.Contains(h.URI, secret) || strings.Contains(h.RedactedRequestSummary, secret) {
			t.Fatalf("secret %q leaked in hit: %+v", secret, h)
		}
	}
}

func TestValidateConfig_AllowsBenignOlsWarningsAndCatchesModSecSyntax(t *testing.T) {
	root, layout := setupTestEnv(t, "ID=ubuntu\nVERSION_ID=\"24.04\"\n", "user nobody\ngroup nogroup\n", true)

	// 1) Benign [WARN]-only output with exit status 1 from openlitespeed -t should pass.
	warnRunner := &fakeRunner{
		onRun: func(name string, args []string) (string, error) {
			if strings.HasSuffix(name, "openlitespeed") && len(args) > 0 && args[0] == "-t" {
				return "2026-11-28 20:32:13.023474 [WARN] [114] [config:server:vhosts:vhost:Example] Uid of /usr/local/lsws/Example/html/ is 0", errors.New("exit status 1")
			}
			return "OK", nil
		},
	}
	adapter := NewOlsWafAdapter(AdapterOptions{RootDir: root, Layout: layout, Runner: warnRunner})
	if err := adapter.ValidateConfig(); err != nil {
		t.Fatalf("expected benign [WARN]-only openlitespeed -t to pass, got: %v", err)
	}

	// 2) Broken ModSecurity syntax in managed .conf file must be caught statically.
	badPath := adapter.opts.hostPath(layout.GlobalAfterConfPath())
	if err := os.MkdirAll(filepath.Dir(badPath), 0o750); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(badPath, []byte("SecRule INVALID \"unterminated\n"), 0o640); err != nil {
		t.Fatal(err)
	}
	if err := adapter.ValidateConfig(); err == nil {
		t.Fatal("expected ValidateConfig to catch unterminated quote in global-after.conf")
	}
}
