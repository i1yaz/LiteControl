package waf

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
)

// ErrEngineAdapterNotImplemented is returned by stub engine adapters (e.g., LSWS Enterprise in Phase 2).
var ErrEngineAdapterNotImplemented = errors.New("waf engine adapter not implemented")

// CommandRunner abstracts OS command execution for deterministic multi-OS unit testing.
type CommandRunner interface {
	Run(ctx context.Context, name string, args ...string) (string, error)
	LookPath(file string) (string, error)
}

// ExecRunner is the production CommandRunner backed by os/exec.
type ExecRunner struct{}

// Run executes a command and returns combined stdout/stderr output.
func (ExecRunner) Run(ctx context.Context, name string, args ...string) (string, error) {
	cmd := exec.CommandContext(ctx, name, args...)
	var buf bytes.Buffer
	cmd.Stdout = &buf
	cmd.Stderr = &buf
	err := cmd.Run()
	if err != nil {
		return buf.String(), fmt.Errorf("%s %s: %w (%s)", name, strings.Join(args, " "), err, strings.TrimSpace(buf.String()))
	}
	return buf.String(), nil
}

// LookPath resolves an executable in PATH.
func (ExecRunner) LookPath(file string) (string, error) {
	return exec.LookPath(file)
}

// BackupEntry records a single file or directory snapshot for atomic rollback.
type BackupEntry struct {
	TargetPath string `json:"target_path"`
	BackupPath string `json:"backup_path"`
	Existed    bool   `json:"existed"`
	IsDir      bool   `json:"is_dir"`
	Mode       uint32 `json:"mode"`
}

// BackupHandle holds the snapshot state required by ReloadOrRollback.
type BackupHandle struct {
	Dir     string        `json:"dir"`
	Entries []BackupEntry `json:"entries"`
}

// AuditQueryFilter filters normalized WAF audit log hits.
type AuditQueryFilter struct {
	Domain   string `json:"domain,omitempty"`
	ClientIP string `json:"client_ip,omitempty"`
	RuleID   int    `json:"rule_id,omitempty"`
	Action   string `json:"action,omitempty"`
	Since    string `json:"since,omitempty"`
	Until    string `json:"until,omitempty"`
	Limit    int    `json:"limit,omitempty"`
	Offset   int    `json:"offset,omitempty"`
}

// WafAdapter isolates all web-server-specific WAF wiring, reload/rollback,
// OS package/SELinux management, and audit log parsing behind a single contract.
type WafAdapter interface {
	Detect() (EngineInfo, error)
	InstallOrVerify(osFamily string) error
	ApplyGlobalConfig(layout SharedWafLayout, cfg GlobalWafConfig) error
	ApplyDomainConfig(domain string, layout SharedWafLayout, cfg DomainWafConfig) error
	RemoveDomainConfig(domain string) error
	ValidateConfig() error
	ReloadOrRollback(backup BackupHandle) error
	QueryAuditHits(filter AuditQueryFilter) ([]AuditHit, error)
}

// AdapterOptions configures engine adapter construction and supports chroot/mock testing.
type AdapterOptions struct {
	RootDir           string
	OlsDir            string
	Layout            SharedWafLayout
	Runner            CommandRunner
	GlobalConfig      *GlobalWafConfig
	HostScopedDomains []DomainWafConfig
}

func (o AdapterOptions) normalized() AdapterOptions {
	out := o
	if strings.TrimSpace(out.OlsDir) == "" {
		out.OlsDir = "/usr/local/lsws"
	}
	out.Layout = out.Layout.normalized()
	if out.Runner == nil {
		out.Runner = ExecRunner{}
	}
	return out
}

func (o AdapterOptions) hostPath(absPath string) string {
	if o.RootDir == "" {
		return absPath
	}
	return filepath.Join(o.RootDir, strings.TrimPrefix(absPath, "/"))
}

// DetectEngineKind identifies whether the host runs OpenLiteSpeed or LiteSpeed Enterprise.
func DetectEngineKind(opts AdapterOptions) string {
	opts = opts.normalized()

	olsBin := opts.hostPath(filepath.Join(opts.OlsDir, "bin", "openlitespeed"))
	if _, err := os.Stat(olsBin); err == nil {
		return "openlitespeed"
	}

	lswsBin := opts.hostPath(filepath.Join(opts.OlsDir, "bin", "litespeed"))
	if _, err := os.Stat(lswsBin); err == nil {
		// Check if openlitespeed symlink or enterprise binary
		if target, err := os.Readlink(lswsBin); err == nil && strings.Contains(strings.ToLower(target), "openlitespeed") {
			return "openlitespeed"
		}
		return "litespeed_enterprise"
	}

	// Default to OpenLiteSpeed when neither binary is present yet (e.g., pre-install).
	return "openlitespeed"
}

// NewAdapter resolves the concrete WafAdapter implementation for the detected web server engine.
func NewAdapter(opts AdapterOptions) WafAdapter {
	opts = opts.normalized()
	switch DetectEngineKind(opts) {
	case "litespeed_enterprise":
		return NewLswsWafAdapter(opts)
	default:
		return NewOlsWafAdapter(opts)
	}
}
