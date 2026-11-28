package waf

import (
	"fmt"
	"os"
	"path/filepath"
	"strings"
)

// LswsWafAdapter is the Phase 2 stub for LiteSpeed Web Server Enterprise.
// Full implementation is scheduled for Phase 5 without changing Laravel, Vue, or `.conf` renderers.
type LswsWafAdapter struct {
	opts AdapterOptions
}

// NewLswsWafAdapter creates a stub LiteSpeed Enterprise WAF adapter.
func NewLswsWafAdapter(opts AdapterOptions) *LswsWafAdapter {
	return &LswsWafAdapter{opts: opts.normalized()}
}

// Detect reports LiteSpeed Enterprise engine identity and capabilities.
func (a *LswsWafAdapter) Detect() (EngineInfo, error) {
	osInfo, _ := DetectOSFamily(a.opts.RootDir)
	version := ""
	if data, err := os.ReadFile(a.opts.hostPath(filepath.Join(a.opts.OlsDir, "VERSION"))); err == nil {
		version = strings.TrimSpace(string(data))
	}

	return EngineInfo{
		Engine:           "litespeed_enterprise",
		EngineVersion:    version,
		WafEngine:        "lsws_native",
		ModuleInstalled:  true,
		CRSVersion:       detectInstalledCRSVersion(a.opts.hostPath(a.opts.Layout.CRSUpstreamDir())),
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

func (a *LswsWafAdapter) InstallOrVerify(osFamily string) error {
	return fmt.Errorf("%w: litespeed_enterprise.InstallOrVerify", ErrEngineAdapterNotImplemented)
}

func (a *LswsWafAdapter) ApplyGlobalConfig(layout SharedWafLayout, cfg GlobalWafConfig) error {
	return fmt.Errorf("%w: litespeed_enterprise.ApplyGlobalConfig", ErrEngineAdapterNotImplemented)
}

func (a *LswsWafAdapter) ApplyDomainConfig(domain string, layout SharedWafLayout, cfg DomainWafConfig) error {
	return fmt.Errorf("%w: litespeed_enterprise.ApplyDomainConfig", ErrEngineAdapterNotImplemented)
}

func (a *LswsWafAdapter) RemoveDomainConfig(domain string) error {
	return fmt.Errorf("%w: litespeed_enterprise.RemoveDomainConfig", ErrEngineAdapterNotImplemented)
}

func (a *LswsWafAdapter) ValidateConfig() error {
	return fmt.Errorf("%w: litespeed_enterprise.ValidateConfig", ErrEngineAdapterNotImplemented)
}

func (a *LswsWafAdapter) ReloadOrRollback(backup BackupHandle) error {
	return fmt.Errorf("%w: litespeed_enterprise.ReloadOrRollback", ErrEngineAdapterNotImplemented)
}

func (a *LswsWafAdapter) QueryAuditHits(filter AuditQueryFilter) ([]AuditHit, error) {
	return nil, fmt.Errorf("%w: litespeed_enterprise.QueryAuditHits", ErrEngineAdapterNotImplemented)
}
