package waf

import (
	"fmt"
	"path/filepath"
	"regexp"
	"strings"
)

var fqdnPattern = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$`)

// ValidateGlobalConfig enforces all server-wide WAF configuration invariants.
func ValidateGlobalConfig(cfg GlobalWafConfig) error {
	if _, ok := cfg.Mode.StrictnessRank(); !ok {
		return fmt.Errorf("invalid global WAF mode %q: expected one of off, detection_only, on", cfg.Mode)
	}

	if cfg.ParanoiaLevel < 1 || cfg.ParanoiaLevel > 4 {
		return fmt.Errorf("invalid paranoia_level %d: must be between 1 and 4", cfg.ParanoiaLevel)
	}

	if err := ValidateDetectionParanoiaLevel(cfg.ParanoiaLevel, cfg.DetectionParanoiaLevel); err != nil {
		return err
	}

	if cfg.AnomalyInboundThreshold < MinAnomalyThreshold || cfg.AnomalyInboundThreshold > MaxAnomalyThreshold {
		return fmt.Errorf("invalid anomaly_inbound_threshold %d: must be between %d and %d", cfg.AnomalyInboundThreshold, MinAnomalyThreshold, MaxAnomalyThreshold)
	}

	if cfg.AnomalyOutboundThreshold < MinAnomalyThreshold || cfg.AnomalyOutboundThreshold > MaxAnomalyThreshold {
		return fmt.Errorf("invalid anomaly_outbound_threshold %d: must be between %d and %d", cfg.AnomalyOutboundThreshold, MinAnomalyThreshold, MaxAnomalyThreshold)
	}

	if cfg.RequestBodyLimit < MinRequestBodyLimit || cfg.RequestBodyLimit > MaxRequestBodyLimit {
		return fmt.Errorf("invalid request_body_limit %d: must be between %d and %d bytes", cfg.RequestBodyLimit, MinRequestBodyLimit, MaxRequestBodyLimit)
	}

	if cfg.RequestBodyNoFilesLimit < MinRequestBodyNoFilesLimit || cfg.RequestBodyNoFilesLimit > MaxRequestBodyNoFilesLimit {
		return fmt.Errorf("invalid request_body_no_files_limit %d: must be between %d and %d bytes", cfg.RequestBodyNoFilesLimit, MinRequestBodyNoFilesLimit, MaxRequestBodyNoFilesLimit)
	}

	if cfg.RequestBodyNoFilesLimit > cfg.RequestBodyLimit {
		return fmt.Errorf("invalid request_body_no_files_limit %d: cannot exceed request_body_limit %d", cfg.RequestBodyNoFilesLimit, cfg.RequestBodyLimit)
	}

	for _, id := range cfg.GlobalDisabledRuleIDs {
		if err := ValidateRuleID(id); err != nil {
			return fmt.Errorf("global_disabled_rule_ids: %w", err)
		}
	}

	return nil
}

// ValidateDetectionParanoiaLevel enforces the CRS 4.x invariant:
// detection_paranoia_level must be 0 (disabled) or >= blocking paranoia_level (1..4).
func ValidateDetectionParanoiaLevel(paranoiaLevel, detectionParanoiaLevel int) error {
	if detectionParanoiaLevel == 0 {
		return nil
	}
	if detectionParanoiaLevel < 1 || detectionParanoiaLevel > 4 {
		return fmt.Errorf("invalid detection_paranoia_level %d: must be 0 or between 1 and 4", detectionParanoiaLevel)
	}
	if detectionParanoiaLevel < paranoiaLevel {
		return fmt.Errorf("invalid detection_paranoia_level %d: must be 0 or >= paranoia_level (%d)", detectionParanoiaLevel, paranoiaLevel)
	}
	return nil
}

// ResolveEffectiveMode computes the effective domain WAF mode and enforces the
// strict server hierarchy: domain mode may never exceed global server mode
// (off < detection_only < on).
func ResolveEffectiveMode(serverMode, domainMode WafMode) (WafMode, error) {
	serverRank, ok := serverMode.StrictnessRank()
	if !ok {
		return "", fmt.Errorf("invalid global server WAF mode %q", serverMode)
	}

	if domainMode == ModeInherit {
		return serverMode, nil
	}

	domainRank, ok := domainMode.StrictnessRank()
	if !ok {
		return "", fmt.Errorf("invalid domain WAF mode %q: expected one of inherit, off, detection_only, on", domainMode)
	}

	if domainRank > serverRank {
		return "", fmt.Errorf("domain WAF mode %q cannot exceed global server mode %q", domainMode, serverMode)
	}

	return domainMode, nil
}

// ValidateDomainConfig enforces all per-domain WAF invariants, hierarchy caps,
// rule ID guardrails, collision-free exclusion IDs, and strict input sanitization.
func ValidateDomainConfig(globalCfg GlobalWafConfig, cfg DomainWafConfig) error {
	if err := ValidateDomainName(cfg.Domain); err != nil {
		return err
	}

	if _, err := ResolveEffectiveMode(globalCfg.Mode, cfg.Mode); err != nil {
		return err
	}

	for _, id := range cfg.DisabledRuleIDs {
		if err := ValidateRuleID(id); err != nil {
			return fmt.Errorf("disabled_rule_ids: %w", err)
		}
	}

	seenModSecIDs := make(map[int]struct{}, len(cfg.URIExclusions))
	for i, ex := range cfg.URIExclusions {
		if err := ValidateModSecExclusionID(ex.ModSecRuleID); err != nil {
			return fmt.Errorf("uri_rule_exclusions[%d]: %w", i, err)
		}
		if _, dup := seenModSecIDs[ex.ModSecRuleID]; dup {
			return fmt.Errorf("uri_rule_exclusions[%d]: duplicate modsec_rule_id %d", i, ex.ModSecRuleID)
		}
		seenModSecIDs[ex.ModSecRuleID] = struct{}{}

		if err := ValidateURIPrefix(ex.URIPrefix); err != nil {
			return fmt.Errorf("uri_rule_exclusions[%d]: %w", i, err)
		}

		if err := ValidateRuleID(ex.RuleID); err != nil {
			return fmt.Errorf("uri_rule_exclusions[%d]: %w", i, err)
		}

		if err := ValidateReason(ex.Reason); err != nil {
			return fmt.Errorf("uri_rule_exclusions[%d]: %w", i, err)
		}
	}

	return nil
}

// ValidateDomainName enforces strict lowercase FQDN syntax and blocks path traversal.
func ValidateDomainName(domain string) error {
	if domain == "" {
		return fmt.Errorf("invalid domain: must not be empty")
	}
	if len(domain) > 253 {
		return fmt.Errorf("invalid domain %q: exceeds 253 characters", domain)
	}
	if domain != strings.ToLower(domain) {
		return fmt.Errorf("invalid domain %q: must be lowercase", domain)
	}
	if strings.Contains(domain, "..") || strings.ContainsAny(domain, `/\ `+"\t\r\n\"'`;") {
		return fmt.Errorf("invalid domain %q: contains forbidden characters or path traversal", domain)
	}
	if !fqdnPattern.MatchString(domain) {
		return fmt.Errorf("invalid domain %q: must be a valid FQDN", domain)
	}
	return nil
}

// ValidateRuleID enforces positive CRS/ModSecurity rule IDs in 100000..999999
// and blocks exclusion of protected CRS setup/init (900000..901999) and core
// anomaly evaluation rules (949110, 959100, 980130, 980140).
func ValidateRuleID(id int) error {
	if id < MinRuleID || id > MaxRuleID {
		return fmt.Errorf("invalid rule_id %d: must be between %d and %d", id, MinRuleID, MaxRuleID)
	}
	if id >= ProtectedSetupRuleMin && id <= ProtectedSetupRuleMax {
		return fmt.Errorf("protected rule_id %d: OWASP CRS setup and initialization rules (%d-%d) cannot be excluded", id, ProtectedSetupRuleMin, ProtectedSetupRuleMax)
	}
	if reason, protected := ProtectedCoreRuleIDs[id]; protected {
		return fmt.Errorf("protected rule_id %d: %s cannot be excluded", id, reason)
	}
	return nil
}

// ValidateModSecExclusionID enforces LiteControl's private non-colliding
// ModSecurity rule ID range (1000000..1999999) for generated URI exclusions.
func ValidateModSecExclusionID(id int) error {
	if id < MinURIExclusionModSecID || id > MaxURIExclusionModSecID {
		return fmt.Errorf("invalid modsec_rule_id %d: must be in LiteControl private range %d-%d", id, MinURIExclusionModSecID, MaxURIExclusionModSecID)
	}
	return nil
}

// ValidateURIPrefix strictly allowlists URI prefixes for @beginsWith exclusions,
// rejecting injection vectors (quotes, backticks, backslashes, CRLF, semicolons,
// whitespace, control characters, and path traversal).
func ValidateURIPrefix(prefix string) error {
	if prefix == "" {
		return fmt.Errorf("invalid uri_prefix: must not be empty")
	}
	if !strings.HasPrefix(prefix, "/") {
		return fmt.Errorf("invalid uri_prefix %q: must start with '/'", prefix)
	}
	if len(prefix) > MaxURIPrefixLength {
		return fmt.Errorf("invalid uri_prefix: exceeds max length of %d characters", MaxURIPrefixLength)
	}
	if strings.Contains(prefix, "..") {
		return fmt.Errorf("invalid uri_prefix %q: path traversal ('..') is not allowed", prefix)
	}

	for i := 0; i < len(prefix); i++ {
		b := prefix[i]
		if b <= 0x20 || b >= 0x7f {
			return fmt.Errorf("invalid uri_prefix %q: contains whitespace or non-ASCII/control character", prefix)
		}
		switch b {
		case '"', '\'', '`', '\\', ';':
			return fmt.Errorf("invalid uri_prefix %q: contains forbidden character %q", prefix, b)
		}
	}

	return nil
}

// ValidateReason prevents control-character/newline injection in optional notes.
func ValidateReason(reason string) error {
	if len(reason) > MaxReasonLength {
		return fmt.Errorf("invalid reason: exceeds max length of %d characters", MaxReasonLength)
	}
	for i := 0; i < len(reason); i++ {
		b := reason[i]
		if b < 0x20 || b == 0x7f {
			return fmt.Errorf("invalid reason: contains control character or newline")
		}
	}
	return nil
}

// AssertWritablePath enforces Task 1.1 CRS upstream isolation: panel and CLI
// config writers must never mutate any file inside crs/upstream/.
func AssertWritablePath(layout SharedWafLayout, targetPath string) error {
	upstream := filepath.Clean(layout.CRSUpstreamDir())
	target := filepath.Clean(targetPath)
	if target == upstream || strings.HasPrefix(target, upstream+string(filepath.Separator)) || strings.HasPrefix(filepath.ToSlash(target), filepath.ToSlash(upstream)+"/") {
		return fmt.Errorf("refusing to write to read-only OWASP CRS upstream path %q", targetPath)
	}
	return nil
}
