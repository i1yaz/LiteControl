package waf

import (
	"fmt"
	"regexp"
	"sort"
	"strings"
)

// RenderBaseModSecurityConf generates `/etc/litecontrol/waf/base/modsecurity.conf`.
// Pure, deterministic, engine-agnostic ModSecurity directives only.
func RenderBaseModSecurityConf(layout SharedWafLayout, cfg GlobalWafConfig, opts RenderOptions) (string, error) {
	if err := ValidateGlobalConfig(cfg); err != nil {
		return "", err
	}

	engineVal, err := cfg.Mode.SecRuleEngineValue()
	if err != nil {
		return "", err
	}

	respAccess := "Off"
	if cfg.ResponseInspectionEnabled {
		respAccess = "On"
	}

	var b strings.Builder
	b.WriteString("# Managed by LiteControl WAF — DO NOT EDIT MANUALLY\n")
	b.WriteString("# Engine-agnostic base ModSecurity configuration\n\n")

	fmt.Fprintf(&b, "SecRuleEngine %s\n\n", engineVal)

	b.WriteString("# Request body handling\n")
	b.WriteString("SecRequestBodyAccess On\n")
	fmt.Fprintf(&b, "SecRequestBodyLimit %d\n", cfg.RequestBodyLimit)
	fmt.Fprintf(&b, "SecRequestBodyNoFilesLimit %d\n", cfg.RequestBodyNoFilesLimit)
	b.WriteString("SecRequestBodyLimitAction Reject\n\n")

	b.WriteString("# Response body handling (Off by default for RFDoS protection)\n")
	fmt.Fprintf(&b, "SecResponseBodyAccess %s\n", respAccess)
	if cfg.ResponseInspectionEnabled {
		b.WriteString("SecResponseBodyMimeType text/plain text/html text/xml application/json\n")
		b.WriteString("SecResponseBodyLimit 524288\n")
		b.WriteString("SecResponseBodyLimitAction ProcessPartial\n")
	}
	b.WriteString("\n")

	b.WriteString("# Audit logging\n")
	b.WriteString("SecAuditEngine RelevantOnly\n")
	b.WriteString("SecAuditLogRelevantStatus \"^(?:5|4(?!04))\"\n")
	b.WriteString("SecAuditLogParts ABIJDEFHZ\n")
	b.WriteString("SecAuditLogType Serial\n")
	if opts.UseJSONAuditLog {
		b.WriteString("SecAuditLogFormat JSON\n")
	}
	fmt.Fprintf(&b, "SecAuditLog %s\n\n", layout.AuditLogPath())

	b.WriteString("# Runtime directories\n")
	fmt.Fprintf(&b, "SecTmpDir %s\n", layout.TmpDir())
	fmt.Fprintf(&b, "SecDataDir %s\n", layout.DataDir())

	return b.String(), nil
}

// RenderCrsSetupConf generates `/etc/litecontrol/waf/crs/crs-setup.conf` for OWASP CRS 4.x.
// Pure, deterministic, engine-agnostic ModSecurity directives only.
func RenderCrsSetupConf(cfg GlobalWafConfig, opts RenderOptions) (string, error) {
	if err := ValidateGlobalConfig(cfg); err != nil {
		return "", err
	}

	crsVer := strings.TrimSpace(opts.CRSVersion)
	if crsVer == "" {
		crsVer = PinnedCRSVersion
	}

	var b strings.Builder
	b.WriteString("# Managed by LiteControl WAF — DO NOT EDIT MANUALLY\n")
	fmt.Fprintf(&b, "# OWASP Core Rule Set %s setup configuration\n\n", crsVer)

	b.WriteString("# Default blocking actions for anomaly-scoring mode\n")
	b.WriteString("SecDefaultAction \"phase:1,log,auditlog,pass\"\n")
	b.WriteString("SecDefaultAction \"phase:2,log,auditlog,pass\"\n\n")

	b.WriteString("# Paranoia Level (1..4)\n")
	fmt.Fprintf(&b, "SecAction \\\n    \"id:900000,\\\n    phase:1,\\\n    pass,\\\n    t:none,\\\n    nolog,\\\n    tag:'OWASP_CRS',\\\n    ver:'OWASP_CRS/%s',\\\n    setvar:tx.blocking_paranoia_level=%d\"\n\n", crsVer, cfg.ParanoiaLevel)

	if cfg.DetectionParanoiaLevel > 0 {
		b.WriteString("# Detection Paranoia Level (logs matches up to this PL without blocking above blocking_paranoia_level)\n")
		fmt.Fprintf(&b, "SecAction \\\n    \"id:900001,\\\n    phase:1,\\\n    pass,\\\n    t:none,\\\n    nolog,\\\n    tag:'OWASP_CRS',\\\n    ver:'OWASP_CRS/%s',\\\n    setvar:tx.detection_paranoia_level=%d\"\n\n", crsVer, cfg.DetectionParanoiaLevel)
	}

	b.WriteString("# Anomaly Scoring Thresholds\n")
	fmt.Fprintf(&b, "SecAction \\\n    \"id:900110,\\\n    phase:1,\\\n    pass,\\\n    t:none,\\\n    nolog,\\\n    tag:'OWASP_CRS',\\\n    ver:'OWASP_CRS/%s',\\\n    setvar:tx.inbound_anomaly_score_threshold=%d,\\\n    setvar:tx.outbound_anomaly_score_threshold=%d\"\n\n", crsVer, cfg.AnomalyInboundThreshold, cfg.AnomalyOutboundThreshold)

	b.WriteString("# Note (CRS 900210 / Laravel _method at PL2+):\n")
	b.WriteString("# At Paranoia Level 2+, CRS rule 920620 / 900210 may inspect method-override\n")
	b.WriteString("# parameters such as Laravel's hidden _method form field. Keep PL1 as default\n")
	b.WriteString("# or configure tx.allow_method_override_parameter=1 via targeted exclusions if needed.\n\n")

	if !cfg.ResponseInspectionEnabled {
		b.WriteString("# Outbound Response Analysis Opt-Out (CRS 4.9+ RFDoS protection)\n")
		fmt.Fprintf(&b, "SecAction \\\n    \"id:900500,\\\n    phase:1,\\\n    pass,\\\n    t:none,\\\n    nolog,\\\n    tag:'OWASP_CRS',\\\n    ver:'OWASP_CRS/%s',\\\n    setvar:tx.crs_skip_response_analysis=1\"\n\n", crsVer)
	}

	b.WriteString("# CRS Setup Version Marker (required by REQUEST-901-INITIALIZATION)\n")
	fmt.Fprintf(&b, "SecAction \\\n    \"id:900990,\\\n    phase:1,\\\n    pass,\\\n    t:none,\\\n    nolog,\\\n    tag:'OWASP_CRS',\\\n    ver:'OWASP_CRS/%s',\\\n    setvar:tx.crs_setup_version=%d\"\n", crsVer, PinnedCRSSetupVersion)

	return b.String(), nil
}

// RenderGlobalBeforeConf generates `/etc/litecontrol/waf/exclusions/global-before.conf`
// (REQUEST-900 pre-CRS slot).
//
// Evaluation-Order Note (OpenLiteSpeed vs. LSWS):
// OpenLiteSpeed evaluates server-level `httpd_config.conf` rules before vhost-level
// `module mod_security` blocks. When `hostScopedDomains` is provided, this renderer
// emits host-conditioned chained phase:1 `ctl:ruleRemoveById` rules here (loaded
// before CRS) so phase:1 CRS rules such as 911xxx/920xxx are reliably excluded
// per-domain + per-URI before server-level CRS evaluates them.
func RenderGlobalBeforeConf(cfg GlobalWafConfig, hostScopedDomains []DomainWafConfig) (string, error) {
	if err := ValidateGlobalConfig(cfg); err != nil {
		return "", err
	}

	type scopedEntry struct {
		domain string
		ex     URIExclusion
	}

	var entries []scopedEntry
	seenModSecIDs := make(map[int]string)

	for _, dom := range hostScopedDomains {
		if err := ValidateDomainConfig(cfg, dom); err != nil {
			return "", fmt.Errorf("domain %q: %w", dom.Domain, err)
		}
		for _, ex := range dom.URIExclusions {
			if prevDom, dup := seenModSecIDs[ex.ModSecRuleID]; dup {
				return "", fmt.Errorf("duplicate global modsec_rule_id %d across domains %q and %q", ex.ModSecRuleID, prevDom, dom.Domain)
			}
			seenModSecIDs[ex.ModSecRuleID] = dom.Domain
			entries = append(entries, scopedEntry{domain: dom.Domain, ex: ex})
		}
	}

	sort.Slice(entries, func(i, j int) bool {
		if entries[i].domain != entries[j].domain {
			return entries[i].domain < entries[j].domain
		}
		if entries[i].ex.ModSecRuleID != entries[j].ex.ModSecRuleID {
			return entries[i].ex.ModSecRuleID < entries[j].ex.ModSecRuleID
		}
		if entries[i].ex.URIPrefix != entries[j].ex.URIPrefix {
			return entries[i].ex.URIPrefix < entries[j].ex.URIPrefix
		}
		return entries[i].ex.RuleID < entries[j].ex.RuleID
	})

	var b strings.Builder
	b.WriteString("# Managed by LiteControl WAF — DO NOT EDIT MANUALLY\n")
	b.WriteString("# Global pre-CRS runtime exclusions (REQUEST-900 slot)\n")
	b.WriteString("# Loaded before OWASP CRS rules so phase:1 ctl:ruleRemoveById applies to 911xxx/920xxx.\n")

	if len(entries) == 0 {
		return b.String(), nil
	}

	b.WriteString("\n")
	for _, entry := range entries {
		escapedHost := regexp.QuoteMeta(entry.domain)
		fmt.Fprintf(&b, "SecRule REQUEST_HEADERS:Host \"@rx ^(?i:%s)(?::[0-9]+)?$\" \\\n", escapedHost)
		fmt.Fprintf(&b, "    \"id:%d,phase:1,pass,nolog,chain\"\n", entry.ex.ModSecRuleID)
		fmt.Fprintf(&b, "    SecRule REQUEST_URI \"@beginsWith %s\" \"ctl:ruleRemoveById=%d\"\n", entry.ex.URIPrefix, entry.ex.RuleID)
	}

	return b.String(), nil
}

// RenderGlobalAfterConf generates `/etc/litecontrol/waf/exclusions/global-after.conf`
// (REQUEST-999 post-CRS slot) containing sorted, deduplicated static rule removals.
func RenderGlobalAfterConf(cfg GlobalWafConfig) (string, error) {
	if err := ValidateGlobalConfig(cfg); err != nil {
		return "", err
	}

	ids := uniqueSortedInts(cfg.GlobalDisabledRuleIDs)

	var b strings.Builder
	b.WriteString("# Managed by LiteControl WAF — DO NOT EDIT MANUALLY\n")
	b.WriteString("# Global post-CRS static exclusions (REQUEST-999 slot)\n")

	if len(ids) == 0 {
		return b.String(), nil
	}

	b.WriteString("\n")
	for _, id := range ids {
		fmt.Fprintf(&b, "SecRuleRemoveById %d\n", id)
	}

	return b.String(), nil
}

// RenderDomainVhostWafConf generates `/etc/litecontrol/waf/domains/<domain>/vhost-waf.conf`.
func RenderDomainVhostWafConf(layout SharedWafLayout, globalCfg GlobalWafConfig, domainCfg DomainWafConfig) (string, error) {
	if err := ValidateGlobalConfig(globalCfg); err != nil {
		return "", err
	}
	if err := ValidateDomainConfig(globalCfg, domainCfg); err != nil {
		return "", err
	}

	effectiveMode, err := ResolveEffectiveMode(globalCfg.Mode, domainCfg.Mode)
	if err != nil {
		return "", err
	}
	engineVal, err := effectiveMode.SecRuleEngineValue()
	if err != nil {
		return "", err
	}

	beforePath, err := layout.DomainBeforeConfPath(domainCfg.Domain)
	if err != nil {
		return "", err
	}
	afterPath, err := layout.DomainAfterConfPath(domainCfg.Domain)
	if err != nil {
		return "", err
	}

	var b strings.Builder
	b.WriteString("# Managed by LiteControl WAF — DO NOT EDIT MANUALLY\n")
	fmt.Fprintf(&b, "# Domain WAF entry point for %s (configured=%s, effective=%s)\n\n", domainCfg.Domain, domainCfg.Mode, effectiveMode)
	fmt.Fprintf(&b, "SecRuleEngine %s\n", engineVal)
	fmt.Fprintf(&b, "Include %s\n", beforePath)
	fmt.Fprintf(&b, "Include %s\n", afterPath)

	return b.String(), nil
}

// RenderDomainBeforeConf generates `/etc/litecontrol/waf/domains/<domain>/before.conf`
// containing deterministic URI-scoped `ctl:ruleRemoveById` rules.
func RenderDomainBeforeConf(globalCfg GlobalWafConfig, domainCfg DomainWafConfig) (string, error) {
	if err := ValidateGlobalConfig(globalCfg); err != nil {
		return "", err
	}
	if err := ValidateDomainConfig(globalCfg, domainCfg); err != nil {
		return "", err
	}

	exclusions := make([]URIExclusion, len(domainCfg.URIExclusions))
	copy(exclusions, domainCfg.URIExclusions)
	sort.Slice(exclusions, func(i, j int) bool {
		if exclusions[i].ModSecRuleID != exclusions[j].ModSecRuleID {
			return exclusions[i].ModSecRuleID < exclusions[j].ModSecRuleID
		}
		if exclusions[i].URIPrefix != exclusions[j].URIPrefix {
			return exclusions[i].URIPrefix < exclusions[j].URIPrefix
		}
		return exclusions[i].RuleID < exclusions[j].RuleID
	})

	var b strings.Builder
	b.WriteString("# Managed by LiteControl WAF — DO NOT EDIT MANUALLY\n")
	fmt.Fprintf(&b, "# Domain URI-scoped runtime exclusions for %s\n", domainCfg.Domain)

	if len(exclusions) == 0 {
		return b.String(), nil
	}

	b.WriteString("\n")
	for _, ex := range exclusions {
		fmt.Fprintf(&b, "SecRule REQUEST_URI \"@beginsWith %s\" \"id:%d,phase:1,pass,nolog,ctl:ruleRemoveById=%d\"\n",
			ex.URIPrefix, ex.ModSecRuleID, ex.RuleID)
	}

	return b.String(), nil
}

// RenderDomainAfterConf generates `/etc/litecontrol/waf/domains/<domain>/after.conf`
// containing deterministic domain-wide `SecRuleRemoveById` directives.
func RenderDomainAfterConf(globalCfg GlobalWafConfig, domainCfg DomainWafConfig) (string, error) {
	if err := ValidateGlobalConfig(globalCfg); err != nil {
		return "", err
	}
	if err := ValidateDomainConfig(globalCfg, domainCfg); err != nil {
		return "", err
	}

	ids := uniqueSortedInts(domainCfg.DisabledRuleIDs)

	var b strings.Builder
	b.WriteString("# Managed by LiteControl WAF — DO NOT EDIT MANUALLY\n")
	fmt.Fprintf(&b, "# Domain-wide static exclusions for %s\n", domainCfg.Domain)

	if len(ids) == 0 {
		return b.String(), nil
	}

	b.WriteString("\n")
	for _, id := range ids {
		fmt.Fprintf(&b, "SecRuleRemoveById %d\n", id)
	}

	return b.String(), nil
}

func uniqueSortedInts(in []int) []int {
	if len(in) == 0 {
		return nil
	}
	cp := make([]int, len(in))
	copy(cp, in)
	sort.Ints(cp)
	out := cp[:0]
	for _, v := range cp {
		if len(out) == 0 || out[len(out)-1] != v {
			out = append(out, v)
		}
	}
	return out
}
