package waf

import (
	"context"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"time"
)

// OlsWafAdapter implements WafAdapter for OpenLiteSpeed + libmodsecurity3 (ols-modsecurity).
type OlsWafAdapter struct {
	opts AdapterOptions
}

// NewOlsWafAdapter creates an OpenLiteSpeed WAF adapter.
func NewOlsWafAdapter(opts AdapterOptions) *OlsWafAdapter {
	return &OlsWafAdapter{opts: opts.normalized()}
}

func (a *OlsWafAdapter) httpdConfPath() string {
	return a.opts.hostPath(filepath.Join(a.opts.OlsDir, "conf", "httpd_config.conf"))
}

func (a *OlsWafAdapter) vhostConfPath(domain string) string {
	return a.opts.hostPath(filepath.Join(a.opts.OlsDir, "conf", "vhosts", domain, "vhconf.conf"))
}

func (a *OlsWafAdapter) modSecuritySoPath() string {
	return a.opts.hostPath(filepath.Join(a.opts.OlsDir, "modules", "mod_security.so"))
}

func (a *OlsWafAdapter) olsBinaryPath() string {
	return filepath.Join(a.opts.OlsDir, "bin", "openlitespeed")
}

func (a *OlsWafAdapter) lswsctrlPath() string {
	return filepath.Join(a.opts.OlsDir, "bin", "lswsctrl")
}

func (a *OlsWafAdapter) errorLogPath() string {
	return a.opts.hostPath(filepath.Join(a.opts.OlsDir, "logs", "error.log"))
}

// Detect inspects the OpenLiteSpeed installation, mod_security.so, CRS version, OS family, and capabilities.
func (a *OlsWafAdapter) Detect() (EngineInfo, error) {
	osInfo, _ := DetectOSFamily(a.opts.RootDir)

	engineVersion := ""
	if data, err := os.ReadFile(a.opts.hostPath(filepath.Join(a.opts.OlsDir, "VERSION"))); err == nil {
		engineVersion = strings.TrimSpace(string(data))
	} else if a.opts.Runner != nil {
		if out, err := a.opts.Runner.Run(context.Background(), a.olsBinaryPath(), "-v"); err == nil {
			engineVersion = parseOlsVersionOutput(out)
		}
	}

	modSoHostPath := a.modSecuritySoPath()
	_, statErr := os.Stat(modSoHostPath)
	moduleInstalled := statErr == nil

	supportsJSON := false
	if moduleInstalled && a.opts.Runner != nil {
		if out, err := a.opts.Runner.Run(context.Background(), "ldd", modSoHostPath); err == nil {
			if strings.Contains(strings.ToLower(out), "libyajl") {
				supportsJSON = true
			}
		}
	}

	crsVersion := detectInstalledCRSVersion(a.opts.hostPath(a.opts.Layout.CRSUpstreamDir()))
	if crsVersion == "" {
		crsVersion = detectCRSVersionFromSetup(a.opts.hostPath(a.opts.Layout.CRSSetupConfPath()))
	}

	return EngineInfo{
		Engine:           "openlitespeed",
		EngineVersion:    engineVersion,
		WafEngine:        "libmodsecurity3",
		ModuleInstalled:  moduleInstalled,
		CRSVersion:       crsVersion,
		OSFamily:         osInfo.Family,
		SELinuxEnforcing: IsSelinuxEnforcing(a.opts.RootDir, a.opts.Runner),
		Capabilities: EngineCapabilities{
			SupportsHtaccessOverride:   false,
			SupportsJSONAuditLog:       supportsJSON,
			SupportsConcurrentAuditLog: true,
			SupportsCaptchaAction:      false,
		},
	}, nil
}

// InstallOrVerify ensures ols-modsecurity / mod_security.so is installed across Debian/Ubuntu
// and RHEL/Rocky/AlmaLinux, creates managed directories with dynamic OLS worker ownership,
// installs logrotate policy, and applies SELinux contexts when Enforcing.
func (a *OlsWafAdapter) InstallOrVerify(osFamily string) error {
	ctx := context.Background()

	if strings.TrimSpace(osFamily) == "" {
		info, err := DetectOSFamily(a.opts.RootDir)
		if err != nil {
			return err
		}
		osFamily = info.Family
	}
	osFamily = strings.ToLower(strings.TrimSpace(osFamily))
	if osFamily != OSFamilyDebian && osFamily != OSFamilyRHEL {
		return fmt.Errorf("unsupported os_family %q: expected %q or %q", osFamily, OSFamilyDebian, OSFamilyRHEL)
	}

	// Rule: Check /usr/local/lsws/modules/mod_security.so FIRST before running apt-get or dnf/yum.
	modSoPath := a.modSecuritySoPath()
	if _, err := os.Stat(modSoPath); err != nil {
		switch osFamily {
		case OSFamilyDebian:
			if _, err := a.opts.Runner.Run(ctx, "apt-get", "update", "-qq"); err != nil {
				return fmt.Errorf("apt-get update failed: %w", err)
			}
			if _, err := a.opts.Runner.Run(ctx, "apt-get", "install", "-y", "-qq", "ols-modsecurity"); err != nil {
				return fmt.Errorf("apt-get install ols-modsecurity failed: %w", err)
			}
		case OSFamilyRHEL:
			pkgMgr := "dnf"
			if _, err := a.opts.Runner.LookPath("dnf"); err != nil {
				if _, yumErr := a.opts.Runner.LookPath("yum"); yumErr == nil {
					pkgMgr = "yum"
				} else {
					return fmt.Errorf("neither dnf nor yum found to install ols-modsecurity on RHEL-family host")
				}
			}
			if _, err := a.opts.Runner.Run(ctx, pkgMgr, "install", "-y", "ols-modsecurity"); err != nil {
				return fmt.Errorf("%s install ols-modsecurity failed: %w", pkgMgr, err)
			}
		}

		if _, err := os.Stat(modSoPath); err != nil {
			return fmt.Errorf("mod_security.so still missing at %s after installing ols-modsecurity", modSoPath)
		}
	}

	worker := ParseOlsWorkerIdentity(a.httpdConfPath(), osFamily)
	if err := a.ensureManagedDirectories(a.opts.Layout, worker); err != nil {
		return err
	}

	if err := a.ensureLogrotateConfig(a.opts.Layout, worker); err != nil {
		return err
	}

	if err := EnsureSELinuxContexts(ctx, a.opts.RootDir, osFamily, a.opts.Runner, a.opts.Layout); err != nil {
		return err
	}

	return nil
}

// ApplyGlobalConfig renders and atomically applies the global ModSecurity `.conf` files
// and updates the OLS `httpd_config.conf` `module mod_security` block with rollback protection.
func (a *OlsWafAdapter) ApplyGlobalConfig(layout SharedWafLayout, cfg GlobalWafConfig) error {
	layout = layout.normalized()
	if err := ValidateGlobalConfig(cfg); err != nil {
		return err
	}

	info, _ := a.Detect()
	renderOpts := RenderOptions{
		UseJSONAuditLog: info.Capabilities.SupportsJSONAuditLog,
		CRSVersion:      info.CRSVersion,
	}

	baseContent, err := RenderBaseModSecurityConf(layout, cfg, renderOpts)
	if err != nil {
		return err
	}
	crsSetupContent, err := RenderCrsSetupConf(cfg, renderOpts)
	if err != nil {
		return err
	}
	globalBeforeContent, err := RenderGlobalBeforeConf(cfg, a.opts.HostScopedDomains)
	if err != nil {
		return err
	}
	globalAfterContent, err := RenderGlobalAfterConf(cfg)
	if err != nil {
		return err
	}

	// Enforce CRS upstream isolation before touching disk.
	targets := []struct {
		logicalPath string
		content     string
	}{
		{layout.BaseModSecurityConfPath(), baseContent},
		{layout.CRSSetupConfPath(), crsSetupContent},
		{layout.GlobalBeforeConfPath(), globalBeforeContent},
		{layout.GlobalAfterConfPath(), globalAfterContent},
	}
	for _, t := range targets {
		if err := AssertWritablePath(layout, t.logicalPath); err != nil {
			return err
		}
	}

	worker := ParseOlsWorkerIdentity(a.httpdConfPath(), info.OSFamily)
	if err := a.ensureManagedDirectories(layout, worker); err != nil {
		return err
	}

	httpdConf := a.httpdConfPath()
	snapshotPaths := []string{
		httpdConf,
		a.opts.hostPath(layout.BaseModSecurityConfPath()),
		a.opts.hostPath(layout.CRSSetupConfPath()),
		a.opts.hostPath(layout.GlobalBeforeConfPath()),
		a.opts.hostPath(layout.GlobalAfterConfPath()),
	}

	backup, err := createBackupSnapshot(snapshotPaths)
	if err != nil {
		return fmt.Errorf("snapshot global WAF config: %w", err)
	}

	for _, t := range targets {
		hostTarget := a.opts.hostPath(t.logicalPath)
		if err := writeFileAtomic(hostTarget, []byte(t.content), 0o640); err != nil {
			_ = restoreBackupSnapshot(backup)
			return fmt.Errorf("write %s: %w", t.logicalPath, err)
		}
		_ = ChownWorker(hostTarget, worker)
	}

	// Wire httpd_config.conf with ordered modsecurity_rules_file directives (zero backticks).
	if err := a.updateHttpdModSecurityBlock(httpdConf, layout); err != nil {
		_ = restoreBackupSnapshot(backup)
		return fmt.Errorf("update httpd_config.conf: %w", err)
	}

	return a.ReloadOrRollback(backup)
}

// ApplyDomainConfig renders and atomically applies per-domain WAF `.conf` files and attaches
// the vhost `module mod_security` block in `vhconf.conf` with rollback protection.
func (a *OlsWafAdapter) ApplyDomainConfig(domain string, layout SharedWafLayout, cfg DomainWafConfig) error {
	layout = layout.normalized()
	if err := ValidateDomainName(domain); err != nil {
		return err
	}
	if cfg.Domain == "" {
		cfg.Domain = domain
	}
	if cfg.Domain != domain {
		return fmt.Errorf("domain mismatch: parameter %q != config %q", domain, cfg.Domain)
	}

	globalCfg := DefaultGlobalWafConfig()
	if a.opts.GlobalConfig != nil {
		globalCfg = *a.opts.GlobalConfig
	}

	if err := ValidateDomainConfig(globalCfg, cfg); err != nil {
		return err
	}

	vhostConf := a.vhostConfPath(domain)
	if _, err := os.Stat(vhostConf); err != nil {
		return fmt.Errorf("vhost config not found for %s at %s: %w", domain, vhostConf, err)
	}

	vhostWafPath, err := layout.DomainVhostWafConfPath(domain)
	if err != nil {
		return err
	}
	beforePath, err := layout.DomainBeforeConfPath(domain)
	if err != nil {
		return err
	}
	afterPath, err := layout.DomainAfterConfPath(domain)
	if err != nil {
		return err
	}

	effectiveMode, err := ResolveEffectiveMode(globalCfg.Mode, cfg.Mode)
	if err != nil {
		return err
	}

	// Optionally keep global-before.conf in sync if HostScopedDomains was supplied (including empty slice to clear exclusions).
	var globalBeforeContent string
	updateGlobalBefore := a.opts.HostScopedDomains != nil
	if updateGlobalBefore {
		globalBeforeContent, err = RenderGlobalBeforeConf(globalCfg, a.opts.HostScopedDomains)
		if err != nil {
			return err
		}
	}

	vhostWafContent, err := RenderDomainVhostWafConf(layout, globalCfg, cfg)
	if err != nil {
		return err
	}
	// Avoid duplicating rule IDs in OLS when HostScopedDomains already emits the domain's
	// URI exclusions into server-level global-before.conf.
	domainBeforeCfg := cfg
	if updateGlobalBefore {
		domainBeforeCfg.URIExclusions = nil
	}
	beforeContent, err := RenderDomainBeforeConf(globalCfg, domainBeforeCfg)
	if err != nil {
		return err
	}
	afterContent, err := RenderDomainAfterConf(globalCfg, cfg)
	if err != nil {
		return err
	}

	for _, p := range []string{vhostWafPath, beforePath, afterPath} {
		if err := AssertWritablePath(layout, p); err != nil {
			return err
		}
	}

	info, _ := a.Detect()
	worker := ParseOlsWorkerIdentity(a.httpdConfPath(), info.OSFamily)
	domainHostDir := a.opts.hostPath(filepath.Dir(vhostWafPath))
	if err := os.MkdirAll(domainHostDir, 0o750); err != nil {
		return fmt.Errorf("mkdir %s: %w", domainHostDir, err)
	}
	_ = ChownWorker(domainHostDir, worker)

	snapshotPaths := []string{
		vhostConf,
		a.opts.hostPath(vhostWafPath),
		a.opts.hostPath(beforePath),
		a.opts.hostPath(afterPath),
	}
	if updateGlobalBefore {
		snapshotPaths = append(snapshotPaths, a.opts.hostPath(layout.GlobalBeforeConfPath()))
	}

	backup, err := createBackupSnapshot(snapshotPaths)
	if err != nil {
		return fmt.Errorf("snapshot domain WAF config for %s: %w", domain, err)
	}

	writes := []struct {
		hostPath string
		content  string
	}{
		{a.opts.hostPath(vhostWafPath), vhostWafContent},
		{a.opts.hostPath(beforePath), beforeContent},
		{a.opts.hostPath(afterPath), afterContent},
	}
	if updateGlobalBefore {
		writes = append(writes, struct {
			hostPath string
			content  string
		}{a.opts.hostPath(layout.GlobalBeforeConfPath()), globalBeforeContent})
	}

	for _, w := range writes {
		if err := writeFileAtomic(w.hostPath, []byte(w.content), 0o640); err != nil {
			_ = restoreBackupSnapshot(backup)
			return fmt.Errorf("write %s: %w", w.hostPath, err)
		}
		_ = ChownWorker(w.hostPath, worker)
	}

	if err := a.updateVhostModSecurityBlock(vhostConf, vhostWafPath, effectiveMode); err != nil {
		_ = restoreBackupSnapshot(backup)
		return fmt.Errorf("update vhconf.conf for %s: %w", domain, err)
	}

	return a.ReloadOrRollback(backup)
}

// RemoveDomainConfig detaches the per-domain `module mod_security` block from `vhconf.conf`
// and removes `/etc/litecontrol/waf/domains/<domain>/` with rollback protection.
func (a *OlsWafAdapter) RemoveDomainConfig(domain string) error {
	if err := ValidateDomainName(domain); err != nil {
		return err
	}

	vhostConf := a.vhostConfPath(domain)
	domainDirLogical, err := a.opts.Layout.DomainDir(domain)
	if err != nil {
		return err
	}
	domainHostDir := a.opts.hostPath(domainDirLogical)

	var snapshotPaths []string
	if _, err := os.Stat(vhostConf); err == nil {
		snapshotPaths = append(snapshotPaths, vhostConf)
	}
	for _, name := range []string{"vhost-waf.conf", "before.conf", "after.conf"} {
		p := filepath.Join(domainHostDir, name)
		if _, err := os.Stat(p); err == nil {
			snapshotPaths = append(snapshotPaths, p)
		}
	}

	backup, err := createBackupSnapshot(snapshotPaths)
	if err != nil {
		return fmt.Errorf("snapshot domain removal for %s: %w", domain, err)
	}

	if _, err := os.Stat(vhostConf); err == nil {
		raw, err := os.ReadFile(vhostConf)
		if err != nil {
			_ = restoreBackupSnapshot(backup)
			return fmt.Errorf("read %s: %w", vhostConf, err)
		}
		cleaned := stripModuleModSecurityBlock(string(raw))
		if err := writeFileAtomic(vhostConf, []byte(cleaned), 0o640); err != nil {
			_ = restoreBackupSnapshot(backup)
			return fmt.Errorf("write %s: %w", vhostConf, err)
		}
	}

	if err := os.RemoveAll(domainHostDir); err != nil {
		_ = restoreBackupSnapshot(backup)
		return fmt.Errorf("remove %s: %w", domainHostDir, err)
	}

	return a.ReloadOrRollback(backup)
}

// ValidateConfig validates the OpenLiteSpeed configuration using `openlitespeed -t`
// AND performs static syntax validation on all LiteControl-managed WAF `.conf` files
// (because `openlitespeed -t` does not initialize mod_security.so or parse ModSecurity rules).
func (a *OlsWafAdapter) ValidateConfig() error {
	if _, err := os.Stat(a.httpdConfPath()); err != nil {
		return fmt.Errorf("OLS httpd_config.conf missing at %s: %w", a.httpdConfPath(), err)
	}

	// 1) Validate managed WAF .conf files statically (balanced quotes, valid directives, valid Include targets).
	if err := a.validateManagedWafConfFiles(); err != nil {
		return err
	}

	// 2) Run `openlitespeed -t`.
	// Note: OpenLiteSpeed 1.9+ exits with status 1 when benign [WARN] lines are emitted
	// (e.g., default Example vhost root UID warning). Treat exit != 0 as a failure unless
	// output contains ONLY [WARN]/[INFO]/[NOTICE] lines and zero [ERROR]/[FATAL] lines.
	out, err := a.opts.Runner.Run(context.Background(), a.olsBinaryPath(), "-t")
	if err != nil {
		if !isBenignOlsConfigTestOutput(out) {
			return fmt.Errorf("OLS config validation failed: %w (%s)", err, strings.TrimSpace(out))
		}
	}
	return nil
}

// isBenignOlsConfigTestOutput returns true ONLY when `openlitespeed -t` emitted
// at least one [WARN]/[INFO]/[NOTICE] line and ZERO [ERROR]/[FATAL] or unknown lines.
func isBenignOlsConfigTestOutput(out string) bool {
	trimmed := strings.TrimSpace(out)
	if trimmed == "" {
		return false
	}
	hasBenign := false
	for _, rawLine := range strings.Split(trimmed, "\n") {
		line := strings.TrimSpace(rawLine)
		if line == "" {
			continue
		}
		if strings.Contains(line, "[ERROR]") || strings.Contains(line, "[FATAL]") {
			return false
		}
		if strings.Contains(line, "[WARN]") || strings.Contains(line, "[INFO]") || strings.Contains(line, "[NOTICE]") {
			hasBenign = true
			continue
		}
		return false
	}
	return hasBenign
}

// validateManagedWafConfFiles verifies all existing LiteControl-managed WAF `.conf` files
// for basic ModSecurity directive syntax, balanced quotes, and readable Include targets.
func (a *OlsWafAdapter) validateManagedWafConfFiles() error {
	layout := a.opts.Layout.normalized()
	candidates := []string{
		layout.BaseModSecurityConfPath(),
		layout.CRSSetupConfPath(),
		layout.GlobalBeforeConfPath(),
		layout.GlobalAfterConfPath(),
	}

	domainsDir := a.opts.hostPath(filepath.Join(layout.BaseDir, "domains"))
	if entries, err := os.ReadDir(domainsDir); err == nil {
		for _, e := range entries {
			if !e.IsDir() {
				continue
			}
			for _, name := range []string{"vhost-waf.conf", "before.conf", "after.conf"} {
				candidates = append(candidates, filepath.ToSlash(filepath.Join(layout.BaseDir, "domains", e.Name(), name)))
			}
		}
	}

	for _, logical := range candidates {
		hostPath := a.opts.hostPath(logical)
		data, err := os.ReadFile(hostPath)
		if err != nil {
			if os.IsNotExist(err) {
				continue
			}
			return fmt.Errorf("read managed WAF config %s: %w", logical, err)
		}
		if err := validateModSecurityConfSyntax(logical, string(data), a.opts.hostPath); err != nil {
			return err
		}
	}

	return nil
}

func validateModSecurityConfSyntax(logicalPath string, content string, hostPathFn func(string) string) error {
	lines := strings.Split(content, "\n")
	var logicalLines []struct {
		lineNum int
		text    string
	}

	var cur strings.Builder
	startLine := 0
	for idx, raw := range lines {
		line := strings.TrimSpace(raw)
		if cur.Len() == 0 {
			if line == "" || strings.HasPrefix(line, "#") {
				continue
			}
			startLine = idx + 1
		}
		if strings.HasSuffix(line, `\`) {
			cur.WriteString(strings.TrimSuffix(line, `\`))
			cur.WriteByte(' ')
			continue
		}
		cur.WriteString(line)
		logicalLines = append(logicalLines, struct {
			lineNum int
			text    string
		}{lineNum: startLine, text: strings.TrimSpace(cur.String())})
		cur.Reset()
	}
	if cur.Len() > 0 {
		logicalLines = append(logicalLines, struct {
			lineNum int
			text    string
		}{lineNum: startLine, text: strings.TrimSpace(cur.String())})
	}

	for _, ll := range logicalLines {
		// Check balanced unescaped double quotes
		inQuote := false
		escaped := false
		for i := 0; i < len(ll.text); i++ {
			ch := ll.text[i]
			if escaped {
				escaped = false
				continue
			}
			if ch == '\\' {
				escaped = true
				continue
			}
			if ch == '"' {
				inQuote = !inQuote
			}
		}
		if inQuote {
			return fmt.Errorf("ModSecurity syntax error in %s:%d: unterminated double quote", logicalPath, ll.lineNum)
		}

		fields := strings.Fields(ll.text)
		if len(fields) == 0 {
			continue
		}
		directive := fields[0]
		if directive == "Include" {
			if len(fields) < 2 {
				return fmt.Errorf("ModSecurity syntax error in %s:%d: Include missing path", logicalPath, ll.lineNum)
			}
			incPath := strings.Trim(fields[1], `"`)
			if !strings.ContainsAny(incPath, "*?[") {
				if _, err := os.Stat(hostPathFn(incPath)); err != nil {
					return fmt.Errorf("ModSecurity config error in %s:%d: included file %s not found", logicalPath, ll.lineNum, incPath)
				}
			}
			continue
		}
		if !strings.HasPrefix(directive, "Sec") {
			return fmt.Errorf("ModSecurity syntax error in %s:%d: unknown directive %q", logicalPath, ll.lineNum, directive)
		}
		if directive == "SecRule" && len(fields) < 3 {
			return fmt.Errorf("ModSecurity syntax error in %s:%d: SecRule requires variables and operator", logicalPath, ll.lineNum)
		}
	}

	return nil
}

// ReloadOrRollback validates OLS config, reloads OLS cleanly, verifies process health
// AND checks OLS error.log for any newly emitted `[Module:mod_security]` load errors,
// automatically restoring the backup snapshot + reloading if any step fails.
func (a *OlsWafAdapter) ReloadOrRollback(backup BackupHandle) error {
	ctx := context.Background()

	if err := a.ValidateConfig(); err != nil {
		rbErr := restoreBackupSnapshot(backup)
		cleanupBackupSnapshot(backup)
		if rbErr != nil {
			return fmt.Errorf("config validation failed (%v) AND rollback failed (%v)", err, rbErr)
		}
		return fmt.Errorf("config validation failed; rolled back to previous config: %w", err)
	}

	errLogPath := a.errorLogPath()
	var errLogOffset int64
	if st, err := os.Stat(errLogPath); err == nil {
		errLogOffset = st.Size()
	}

	if _, err := a.opts.Runner.Run(ctx, a.lswsctrlPath(), "reload"); err != nil {
		rbErr := restoreBackupSnapshot(backup)
		_, _ = a.opts.Runner.Run(ctx, a.lswsctrlPath(), "reload")
		cleanupBackupSnapshot(backup)
		if rbErr != nil {
			return fmt.Errorf("OLS reload failed (%v) AND rollback failed (%v)", err, rbErr)
		}
		return fmt.Errorf("OLS reload failed; rolled back to previous working config: %w", err)
	}

	if _, err := a.opts.Runner.Run(ctx, a.lswsctrlPath(), "status"); err != nil {
		rbErr := restoreBackupSnapshot(backup)
		_, _ = a.opts.Runner.Run(ctx, a.lswsctrlPath(), "reload")
		cleanupBackupSnapshot(backup)
		if rbErr != nil {
			return fmt.Errorf("OLS health check failed after reload (%v) AND rollback failed (%v)", err, rbErr)
		}
		return fmt.Errorf("OLS health check failed after reload; rolled back to previous working config: %w", err)
	}

	// Check OLS error.log for any `[Module:mod_security]` rule load errors emitted during reload.
	if modErr := a.checkModSecurityReloadErrors(errLogPath, errLogOffset); modErr != nil {
		rbErr := restoreBackupSnapshot(backup)
		_, _ = a.opts.Runner.Run(ctx, a.lswsctrlPath(), "reload")
		cleanupBackupSnapshot(backup)
		if rbErr != nil {
			return fmt.Errorf("ModSecurity load failed (%v) AND rollback failed (%v)", modErr, rbErr)
		}
		return fmt.Errorf("ModSecurity load failed after reload; rolled back to previous working config: %w", modErr)
	}

	cleanupBackupSnapshot(backup)
	return nil
}

func (a *OlsWafAdapter) checkModSecurityReloadErrors(errLogPath string, startOffset int64) error {
	// Only pause briefly in real production execution (RootDir == ""), never slow down unit tests.
	if a.opts.RootDir == "" {
		time.Sleep(400 * time.Millisecond)
	}

	f, err := os.Open(errLogPath)
	if err != nil {
		return nil
	}
	defer f.Close()

	st, err := f.Stat()
	if err != nil {
		return nil
	}
	if st.Size() < startOffset {
		startOffset = 0
	}
	if _, err := f.Seek(startOffset, io.SeekStart); err != nil {
		return nil
	}
	data, err := io.ReadAll(f)
	if err != nil || len(data) == 0 {
		return nil
	}

	for _, line := range strings.Split(string(data), "\n") {
		if strings.Contains(line, "[ERROR]") &&
			(strings.Contains(line, "[Module:mod_security]") || strings.Contains(line, "mod_security")) {
			return fmt.Errorf("%s", strings.TrimSpace(line))
		}
	}
	return nil
}

// QueryAuditHits reads, parses, filters, and redacts ModSecurity audit hits.
func (a *OlsWafAdapter) QueryAuditHits(filter AuditQueryFilter) ([]AuditHit, error) {
	auditPath := a.opts.hostPath(a.opts.Layout.AuditLogPath())
	return QueryAuditLogFile(auditPath, filter)
}

func (a *OlsWafAdapter) ensureManagedDirectories(layout SharedWafLayout, worker WorkerIdentity) error {
	layout = layout.normalized()
	dirs := []struct {
		path  string
		mode  os.FileMode
		chown bool
	}{
		{a.opts.hostPath(layout.BaseDir), 0o750, false},
		{a.opts.hostPath(filepath.Join(layout.BaseDir, "base")), 0o750, false},
		{a.opts.hostPath(filepath.Join(layout.BaseDir, "crs")), 0o750, false},
		{a.opts.hostPath(layout.CRSUpstreamDir()), 0o750, false},
		{a.opts.hostPath(filepath.Join(layout.BaseDir, "exclusions")), 0o750, false},
		{a.opts.hostPath(filepath.Join(layout.BaseDir, "domains")), 0o750, false},
		{a.opts.hostPath(layout.LogDir), 0o750, true},
		{a.opts.hostPath(layout.VarLibDir), 0o770, true},
		{a.opts.hostPath(layout.TmpDir()), 0o770, true},
		{a.opts.hostPath(layout.DataDir()), 0o770, true},
	}

	for _, d := range dirs {
		if err := os.MkdirAll(d.path, d.mode); err != nil {
			return fmt.Errorf("mkdir %s: %w", d.path, err)
		}
		_ = os.Chmod(d.path, d.mode)
		if d.chown {
			_ = ChownWorker(d.path, worker)
		}
	}

	// Ensure audit log file exists with strict non-world-readable permissions (0640).
	auditHostPath := a.opts.hostPath(layout.AuditLogPath())
	if _, err := os.Stat(auditHostPath); os.IsNotExist(err) {
		f, err := os.OpenFile(auditHostPath, os.O_CREATE|os.O_WRONLY, 0o640)
		if err != nil {
			return fmt.Errorf("create audit log %s: %w", auditHostPath, err)
		}
		_ = f.Close()
		_ = os.Chmod(auditHostPath, 0o640)
		_ = ChownWorker(auditHostPath, worker)
	}

	return nil
}

func (a *OlsWafAdapter) ensureLogrotateConfig(layout SharedWafLayout, worker WorkerIdentity) error {
	logrotateDir := a.opts.hostPath("/etc/logrotate.d")
	if err := os.MkdirAll(logrotateDir, 0o755); err != nil {
		return fmt.Errorf("mkdir %s: %w", logrotateDir, err)
	}

	content := fmt.Sprintf(`# Managed by LiteControl WAF — DO NOT EDIT MANUALLY
%s {
    daily
    maxsize 50M
    rotate 14
    missingok
    notifempty
    compress
    delaycompress
    copytruncate
    create 0640 %s %s
}
`, layout.AuditLogPath(), worker.User, worker.Group)

	target := filepath.Join(logrotateDir, "litecontrol-waf")
	return writeFileAtomic(target, []byte(content), 0o644)
}

func (a *OlsWafAdapter) updateHttpdModSecurityBlock(httpdConfPath string, layout SharedWafLayout) error {
	raw, err := os.ReadFile(httpdConfPath)
	if err != nil {
		return fmt.Errorf("read %s: %w", httpdConfPath, err)
	}

	ruleFiles := []string{
		layout.BaseModSecurityConfPath(),
		layout.CRSSetupConfPath(),
		layout.GlobalBeforeConfPath(),
	}

	// Enumerate upstream CRS rule files in canonical sorted order.
	upstreamRulesHostDir := a.opts.hostPath(filepath.Join(layout.CRSUpstreamDir(), "rules"))
	if entries, err := os.ReadDir(upstreamRulesHostDir); err == nil {
		var confNames []string
		for _, e := range entries {
			if !e.IsDir() && strings.HasSuffix(e.Name(), ".conf") {
				confNames = append(confNames, e.Name())
			}
		}
		sort.Strings(confNames)
		for _, name := range confNames {
			ruleFiles = append(ruleFiles, filepath.ToSlash(filepath.Join(layout.CRSUpstreamDir(), "rules", name)))
		}
	}

	ruleFiles = append(ruleFiles, layout.GlobalAfterConfPath())

	var block strings.Builder
	block.WriteString("module mod_security {\n")
	block.WriteString("  ls_enabled              1\n")
	block.WriteString("  modsecurity             on\n")
	for _, rf := range ruleFiles {
		fmt.Fprintf(&block, "  modsecurity_rules_file  %s\n", rf)
	}
	block.WriteString("}\n")

	updated := upsertModuleModSecurityBlock(string(raw), block.String())
	return writeFileAtomic(httpdConfPath, []byte(updated), 0o640)
}

func (a *OlsWafAdapter) updateVhostModSecurityBlock(vhostConfPath string, vhostWafConfLogicalPath string, effectiveMode WafMode) error {
	raw, err := os.ReadFile(vhostConfPath)
	if err != nil {
		return fmt.Errorf("read %s: %w", vhostConfPath, err)
	}

	modsecDirective := "on"
	if effectiveMode == ModeOff {
		modsecDirective = "off"
	}

	var block strings.Builder
	block.WriteString("module mod_security {\n")
	block.WriteString("  ls_enabled              1\n")
	fmt.Fprintf(&block, "  modsecurity             %s\n", modsecDirective)
	fmt.Fprintf(&block, "  modsecurity_rules_file  %s\n", vhostWafConfLogicalPath)
	block.WriteString("}\n")

	updated := upsertModuleModSecurityBlock(string(raw), block.String())
	return writeFileAtomic(vhostConfPath, []byte(updated), 0o640)
}

// upsertModuleModSecurityBlock replaces an existing `module mod_security { ... }` block
// (handling multiline backtick blocks from legacy configs cleanly) or appends the new block.
func upsertModuleModSecurityBlock(content string, newBlock string) string {
	cleaned := strings.TrimRight(stripModuleModSecurityBlock(content), "\r\n")
	if cleaned == "" {
		return newBlock
	}
	return cleaned + "\n\n" + newBlock
}

// stripModuleModSecurityBlock removes any existing `module mod_security { ... }` block.
func stripModuleModSecurityBlock(content string) string {
	lines := strings.Split(content, "\n")
	var out []string
	inBlock := false
	inBacktick := false
	braceDepth := 0

	for _, line := range lines {
		trimmed := strings.TrimSpace(line)
		if !inBlock {
			if strings.HasPrefix(trimmed, "module mod_security") && strings.Contains(trimmed, "{") {
				inBlock = true
				braceDepth = strings.Count(line, "{") - strings.Count(line, "}")
				if strings.Count(line, "`")%2 == 1 {
					inBacktick = !inBacktick
				}
				if braceDepth <= 0 && !inBacktick {
					inBlock = false
				}
				continue
			}
			out = append(out, line)
			continue
		}

		if strings.Count(line, "`")%2 == 1 {
			inBacktick = !inBacktick
		}
		if !inBacktick {
			braceDepth += strings.Count(line, "{")
			braceDepth -= strings.Count(line, "}")
			if braceDepth <= 0 {
				inBlock = false
			}
		}
	}

	return strings.Join(out, "\n")
}

func writeFileAtomic(targetPath string, data []byte, mode os.FileMode) error {
	dir := filepath.Dir(targetPath)
	if err := os.MkdirAll(dir, 0o750); err != nil {
		return err
	}
	tmp, err := os.CreateTemp(dir, ".lc-waf-*.tmp")
	if err != nil {
		return err
	}
	tmpName := tmp.Name()
	if _, err := tmp.Write(data); err != nil {
		_ = tmp.Close()
		_ = os.Remove(tmpName)
		return err
	}
	if err := tmp.Sync(); err != nil {
		_ = tmp.Close()
		_ = os.Remove(tmpName)
		return err
	}
	if err := tmp.Close(); err != nil {
		_ = os.Remove(tmpName)
		return err
	}
	if err := os.Chmod(tmpName, mode); err != nil {
		_ = os.Remove(tmpName)
		return err
	}
	if err := os.Rename(tmpName, targetPath); err != nil {
		_ = os.Remove(tmpName)
		return err
	}
	return nil
}

func createBackupSnapshot(paths []string) (BackupHandle, error) {
	dir, err := os.MkdirTemp("", "lc-waf-backup-*")
	if err != nil {
		return BackupHandle{}, err
	}
	handle := BackupHandle{Dir: dir}

	for idx, p := range paths {
		info, err := os.Stat(p)
		if os.IsNotExist(err) {
			handle.Entries = append(handle.Entries, BackupEntry{
				TargetPath: p,
				Existed:    false,
			})
			continue
		}
		if err != nil {
			cleanupBackupSnapshot(handle)
			return BackupHandle{}, err
		}
		if info.IsDir() {
			continue
		}

		dst := filepath.Join(dir, fmt.Sprintf("%03d_%s", idx, filepath.Base(p)))
		if err := copyFile(p, dst, info.Mode().Perm()); err != nil {
			cleanupBackupSnapshot(handle)
			return BackupHandle{}, err
		}
		handle.Entries = append(handle.Entries, BackupEntry{
			TargetPath: p,
			BackupPath: dst,
			Existed:    true,
			Mode:       uint32(info.Mode().Perm()),
		})
	}

	return handle, nil
}

func restoreBackupSnapshot(handle BackupHandle) error {
	var firstErr error
	for _, entry := range handle.Entries {
		if !entry.Existed {
			if err := os.Remove(entry.TargetPath); err != nil && !os.IsNotExist(err) && firstErr == nil {
				firstErr = err
			}
			continue
		}
		data, err := os.ReadFile(entry.BackupPath)
		if err != nil {
			if firstErr == nil {
				firstErr = err
			}
			continue
		}
		mode := os.FileMode(entry.Mode)
		if mode == 0 {
			mode = 0o640
		}
		if err := writeFileAtomic(entry.TargetPath, data, mode); err != nil && firstErr == nil {
			firstErr = err
		}
	}
	return firstErr
}

func cleanupBackupSnapshot(handle BackupHandle) {
	if handle.Dir != "" {
		_ = os.RemoveAll(handle.Dir)
	}
}

func copyFile(src, dst string, mode os.FileMode) error {
	in, err := os.Open(src)
	if err != nil {
		return err
	}
	defer in.Close()

	out, err := os.OpenFile(dst, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, mode)
	if err != nil {
		return err
	}
	defer out.Close()

	if _, err := io.Copy(out, in); err != nil {
		return err
	}
	return out.Sync()
}

var (
	olsVersionRegex = regexp.MustCompile(`(?i)LiteSpeed/([0-9]+\.[0-9]+(?:\.[0-9]+)*)`)
	crsVersionRegex = regexp.MustCompile(`v?([0-9]+\.[0-9]+\.[0-9]+)`)
)

func parseOlsVersionOutput(out string) string {
	if m := olsVersionRegex.FindStringSubmatch(out); len(m) >= 2 {
		return m[1]
	}
	return strings.TrimSpace(strings.Split(out, "\n")[0])
}

func detectInstalledCRSVersion(upstreamDir string) string {
	for _, candidate := range []string{"VERSION", "CHANGES", "CHANGELOG.md"} {
		p := filepath.Join(upstreamDir, candidate)
		data, err := os.ReadFile(p)
		if err != nil {
			continue
		}
		if m := crsVersionRegex.FindStringSubmatch(string(data)); len(m) >= 2 {
			return m[1]
		}
	}
	return ""
}

func detectCRSVersionFromSetup(setupPath string) string {
	data, err := os.ReadFile(setupPath)
	if err != nil {
		return ""
	}
	re := regexp.MustCompile(`OWASP_CRS/([0-9]+\.[0-9]+\.[0-9]+)`)
	if m := re.FindStringSubmatch(string(data)); len(m) >= 2 {
		return m[1]
	}
	return ""
}
