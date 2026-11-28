package waf

import (
	"bytes"
	"context"
	"encoding/xml"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"time"
)

// LswsWafAdapter implements WafAdapter for LiteSpeed Web Server Enterprise (LSWS).
// It reuses the exact same engine-agnostic `/etc/litecontrol/waf/...` `.conf` files
// and wires them via native LSWS XML (`httpd_config.xml` and `vhconf.xml`) with:
//   - Forced `SecAuditLogType Serial` (LSWS ignores concurrent audit logging)
//   - Default `.htaccess` WAF override protection (`<disableHtaccessOverride>1</disableHtaccessOverride>`)
//   - Multi-OS worker ownership (Debian/Ubuntu + RHEL/Rocky/AlmaLinux) and SELinux contexts
//   - Atomic validation, graceful reload, and automatic rollback on failure
type LswsWafAdapter struct {
	opts AdapterOptions
}

// NewLswsWafAdapter creates a LiteSpeed Enterprise WAF adapter.
func NewLswsWafAdapter(opts AdapterOptions) *LswsWafAdapter {
	return &LswsWafAdapter{opts: opts.normalized()}
}

func (a *LswsWafAdapter) httpdXMLPath() string {
	return a.opts.hostPath(filepath.Join(a.opts.OlsDir, "conf", "httpd_config.xml"))
}

func (a *LswsWafAdapter) vhostXMLPath(domain string) string {
	return a.opts.hostPath(filepath.Join(a.opts.OlsDir, "conf", "vhosts", domain, "vhconf.xml"))
}

func (a *LswsWafAdapter) lswsBinaryPath() string {
	return filepath.Join(a.opts.OlsDir, "bin", "litespeed")
}

func (a *LswsWafAdapter) lswsBinaryHostPath() string {
	return a.opts.hostPath(a.lswsBinaryPath())
}

func (a *LswsWafAdapter) lswsctrlPath() string {
	return filepath.Join(a.opts.OlsDir, "bin", "lswsctrl")
}

func (a *LswsWafAdapter) errorLogPath() string {
	return a.opts.hostPath(filepath.Join(a.opts.OlsDir, "logs", "error.log"))
}

func (a *LswsWafAdapter) defaultSecurityAuditLogPath() string {
	return a.opts.hostPath(filepath.Join(a.opts.OlsDir, "logs", "security_audit.log"))
}

// Detect inspects the LiteSpeed Enterprise installation, native WAF availability,
// CRS version, OS family, SELinux status, and engine capabilities.
func (a *LswsWafAdapter) Detect() (EngineInfo, error) {
	osInfo, _ := DetectOSFamily(a.opts.RootDir)

	engineVersion := ""
	if data, err := os.ReadFile(a.opts.hostPath(filepath.Join(a.opts.OlsDir, "VERSION"))); err == nil {
		engineVersion = strings.TrimSpace(string(data))
	} else if a.opts.Runner != nil {
		if out, err := a.opts.Runner.Run(context.Background(), a.lswsBinaryPath(), "-v"); err == nil {
			engineVersion = parseOlsVersionOutput(out)
		}
	}

	_, statErr := os.Stat(a.lswsBinaryHostPath())
	moduleInstalled := statErr == nil

	crsVersion := detectInstalledCRSVersion(a.opts.hostPath(a.opts.Layout.CRSUpstreamDir()))
	if crsVersion == "" {
		crsVersion = detectCRSVersionFromSetup(a.opts.hostPath(a.opts.Layout.CRSSetupConfPath()))
	}

	return EngineInfo{
		Engine:           "litespeed_enterprise",
		EngineVersion:    engineVersion,
		WafEngine:        "lsws_native",
		ModuleInstalled:  moduleInstalled,
		CRSVersion:       crsVersion,
		OSFamily:         osInfo.Family,
		SELinuxEnforcing: IsSelinuxEnforcing(a.opts.RootDir, a.opts.Runner),
		Capabilities: EngineCapabilities{
			SupportsHtaccessOverride:   true,
			SupportsJSONAuditLog:       false,
			SupportsConcurrentAuditLog: false,
			SupportsCaptchaAction:      true,
		},
	}, nil
}

// InstallOrVerify verifies LiteSpeed Enterprise is installed (native WAF is built-in),
// creates managed WAF directories with dynamic worker ownership parsed from `httpd_config.xml`,
// installs logrotate policy, and applies SELinux contexts when Enforcing on RHEL-family hosts.
func (a *LswsWafAdapter) InstallOrVerify(osFamily string) error {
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

	if _, err := os.Stat(a.lswsBinaryHostPath()); err != nil {
		return fmt.Errorf("LiteSpeed Enterprise binary not found at %s (native WAF requires LSWS Enterprise): %w", a.lswsBinaryHostPath(), err)
	}

	worker := ParseLswsWorkerIdentity(a.httpdXMLPath(), osFamily)
	if err := ensureManagedWafDirectories(a.opts, a.opts.Layout, worker); err != nil {
		return err
	}

	if err := ensureWafLogrotateConfig(a.opts, a.opts.Layout, worker); err != nil {
		return err
	}

	if err := EnsureSELinuxContexts(ctx, a.opts.RootDir, osFamily, a.opts.Runner, a.opts.Layout); err != nil {
		return err
	}

	return nil
}

// ApplyGlobalConfig renders and atomically applies the shared ModSecurity `.conf` files
// (enforcing `SecAuditLogType Serial` without JSON format) and updates LSWS's native
// `httpd_config.xml` `<requestFilter>` block with ordered `Include` directives and rollback protection.
func (a *LswsWafAdapter) ApplyGlobalConfig(layout SharedWafLayout, cfg GlobalWafConfig) error {
	layout = layout.normalized()
	if err := ValidateGlobalConfig(cfg); err != nil {
		return err
	}

	info, _ := a.Detect()
	// LSWS Enterprise requires Serial audit logging (never JSON/Concurrent).
	renderOpts := RenderOptions{
		UseJSONAuditLog: false,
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

	worker := ParseLswsWorkerIdentity(a.httpdXMLPath(), info.OSFamily)
	if err := ensureManagedWafDirectories(a.opts, layout, worker); err != nil {
		return err
	}

	httpdXML := a.httpdXMLPath()
	snapshotPaths := []string{
		httpdXML,
		a.opts.hostPath(layout.BaseModSecurityConfPath()),
		a.opts.hostPath(layout.CRSSetupConfPath()),
		a.opts.hostPath(layout.GlobalBeforeConfPath()),
		a.opts.hostPath(layout.GlobalAfterConfPath()),
	}

	backup, err := createBackupSnapshot(snapshotPaths)
	if err != nil {
		return fmt.Errorf("snapshot global LSWS WAF config: %w", err)
	}

	for _, t := range targets {
		hostTarget := a.opts.hostPath(t.logicalPath)
		if err := writeFileAtomic(hostTarget, []byte(t.content), 0o640); err != nil {
			_ = restoreBackupSnapshot(backup)
			cleanupBackupSnapshot(backup)
			return fmt.Errorf("write %s: %w", t.logicalPath, err)
		}
		_ = ChownWorker(hostTarget, worker)
	}

	if err := a.updateHttpdRequestFilterXML(httpdXML, layout); err != nil {
		_ = restoreBackupSnapshot(backup)
		cleanupBackupSnapshot(backup)
		return fmt.Errorf("update httpd_config.xml: %w", err)
	}

	return a.ReloadOrRollback(backup)
}

// ApplyDomainConfig renders and atomically applies per-domain WAF `.conf` files and attaches
// the vhost `<requestFilter>` block in native `vhconf.xml` with `.htaccess` override protection
// (`<disableHtaccessOverride>1</disableHtaccessOverride>` by default) and rollback protection.
func (a *LswsWafAdapter) ApplyDomainConfig(domain string, layout SharedWafLayout, cfg DomainWafConfig) error {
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

	vhostXML := a.vhostXMLPath(domain)
	if _, err := os.Stat(vhostXML); err != nil {
		return fmt.Errorf("LSWS vhost XML config not found for %s at %s: %w", domain, vhostXML, err)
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
	worker := ParseLswsWorkerIdentity(a.httpdXMLPath(), info.OSFamily)
	domainHostDir := a.opts.hostPath(filepath.Dir(vhostWafPath))
	if err := os.MkdirAll(domainHostDir, 0o750); err != nil {
		return fmt.Errorf("mkdir %s: %w", domainHostDir, err)
	}
	_ = ChownWorker(domainHostDir, worker)

	snapshotPaths := []string{
		vhostXML,
		a.opts.hostPath(vhostWafPath),
		a.opts.hostPath(beforePath),
		a.opts.hostPath(afterPath),
	}
	if updateGlobalBefore {
		snapshotPaths = append(snapshotPaths, a.opts.hostPath(layout.GlobalBeforeConfPath()))
	}

	backup, err := createBackupSnapshot(snapshotPaths)
	if err != nil {
		return fmt.Errorf("snapshot domain LSWS WAF config for %s: %w", domain, err)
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
			cleanupBackupSnapshot(backup)
			return fmt.Errorf("write %s: %w", w.hostPath, err)
		}
		_ = ChownWorker(w.hostPath, worker)
	}

	if err := a.updateVhostRequestFilterXML(vhostXML, vhostWafPath, effectiveMode, cfg.AllowHtaccessOverride); err != nil {
		_ = restoreBackupSnapshot(backup)
		cleanupBackupSnapshot(backup)
		return fmt.Errorf("update vhconf.xml for %s: %w", domain, err)
	}

	return a.ReloadOrRollback(backup)
}

// RemoveDomainConfig strips `<requestFilter>` from `vhconf.xml` and removes
// `/etc/litecontrol/waf/domains/<domain>/` with atomic rollback protection.
func (a *LswsWafAdapter) RemoveDomainConfig(domain string) error {
	if err := ValidateDomainName(domain); err != nil {
		return err
	}

	vhostXML := a.vhostXMLPath(domain)
	domainDirLogical, err := a.opts.Layout.DomainDir(domain)
	if err != nil {
		return err
	}
	domainHostDir := a.opts.hostPath(domainDirLogical)

	var snapshotPaths []string
	if _, err := os.Stat(vhostXML); err == nil {
		snapshotPaths = append(snapshotPaths, vhostXML)
	}
	for _, name := range []string{"vhost-waf.conf", "before.conf", "after.conf"} {
		p := filepath.Join(domainHostDir, name)
		if _, err := os.Stat(p); err == nil {
			snapshotPaths = append(snapshotPaths, p)
		}
	}

	backup, err := createBackupSnapshot(snapshotPaths)
	if err != nil {
		return fmt.Errorf("snapshot LSWS domain removal for %s: %w", domain, err)
	}

	if _, err := os.Stat(vhostXML); err == nil {
		raw, err := os.ReadFile(vhostXML)
		if err != nil {
			_ = restoreBackupSnapshot(backup)
			cleanupBackupSnapshot(backup)
			return fmt.Errorf("read %s: %w", vhostXML, err)
		}
		cleaned := stripXMLRequestFilterBlock(string(raw))
		if err := writeFileAtomic(vhostXML, []byte(cleaned), 0o640); err != nil {
			_ = restoreBackupSnapshot(backup)
			cleanupBackupSnapshot(backup)
			return fmt.Errorf("write %s: %w", vhostXML, err)
		}
	}

	if err := os.RemoveAll(domainHostDir); err != nil {
		_ = restoreBackupSnapshot(backup)
		cleanupBackupSnapshot(backup)
		return fmt.Errorf("remove %s: %w", domainHostDir, err)
	}

	return a.ReloadOrRollback(backup)
}

// ValidateConfig validates LSWS XML well-formedness (`httpd_config.xml` and all `vhconf.xml`),
// statically validates all managed WAF `.conf` files, and runs `litespeed -t`.
func (a *LswsWafAdapter) ValidateConfig() error {
	httpdXML := a.httpdXMLPath()
	rawHttpd, err := os.ReadFile(httpdXML)
	if err != nil {
		return fmt.Errorf("LSWS httpd_config.xml missing at %s: %w", httpdXML, err)
	}
	if err := validateWellFormedXML(httpdXML, rawHttpd); err != nil {
		return err
	}

	vhostsDir := a.opts.hostPath(filepath.Join(a.opts.OlsDir, "conf", "vhosts"))
	if entries, err := os.ReadDir(vhostsDir); err == nil {
		for _, e := range entries {
			if !e.IsDir() {
				continue
			}
			vhPath := filepath.Join(vhostsDir, e.Name(), "vhconf.xml")
			data, readErr := os.ReadFile(vhPath)
			if readErr != nil {
				if os.IsNotExist(readErr) {
					continue
				}
				return fmt.Errorf("read %s: %w", vhPath, readErr)
			}
			if err := validateWellFormedXML(vhPath, data); err != nil {
				return err
			}
		}
	}

	if err := validateManagedWafConfFiles(a.opts); err != nil {
		return err
	}

	out, err := a.opts.Runner.Run(context.Background(), a.lswsBinaryPath(), "-t")
	if err != nil {
		if !isBenignOlsConfigTestOutput(out) {
			return fmt.Errorf("LSWS config validation failed: %w (%s)", err, strings.TrimSpace(out))
		}
	}
	return nil
}

// ReloadOrRollback validates LSWS configuration, performs a graceful reload, verifies
// process health and error.log for newly emitted WAF load errors, and automatically
// restores the backup snapshot + reloads if any step fails.
func (a *LswsWafAdapter) ReloadOrRollback(backup BackupHandle) error {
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
			return fmt.Errorf("LSWS reload failed (%v) AND rollback failed (%v)", err, rbErr)
		}
		return fmt.Errorf("LSWS reload failed; rolled back to previous working config: %w", err)
	}

	if _, err := a.opts.Runner.Run(ctx, a.lswsctrlPath(), "status"); err != nil {
		rbErr := restoreBackupSnapshot(backup)
		_, _ = a.opts.Runner.Run(ctx, a.lswsctrlPath(), "reload")
		cleanupBackupSnapshot(backup)
		if rbErr != nil {
			return fmt.Errorf("LSWS health check failed after reload (%v) AND rollback failed (%v)", err, rbErr)
		}
		return fmt.Errorf("LSWS health check failed after reload; rolled back to previous working config: %w", err)
	}

	if wafErr := a.checkLswsWafReloadErrors(errLogPath, errLogOffset); wafErr != nil {
		rbErr := restoreBackupSnapshot(backup)
		_, _ = a.opts.Runner.Run(ctx, a.lswsctrlPath(), "reload")
		cleanupBackupSnapshot(backup)
		if rbErr != nil {
			return fmt.Errorf("LSWS WAF load failed (%v) AND rollback failed (%v)", wafErr, rbErr)
		}
		return fmt.Errorf("LSWS WAF load failed after reload; rolled back to previous working config: %w", wafErr)
	}

	cleanupBackupSnapshot(backup)
	return nil
}

func (a *LswsWafAdapter) checkLswsWafReloadErrors(errLogPath string, startOffset int64) error {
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
		if !strings.Contains(line, "[ERROR]") {
			continue
		}
		lower := strings.ToLower(line)
		if strings.Contains(lower, "mod_security") ||
			strings.Contains(lower, "modsecurity") ||
			strings.Contains(lower, "requestfilter") ||
			strings.Contains(lower, "[waf]") {
			return fmt.Errorf("%s", strings.TrimSpace(line))
		}
	}
	return nil
}

// QueryAuditHits reads, parses, filters, and redacts LSWS serial audit hits from
// the configured `layout.AuditLogPath()` (falling back to LSWS's default `security_audit.log`
// if the primary log is absent or empty).
func (a *LswsWafAdapter) QueryAuditHits(filter AuditQueryFilter) ([]AuditHit, error) {
	primaryPath := a.opts.hostPath(a.opts.Layout.AuditLogPath())
	if st, err := os.Stat(primaryPath); err == nil && st.Size() > 0 {
		return QueryAuditLogFile(primaryPath, filter)
	}

	fallbackPath := a.defaultSecurityAuditLogPath()
	if st, err := os.Stat(fallbackPath); err == nil && st.Size() > 0 {
		return QueryAuditLogFile(fallbackPath, filter)
	}

	return QueryAuditLogFile(primaryPath, filter)
}

func (a *LswsWafAdapter) updateHttpdRequestFilterXML(httpdXMLPath string, layout SharedWafLayout) error {
	raw, err := os.ReadFile(httpdXMLPath)
	if err != nil {
		return fmt.Errorf("read %s: %w", httpdXMLPath, err)
	}

	ruleFiles := []string{
		layout.BaseModSecurityConfPath(),
		layout.CRSSetupConfPath(),
		layout.GlobalBeforeConfPath(),
	}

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

	var includes strings.Builder
	for i, rf := range ruleFiles {
		if i > 0 {
			includes.WriteByte('\n')
		}
		fmt.Fprintf(&includes, "Include %s", rf)
	}

	var block strings.Builder
	block.WriteString("  <requestFilter>\n")
	block.WriteString("    <enable>1</enable>\n")
	block.WriteString("    <scanPost>1</scanPost>\n")
	block.WriteString("    <logLevel>0</logLevel>\n")
	block.WriteString("    <disableHtaccessOverride>1</disableHtaccessOverride>\n")
	block.WriteString("    <secAuditLogEngine>1</secAuditLogEngine>\n")
	fmt.Fprintf(&block, "    <secAuditLog>%s</secAuditLog>\n", xmlEscapeText(layout.AuditLogPath()))
	block.WriteString("    <secAuditLogParts>ABIJDEFHZ</secAuditLogParts>\n")
	block.WriteString("    <requestFilterRuleSetList>\n")
	block.WriteString("      <requestFilterRuleSet>\n")
	block.WriteString("        <name>litecontrol-waf</name>\n")
	block.WriteString("        <enabled>1</enabled>\n")
	fmt.Fprintf(&block, "        <rules>%s</rules>\n", xmlEscapeText(includes.String()))
	block.WriteString("      </requestFilterRuleSet>\n")
	block.WriteString("    </requestFilterRuleSetList>\n")
	block.WriteString("  </requestFilter>")

	updated, err := upsertXMLRequestFilterBlock(string(raw), "</httpServerConfig>", block.String())
	if err != nil {
		return err
	}
	return writeFileAtomic(httpdXMLPath, []byte(updated), 0o640)
}

func (a *LswsWafAdapter) updateVhostRequestFilterXML(vhostXMLPath string, vhostWafConfLogicalPath string, effectiveMode WafMode, allowHtaccessOverride bool) error {
	raw, err := os.ReadFile(vhostXMLPath)
	if err != nil {
		return fmt.Errorf("read %s: %w", vhostXMLPath, err)
	}

	enableVal := 1
	if effectiveMode == ModeOff {
		enableVal = 0
	}

	// Default Disable .htaccess Override to Yes (1) unless explicitly allowed by policy.
	disableHtaccess := 1
	if allowHtaccessOverride {
		disableHtaccess = 0
	}

	var block strings.Builder
	block.WriteString("  <requestFilter>\n")
	fmt.Fprintf(&block, "    <enable>%d</enable>\n", enableVal)
	fmt.Fprintf(&block, "    <disableHtaccessOverride>%d</disableHtaccessOverride>\n", disableHtaccess)
	block.WriteString("    <requestFilterRuleSetList>\n")
	block.WriteString("      <requestFilterRuleSet>\n")
	block.WriteString("        <name>litecontrol-waf-vhost</name>\n")
	block.WriteString("        <enabled>1</enabled>\n")
	fmt.Fprintf(&block, "        <rules>%s</rules>\n", xmlEscapeText("Include "+vhostWafConfLogicalPath))
	block.WriteString("      </requestFilterRuleSet>\n")
	block.WriteString("    </requestFilterRuleSetList>\n")
	block.WriteString("  </requestFilter>")

	updated, err := upsertXMLRequestFilterBlock(string(raw), "</virtualHostConfig>", block.String())
	if err != nil {
		return err
	}
	return writeFileAtomic(vhostXMLPath, []byte(updated), 0o640)
}

var xmlRequestFilterBlockRegex = regexp.MustCompile(`(?s)[ \t]*<requestFilter\b[^>]*>.*?</requestFilter>[ \t]*\r?\n?`)

func stripXMLRequestFilterBlock(content string) string {
	return xmlRequestFilterBlockRegex.ReplaceAllString(content, "")
}

func upsertXMLRequestFilterBlock(content string, closingRootTag string, newBlock string) (string, error) {
	cleaned := stripXMLRequestFilterBlock(content)
	idx := strings.LastIndex(cleaned, closingRootTag)
	if idx == -1 {
		return "", fmt.Errorf("missing expected root closing tag %s in LSWS XML config", closingRootTag)
	}
	prefix := strings.TrimRight(cleaned[:idx], "\r\n")
	suffix := cleaned[idx:]
	return prefix + "\n" + newBlock + "\n" + suffix, nil
}

func xmlEscapeText(s string) string {
	var buf bytes.Buffer
	_ = xml.EscapeText(&buf, []byte(s))
	return buf.String()
}

func validateWellFormedXML(path string, data []byte) error {
	dec := xml.NewDecoder(bytes.NewReader(data))
	for {
		_, err := dec.Token()
		if err != nil {
			if err == io.EOF {
				return nil
			}
			return fmt.Errorf("malformed LSWS XML config %s: %w", path, err)
		}
	}
}
