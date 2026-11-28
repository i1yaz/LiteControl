package waf

import (
	"fmt"
	"path/filepath"
	"strings"
)

const (
	// PinnedCRSVersion is the locked OWASP CRS LTS release for LiteControl WAF.
	PinnedCRSVersion      = "4.25.2"
	PinnedCRSSetupVersion = 4252

	// Default paths for engine-agnostic WAF configuration and runtime state.
	DefaultBaseDir   = "/etc/litecontrol/waf"
	DefaultLogDir    = "/var/log/litecontrol/waf"
	DefaultVarLibDir = "/var/lib/litecontrol/waf"

	// Default global settings (safe detection_only default on fresh install).
	DefaultMode                     = ModeDetectionOnly
	DefaultParanoiaLevel            = 1
	DefaultDetectionParanoiaLevel   = 0
	DefaultAnomalyInboundThreshold  = 5
	DefaultAnomalyOutboundThreshold = 4
	DefaultRequestBodyLimit         = int64(13107200) // 12.5 MiB
	DefaultRequestBodyNoFilesLimit  = int64(1048576)  // 1 MiB

	// Validation bounds.
	MinRequestBodyLimit        = int64(131072)    // 128 KiB
	MaxRequestBodyLimit        = int64(104857600) // 100 MiB
	MinRequestBodyNoFilesLimit = int64(65536)     // 64 KiB
	MaxRequestBodyNoFilesLimit = int64(16777216)  // 16 MiB
	MinAnomalyThreshold        = 1
	MaxAnomalyThreshold        = 100
	MinRuleID                  = 100000
	MaxRuleID                  = 999999
	ProtectedSetupRuleMin      = 900000
	ProtectedSetupRuleMax      = 901999
	MinURIExclusionModSecID    = 1000000
	MaxURIExclusionModSecID    = 1999999
	MaxURIPrefixLength         = 256
	MaxReasonLength            = 255
)

// ProtectedCoreRuleIDs lists core OWASP CRS anomaly evaluation and blocking
// engine rules that must never be disabled by global or tenant exclusions.
var ProtectedCoreRuleIDs = map[int]string{
	949110: "Inbound Anomaly Score Exceeded (core blocking evaluation)",
	959100: "Outbound Anomaly Score Exceeded (core blocking evaluation)",
	980130: "Inbound Anomaly Score Correlation",
	980140: "Outbound Anomaly Score Correlation",
}

// WafMode represents the engine-agnostic ModSecurity enforcement mode.
type WafMode string

const (
	ModeOff           WafMode = "off"
	ModeDetectionOnly WafMode = "detection_only"
	ModeOn            WafMode = "on"
	ModeInherit       WafMode = "inherit"
)

// SecRuleEngineValue converts a resolved WafMode to its ModSecurity directive value.
func (m WafMode) SecRuleEngineValue() (string, error) {
	switch m {
	case ModeOn:
		return "On", nil
	case ModeDetectionOnly:
		return "DetectionOnly", nil
	case ModeOff:
		return "Off", nil
	default:
		return "", fmt.Errorf("cannot render SecRuleEngine for unresolved mode %q", m)
	}
}

// StrictnessRank returns a comparable rank where off < detection_only < on.
func (m WafMode) StrictnessRank() (int, bool) {
	switch m {
	case ModeOff:
		return 0, true
	case ModeDetectionOnly:
		return 1, true
	case ModeOn:
		return 2, true
	default:
		return -1, false
	}
}

// SharedWafLayout defines the engine-agnostic filesystem paths shared by
// OpenLiteSpeed and future LiteSpeed Enterprise adapters.
type SharedWafLayout struct {
	BaseDir   string `json:"base_dir"`
	LogDir    string `json:"log_dir"`
	VarLibDir string `json:"var_lib_dir"`
}

// DefaultSharedWafLayout returns the canonical LiteControl WAF directory layout.
func DefaultSharedWafLayout() SharedWafLayout {
	return SharedWafLayout{
		BaseDir:   DefaultBaseDir,
		LogDir:    DefaultLogDir,
		VarLibDir: DefaultVarLibDir,
	}
}

func (l SharedWafLayout) normalized() SharedWafLayout {
	out := l
	if strings.TrimSpace(out.BaseDir) == "" {
		out.BaseDir = DefaultBaseDir
	}
	if strings.TrimSpace(out.LogDir) == "" {
		out.LogDir = DefaultLogDir
	}
	if strings.TrimSpace(out.VarLibDir) == "" {
		out.VarLibDir = DefaultVarLibDir
	}
	return out
}

func (l SharedWafLayout) BaseModSecurityConfPath() string {
	return filepath.ToSlash(filepath.Join(l.normalized().BaseDir, "base", "modsecurity.conf"))
}

// CRSUpstreamDir returns the strictly read-only OWASP CRS upstream directory.
func (l SharedWafLayout) CRSUpstreamDir() string {
	return filepath.ToSlash(filepath.Join(l.normalized().BaseDir, "crs", "upstream"))
}

func (l SharedWafLayout) CRSUpstreamRulesGlob() string {
	return filepath.ToSlash(filepath.Join(l.CRSUpstreamDir(), "rules", "*.conf"))
}

func (l SharedWafLayout) CRSSetupConfPath() string {
	return filepath.ToSlash(filepath.Join(l.normalized().BaseDir, "crs", "crs-setup.conf"))
}

func (l SharedWafLayout) GlobalBeforeConfPath() string {
	return filepath.ToSlash(filepath.Join(l.normalized().BaseDir, "exclusions", "global-before.conf"))
}

func (l SharedWafLayout) GlobalAfterConfPath() string {
	return filepath.ToSlash(filepath.Join(l.normalized().BaseDir, "exclusions", "global-after.conf"))
}

func (l SharedWafLayout) DomainDir(domain string) (string, error) {
	if err := ValidateDomainName(domain); err != nil {
		return "", err
	}
	return filepath.ToSlash(filepath.Join(l.normalized().BaseDir, "domains", domain)), nil
}

func (l SharedWafLayout) DomainVhostWafConfPath(domain string) (string, error) {
	dir, err := l.DomainDir(domain)
	if err != nil {
		return "", err
	}
	return filepath.ToSlash(filepath.Join(dir, "vhost-waf.conf")), nil
}

func (l SharedWafLayout) DomainBeforeConfPath(domain string) (string, error) {
	dir, err := l.DomainDir(domain)
	if err != nil {
		return "", err
	}
	return filepath.ToSlash(filepath.Join(dir, "before.conf")), nil
}

func (l SharedWafLayout) DomainAfterConfPath(domain string) (string, error) {
	dir, err := l.DomainDir(domain)
	if err != nil {
		return "", err
	}
	return filepath.ToSlash(filepath.Join(dir, "after.conf")), nil
}

func (l SharedWafLayout) AuditLogPath() string {
	return filepath.ToSlash(filepath.Join(l.normalized().LogDir, "modsec_audit.log"))
}

func (l SharedWafLayout) TmpDir() string {
	return filepath.ToSlash(filepath.Join(l.normalized().VarLibDir, "tmp"))
}

func (l SharedWafLayout) DataDir() string {
	return filepath.ToSlash(filepath.Join(l.normalized().VarLibDir, "data"))
}

// GlobalWafConfig is the canonical, engine-agnostic server-wide WAF configuration.
type GlobalWafConfig struct {
	Mode                      WafMode `json:"mode"`
	ParanoiaLevel             int     `json:"paranoia_level"`
	DetectionParanoiaLevel    int     `json:"detection_paranoia_level"`
	AnomalyInboundThreshold   int     `json:"anomaly_inbound_threshold"`
	AnomalyOutboundThreshold  int     `json:"anomaly_outbound_threshold"`
	RequestBodyLimit          int64   `json:"request_body_limit"`
	RequestBodyNoFilesLimit   int64   `json:"request_body_no_files_limit"`
	ResponseInspectionEnabled bool    `json:"response_inspection_enabled"`
	GlobalDisabledRuleIDs     []int   `json:"global_disabled_rule_ids"`
}

// DefaultGlobalWafConfig returns the locked Phase 0/1 safe defaults.
func DefaultGlobalWafConfig() GlobalWafConfig {
	return GlobalWafConfig{
		Mode:                      DefaultMode,
		ParanoiaLevel:             DefaultParanoiaLevel,
		DetectionParanoiaLevel:    DefaultDetectionParanoiaLevel,
		AnomalyInboundThreshold:   DefaultAnomalyInboundThreshold,
		AnomalyOutboundThreshold:  DefaultAnomalyOutboundThreshold,
		RequestBodyLimit:          DefaultRequestBodyLimit,
		RequestBodyNoFilesLimit:   DefaultRequestBodyNoFilesLimit,
		ResponseInspectionEnabled: false,
		GlobalDisabledRuleIDs:     []int{},
	}
}

// URIExclusion defines a URI-prefix-scoped rule exclusion backed by a unique
// collision-free ModSecurity rule ID in LiteControl's private 1000000-1999999 range.
type URIExclusion struct {
	ID           string `json:"id"`
	ModSecRuleID int    `json:"modsec_rule_id"`
	URIPrefix    string `json:"uri_prefix"`
	RuleID       int    `json:"rule_id"`
	Reason       string `json:"reason,omitempty"`
}

// DomainWafConfig is the canonical, engine-agnostic per-domain WAF configuration.
type DomainWafConfig struct {
	Domain                string         `json:"domain"`
	Mode                  WafMode        `json:"mode"`
	DisabledRuleIDs       []int          `json:"disabled_rule_ids"`
	URIExclusions         []URIExclusion `json:"uri_rule_exclusions"`
	AllowHtaccessOverride bool           `json:"allow_htaccess_override"`
}

// RenderOptions controls non-policy rendering capabilities determined by engine detection.
type RenderOptions struct {
	// UseJSONAuditLog emits `SecAuditLogFormat JSON` ONLY when the detected engine
	// is verified to support JSON audit logging (YAJL compiled in). Defaults to false
	// so `SecAuditLogType Serial` (native format) is used identically on OLS & LSWS.
	UseJSONAuditLog bool
	// CRSVersion overrides the CRS version string in comments/metadata (defaults to PinnedCRSVersion).
	CRSVersion string
}

// EngineCapabilities advertises engine-specific features for capability-driven UI.
type EngineCapabilities struct {
	SupportsHtaccessOverride   bool `json:"supports_htaccess_override"`
	SupportsJSONAuditLog       bool `json:"supports_json_audit_log"`
	SupportsConcurrentAuditLog bool `json:"supports_concurrent_audit_log"`
	SupportsCaptchaAction      bool `json:"supports_captcha_action"`
}

// EngineInfo is returned by `lc-cli waf detect`.
type EngineInfo struct {
	Engine           string             `json:"engine"`
	EngineVersion    string             `json:"engine_version"`
	WafEngine        string             `json:"waf_engine"`
	ModuleInstalled  bool               `json:"module_installed"`
	CRSVersion       string             `json:"crs_version"`
	OSFamily         string             `json:"os_family"`
	SELinuxEnforcing bool               `json:"selinux_enforcing"`
	Capabilities     EngineCapabilities `json:"capabilities"`
}

// AuditRuleMatch describes a single CRS rule triggered within an AuditHit.
type AuditRuleMatch struct {
	ID      int      `json:"id"`
	Message string   `json:"message"`
	Tags    []string `json:"tags"`
}

// AuditHit is the normalized, redacted audit log event returned to Laravel.
type AuditHit struct {
	ID                     string           `json:"id"`
	Timestamp              string           `json:"timestamp"`
	Domain                 string           `json:"domain"`
	ClientIP               string           `json:"client_ip"`
	Method                 string           `json:"method"`
	URI                    string           `json:"uri"`
	HTTPStatus             int              `json:"http_status"`
	Action                 string           `json:"action"`
	AnomalyScore           int              `json:"anomaly_score"`
	Rules                  []AuditRuleMatch `json:"rules"`
	RedactedRequestSummary string           `json:"redacted_request_summary"`
}
