package cmd

import (
	"encoding/json"
	"flag"
	"fmt"
	"io"
	"os"
	"strings"

	"github.com/litecontrol/lc-cli/internal/waf"
)

type wafApplyGlobalPayload struct {
	Global  *waf.GlobalWafConfig  `json:"global,omitempty"`
	Domains []waf.DomainWafConfig `json:"domains,omitempty"`
}

type wafApplyDomainPayload struct {
	Global  *waf.GlobalWafConfig  `json:"global,omitempty"`
	Domain  *waf.DomainWafConfig  `json:"domain,omitempty"`
	Domains []waf.DomainWafConfig `json:"domains,omitempty"`
}

// ExecuteWaf handles `lc-cli waf <subcommand> [flags]` with structured JSON envelope output.
func ExecuteWaf(args []string, stdout io.Writer) error {
	if stdout == nil {
		stdout = os.Stdout
	}
	if len(args) == 0 {
		printWafUsage()
		err := fmt.Errorf("missing waf subcommand")
		_ = writeJSONEnvelope(stdout, "error", err.Error(), nil)
		return err
	}

	switch args[0] {
	case "detect":
		return runWafDetect(args[1:], stdout)
	case "install-verify":
		return runWafInstallVerify(args[1:], stdout)
	case "apply-global":
		return runWafApplyGlobal(args[1:], stdout)
	case "apply-domain":
		return runWafApplyDomain(args[1:], stdout)
	case "remove-domain":
		return runWafRemoveDomain(args[1:], stdout)
	case "validate":
		return runWafValidate(args[1:], stdout)
	case "logs":
		return runWafLogs(args[1:], stdout)
	case "-h", "--help", "help":
		printWafUsage()
		return nil
	default:
		printWafUsage()
		err := fmt.Errorf("unknown waf subcommand: %s", args[0])
		_ = writeJSONEnvelope(stdout, "error", err.Error(), nil)
		return err
	}
}

func runWafDetect(args []string, stdout io.Writer) error {
	fs := flag.NewFlagSet("waf detect", flag.ContinueOnError)
	if err := fs.Parse(args); err != nil {
		if err == flag.ErrHelp {
			return nil
		}
		return err
	}

	adapter := waf.NewAdapter(waf.AdapterOptions{})
	info, err := adapter.Detect()
	if err != nil {
		_ = writeJSONEnvelope(stdout, "error", err.Error(), nil)
		return err
	}

	return writeJSONEnvelope(stdout, "success", "WAF engine detected.", info)
}

func runWafInstallVerify(args []string, stdout io.Writer) error {
	fs := flag.NewFlagSet("waf install-verify", flag.ContinueOnError)
	osFamily := fs.String("os-family", "", "Optional OS family override (debian|rhel)")
	if err := fs.Parse(args); err != nil {
		if err == flag.ErrHelp {
			return nil
		}
		return err
	}

	adapter := waf.NewAdapter(waf.AdapterOptions{})
	if err := adapter.InstallOrVerify(*osFamily); err != nil {
		_ = writeJSONEnvelope(stdout, "error", err.Error(), nil)
		return err
	}

	info, _ := adapter.Detect()
	return writeJSONEnvelope(stdout, "success", "WAF module and directories verified.", info)
}

func runWafApplyGlobal(args []string, stdout io.Writer) error {
	fs := flag.NewFlagSet("waf apply-global", flag.ContinueOnError)
	payloadJSON := fs.String("payload", "", "JSON payload for global WAF configuration (required)")
	if err := fs.Parse(args); err != nil {
		if err == flag.ErrHelp {
			return nil
		}
		return err
	}

	if strings.TrimSpace(*payloadJSON) == "" {
		err := fmt.Errorf("--payload is required")
		_ = writeJSONEnvelope(stdout, "error", err.Error(), nil)
		return err
	}

	var wrapped wafApplyGlobalPayload
	if err := json.Unmarshal([]byte(*payloadJSON), &wrapped); err != nil {
		wrapErr := fmt.Errorf("invalid --payload JSON: %w", err)
		_ = writeJSONEnvelope(stdout, "error", wrapErr.Error(), nil)
		return wrapErr
	}

	var globalCfg waf.GlobalWafConfig
	if wrapped.Global != nil {
		globalCfg = *wrapped.Global
	} else {
		if err := json.Unmarshal([]byte(*payloadJSON), &globalCfg); err != nil {
			wrapErr := fmt.Errorf("invalid global WAF config JSON: %w", err)
			_ = writeJSONEnvelope(stdout, "error", wrapErr.Error(), nil)
			return wrapErr
		}
	}

	layout := waf.DefaultSharedWafLayout()
	adapter := waf.NewAdapter(waf.AdapterOptions{
		Layout:            layout,
		GlobalConfig:      &globalCfg,
		HostScopedDomains: wrapped.Domains,
	})

	if err := adapter.ApplyGlobalConfig(layout, globalCfg); err != nil {
		_ = writeJSONEnvelope(stdout, "error", err.Error(), nil)
		return err
	}

	return writeJSONEnvelope(stdout, "success", "Global WAF configuration validated and applied.", map[string]any{
		"mode":           globalCfg.Mode,
		"paranoia_level": globalCfg.ParanoiaLevel,
		"validated":      true,
	})
}

func runWafApplyDomain(args []string, stdout io.Writer) error {
	fs := flag.NewFlagSet("waf apply-domain", flag.ContinueOnError)
	payloadJSON := fs.String("payload", "", "JSON payload for per-domain WAF configuration (required)")
	if err := fs.Parse(args); err != nil {
		if err == flag.ErrHelp {
			return nil
		}
		return err
	}

	if strings.TrimSpace(*payloadJSON) == "" {
		err := fmt.Errorf("--payload is required")
		_ = writeJSONEnvelope(stdout, "error", err.Error(), nil)
		return err
	}

	var wrapped wafApplyDomainPayload
	if err := json.Unmarshal([]byte(*payloadJSON), &wrapped); err != nil {
		wrapErr := fmt.Errorf("invalid --payload JSON: %w", err)
		_ = writeJSONEnvelope(stdout, "error", wrapErr.Error(), nil)
		return wrapErr
	}

	var domainCfg waf.DomainWafConfig
	if wrapped.Domain != nil {
		domainCfg = *wrapped.Domain
	} else {
		if err := json.Unmarshal([]byte(*payloadJSON), &domainCfg); err != nil {
			wrapErr := fmt.Errorf("invalid domain WAF config JSON: %w", err)
			_ = writeJSONEnvelope(stdout, "error", wrapErr.Error(), nil)
			return wrapErr
		}
	}

	layout := waf.DefaultSharedWafLayout()
	adapter := waf.NewAdapter(waf.AdapterOptions{
		Layout:            layout,
		GlobalConfig:      wrapped.Global,
		HostScopedDomains: wrapped.Domains,
	})

	if err := adapter.ApplyDomainConfig(domainCfg.Domain, layout, domainCfg); err != nil {
		_ = writeJSONEnvelope(stdout, "error", err.Error(), nil)
		return err
	}

	return writeJSONEnvelope(stdout, "success", "Domain WAF configuration validated and applied.", map[string]any{
		"domain":    domainCfg.Domain,
		"mode":      domainCfg.Mode,
		"validated": true,
	})
}

func runWafRemoveDomain(args []string, stdout io.Writer) error {
	fs := flag.NewFlagSet("waf remove-domain", flag.ContinueOnError)
	domain := fs.String("domain", "", "Domain FQDN to remove WAF configuration from (required)")
	if err := fs.Parse(args); err != nil {
		if err == flag.ErrHelp {
			return nil
		}
		return err
	}

	if strings.TrimSpace(*domain) == "" {
		err := fmt.Errorf("--domain is required")
		_ = writeJSONEnvelope(stdout, "error", err.Error(), nil)
		return err
	}

	adapter := waf.NewAdapter(waf.AdapterOptions{})
	if err := adapter.RemoveDomainConfig(*domain); err != nil {
		_ = writeJSONEnvelope(stdout, "error", err.Error(), nil)
		return err
	}

	return writeJSONEnvelope(stdout, "success", "Domain WAF configuration removed.", map[string]any{
		"domain": *domain,
	})
}

func runWafValidate(args []string, stdout io.Writer) error {
	fs := flag.NewFlagSet("waf validate", flag.ContinueOnError)
	if err := fs.Parse(args); err != nil {
		if err == flag.ErrHelp {
			return nil
		}
		return err
	}

	adapter := waf.NewAdapter(waf.AdapterOptions{})
	if err := adapter.ValidateConfig(); err != nil {
		_ = writeJSONEnvelope(stdout, "error", err.Error(), nil)
		return err
	}

	return writeJSONEnvelope(stdout, "success", "WAF and web server configuration is valid.", map[string]any{
		"validated": true,
	})
}

func runWafLogs(args []string, stdout io.Writer) error {
	fs := flag.NewFlagSet("waf logs", flag.ContinueOnError)
	domain := fs.String("domain", "", "Filter by domain")
	clientIP := fs.String("client-ip", "", "Filter by client IP")
	ruleID := fs.Int("rule-id", 0, "Filter by matched CRS rule ID")
	action := fs.String("action", "", "Filter by action (blocked|detected)")
	since := fs.String("since", "", "Filter hits on or after RFC3339 timestamp")
	until := fs.String("until", "", "Filter hits on or before RFC3339 timestamp")
	limit := fs.Int("limit", 50, "Maximum hits to return")
	offset := fs.Int("offset", 0, "Pagination offset")

	if err := fs.Parse(args); err != nil {
		if err == flag.ErrHelp {
			return nil
		}
		return err
	}

	adapter := waf.NewAdapter(waf.AdapterOptions{})
	hits, err := adapter.QueryAuditHits(waf.AuditQueryFilter{
		Domain:   *domain,
		ClientIP: *clientIP,
		RuleID:   *ruleID,
		Action:   *action,
		Since:    *since,
		Until:    *until,
		Limit:    *limit,
		Offset:   *offset,
	})
	if err != nil {
		_ = writeJSONEnvelope(stdout, "error", err.Error(), nil)
		return err
	}

	return writeJSONEnvelope(stdout, "success", "WAF audit hits retrieved.", map[string]any{
		"hits":  hits,
		"count": len(hits),
	})
}

func printWafUsage() {
	fmt.Fprintln(os.Stderr, "Usage: lc-cli [--json] waf <subcommand> [flags]")
	fmt.Fprintln(os.Stderr, "")
	fmt.Fprintln(os.Stderr, "Subcommands:")
	fmt.Fprintln(os.Stderr, "  detect           Detect web server engine, ModSecurity module, CRS version, and capabilities")
	fmt.Fprintln(os.Stderr, "  install-verify   Verify or install ols-modsecurity, managed directories, logrotate, and SELinux contexts")
	fmt.Fprintln(os.Stderr, "  apply-global     Render and atomically apply global WAF configuration with auto-rollback")
	fmt.Fprintln(os.Stderr, "  apply-domain     Render and atomically apply per-domain WAF configuration with auto-rollback")
	fmt.Fprintln(os.Stderr, "  remove-domain    Remove per-domain WAF wiring and configuration with auto-rollback")
	fmt.Fprintln(os.Stderr, "  validate         Validate web server and WAF configuration")
	fmt.Fprintln(os.Stderr, "  logs             Query redacted, normalized WAF audit hits")
}
