package deploy

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/url"
	"os"
	"strconv"
	"strings"
	"time"
)

const (
	// SupportedFetchSchemaVersion is the only stdin fetch payload schema version supported by this binary.
	SupportedFetchSchemaVersion = 1

	// DefaultStdinReadTimeout bounds stdin reads so an interactive TTY cannot hang lc-cli.
	DefaultStdinReadTimeout = 10 * time.Second

	// MaxStdinPayloadBytes caps the size of the JSON stdin fetch payload.
	MaxStdinPayloadBytes = 1 << 20 // 1 MiB

	// DefaultHookTimeout is the fallback per-hook execution timeout when not configured in the payload or environment.
	DefaultHookTimeout = 300 * time.Second
)

// FetchCredentials holds short-lived execution-time credentials received over stdin.
// String() and GoString() always return "[REDACTED]" so logs and panics never leak tokens.
type FetchCredentials struct {
	AuthHeader    string `json:"auth_header,omitempty"`
	HTTPSUsername string `json:"https_username,omitempty"`
	HTTPSToken    string `json:"https_token,omitempty"`
}

// String implements fmt.Stringer with strict redaction.
func (c FetchCredentials) String() string {
	return "[REDACTED]"
}

// GoString implements fmt.GoStringer with strict redaction.
func (c FetchCredentials) GoString() string {
	return "[REDACTED]"
}

// FetchPayload represents the versioned JSON payload piped from Laravel over stdin
// for provider-mode deployments.
type FetchPayload struct {
	SchemaVersion int              `json:"schema_version"`
	Mode          string           `json:"mode"`
	CommitSHA     string           `json:"commit_sha"`
	Branch        string           `json:"branch,omitempty"`
	TarballURL    string           `json:"tarball_url,omitempty"`
	CloneURL      string           `json:"clone_url,omitempty"`
	Credentials   FetchCredentials `json:"credentials,omitempty"`
}

// String implements fmt.Stringer with credentials redacted.
func (p FetchPayload) String() string {
	return fmt.Sprintf(
		"FetchPayload{SchemaVersion:%d Mode:%q CommitSHA:%q Branch:%q TarballURL:%q CloneURL:%q Credentials:[REDACTED]}",
		p.SchemaVersion,
		p.Mode,
		p.CommitSHA,
		p.Branch,
		p.TarballURL,
		p.CloneURL,
	)
}

// UnmarshalJSON accepts both flat credential keys (auth_header, https_username, https_token)
// and a nested credentials object.
func (p *FetchPayload) UnmarshalJSON(data []byte) error {
	type rawPayload struct {
		SchemaVersion int               `json:"schema_version"`
		Mode          string            `json:"mode"`
		CommitSHA     string            `json:"commit_sha"`
		Branch        string            `json:"branch"`
		TarballURL    string            `json:"tarball_url"`
		CloneURL      string            `json:"clone_url"`
		AuthHeader    string            `json:"auth_header"`
		HTTPSUsername string            `json:"https_username"`
		HTTPSToken    string            `json:"https_token"`
		Credentials   *FetchCredentials `json:"credentials"`
	}

	var raw rawPayload
	if err := json.Unmarshal(data, &raw); err != nil {
		return err
	}

	creds := FetchCredentials{
		AuthHeader:    raw.AuthHeader,
		HTTPSUsername: raw.HTTPSUsername,
		HTTPSToken:    raw.HTTPSToken,
	}
	if raw.Credentials != nil {
		if creds.AuthHeader == "" {
			creds.AuthHeader = raw.Credentials.AuthHeader
		}
		if creds.HTTPSUsername == "" {
			creds.HTTPSUsername = raw.Credentials.HTTPSUsername
		}
		if creds.HTTPSToken == "" {
			creds.HTTPSToken = raw.Credentials.HTTPSToken
		}
	}

	p.SchemaVersion = raw.SchemaVersion
	p.Mode = raw.Mode
	p.CommitSHA = raw.CommitSHA
	p.Branch = raw.Branch
	p.TarballURL = raw.TarballURL
	p.CloneURL = raw.CloneURL
	p.Credentials = creds

	return nil
}

// Validate enforces schema_version == 1 and required mode-specific fields.
func (p FetchPayload) Validate() error {
	if p.SchemaVersion != SupportedFetchSchemaVersion {
		return fmt.Errorf(
			"unsupported fetch payload schema_version %d: this lc-cli binary requires schema_version %d (upgrade lc-cli or panel to match)",
			p.SchemaVersion,
			SupportedFetchSchemaVersion,
		)
	}

	if strings.TrimSpace(p.CommitSHA) == "" {
		return errors.New("fetch payload requires a non-empty commit_sha")
	}

	if p.TarballURL != "" {
		if err := validateProviderFetchURL("tarball_url", p.TarballURL); err != nil {
			return err
		}
	}
	if p.CloneURL != "" {
		if err := validateProviderFetchURL("clone_url", p.CloneURL); err != nil {
			return err
		}
	}
	if p.Branch != "" {
		if err := validateGitRefArg("branch", p.Branch); err != nil {
			return err
		}
	}

	switch p.Mode {
	case "tarball":
		if strings.TrimSpace(p.TarballURL) == "" {
			return errors.New("tarball fetch payload requires tarball_url")
		}
		if strings.TrimSpace(p.Credentials.AuthHeader) == "" {
			return errors.New("tarball fetch payload requires auth_header")
		}
	case "shallow_clone":
		if strings.TrimSpace(p.CloneURL) == "" {
			return errors.New("shallow_clone fetch payload requires clone_url")
		}
		if strings.TrimSpace(p.Branch) == "" {
			return errors.New("shallow_clone fetch payload requires branch")
		}
		if strings.TrimSpace(p.Credentials.HTTPSUsername) == "" || strings.TrimSpace(p.Credentials.HTTPSToken) == "" {
			return errors.New("shallow_clone fetch payload requires https_username and https_token")
		}
	default:
		return fmt.Errorf("unsupported fetch payload mode %q: expected \"tarball\" or \"shallow_clone\"", p.Mode)
	}

	return nil
}

func validateProviderFetchURL(field, raw string) error {
	if strings.HasPrefix(raw, "-") {
		return fmt.Errorf("fetch payload %s must not start with '-'", field)
	}
	for _, r := range raw {
		if r <= 0x20 || r == 0x7f {
			return fmt.Errorf("fetch payload %s must not contain whitespace or control characters", field)
		}
	}

	parsed, err := url.Parse(raw)
	if err != nil {
		return fmt.Errorf("fetch payload %s is not a valid URL: %w", field, err)
	}
	if strings.ToLower(parsed.Scheme) != "https" {
		return fmt.Errorf("fetch payload %s must use https scheme", field)
	}
	if strings.TrimSpace(parsed.Hostname()) == "" {
		return fmt.Errorf("fetch payload %s must include a valid hostname", field)
	}

	return nil
}

func validateGitRefArg(field, raw string) error {
	trimmed := strings.TrimSpace(raw)
	if trimmed == "" {
		return fmt.Errorf("fetch payload %s must not be empty", field)
	}
	if strings.HasPrefix(trimmed, "-") {
		return fmt.Errorf("fetch payload %s must not start with '-'", field)
	}
	for _, r := range raw {
		if r < 0x20 || r == 0x7f {
			return fmt.Errorf("fetch payload %s must not contain control characters", field)
		}
	}

	return nil
}

// ReadFetchPayload reads and validates a versioned FetchPayload from r with a strict timeout.
func ReadFetchPayload(r io.Reader, timeout time.Duration) (FetchPayload, error) {
	if timeout <= 0 {
		timeout = DefaultStdinReadTimeout
	}

	type readResult struct {
		data []byte
		err  error
	}

	ch := make(chan readResult, 1)
	go func() {
		limited := io.LimitReader(r, MaxStdinPayloadBytes+1)
		data, err := io.ReadAll(limited)
		ch <- readResult{data: data, err: err}
	}()

	var raw []byte
	select {
	case res := <-ch:
		if res.err != nil {
			return FetchPayload{}, fmt.Errorf("read stdin fetch payload: %w", res.err)
		}
		if int64(len(res.data)) > MaxStdinPayloadBytes {
			return FetchPayload{}, fmt.Errorf("stdin fetch payload exceeds maximum allowed size of %d bytes", MaxStdinPayloadBytes)
		}
		raw = res.data
	case <-time.After(timeout):
		return FetchPayload{}, fmt.Errorf("timed out after %s waiting for fetch payload on stdin", timeout)
	}

	if len(strings.TrimSpace(string(raw))) == 0 {
		return FetchPayload{}, errors.New("empty fetch payload received on stdin")
	}

	var payload FetchPayload
	if err := json.Unmarshal(raw, &payload); err != nil {
		return FetchPayload{}, fmt.Errorf("parse stdin fetch payload JSON: %w", err)
	}

	if err := payload.Validate(); err != nil {
		return FetchPayload{}, err
	}

	return payload, nil
}

// Payload represents the JSON execution spec written by Laravel (deploy_{release_id}.json).
type Payload struct {
	SiteID             int64             `json:"site_id"`
	DeploymentID       int64             `json:"deployment_id"`
	ReleaseID          string            `json:"release_id"`
	LinuxUser          string            `json:"linux_user"`
	Domain             string            `json:"domain"`
	DomainRoot         string            `json:"domain_root"`
	WebSubpath         string            `json:"web_subpath"`
	PhpBinary          string            `json:"php_binary"`
	ComposerCmd        string            `json:"composer_cmd"`
	InstallScript      *string           `json:"install_script,omitempty"`
	HookTimeoutSeconds int               `json:"hook_timeout_seconds,omitempty"`
	Repo               RepoConfig        `json:"repo"`
	SharedDirs         []string          `json:"shared_dirs"`
	SharedFiles        []string          `json:"shared_files"`
	KeepReleases       int               `json:"keep_releases"`
	HealthCheck        HealthCheckConfig `json:"health_check"`
	Hooks              HooksConfig       `json:"hooks"`
}

// HookTimeout returns the effective per-hook execution timeout for this deployment.
func (p Payload) HookTimeout() time.Duration {
	if p.HookTimeoutSeconds > 0 {
		return time.Duration(p.HookTimeoutSeconds) * time.Second
	}

	if raw := strings.TrimSpace(os.Getenv("LC_DEPLOY_HOOK_TIMEOUT_SECONDS")); raw != "" {
		if secs, err := strconv.Atoi(raw); err == nil && secs > 0 {
			return time.Duration(secs) * time.Second
		}
	}

	return DefaultHookTimeout
}

// RepoConfig describes the repository source and fetch driver.
type RepoConfig struct {
	Driver     string `json:"driver"`
	URL        string `json:"url"`
	Branch     string `json:"branch"`
	SSHKeyPath string `json:"ssh_key_path"`
	TarballURL string `json:"tarball_url"`
	AuthToken  string `json:"auth_token"`
}

// HealthCheckConfig describes post-activation HTTP verification.
type HealthCheckConfig struct {
	Enabled        bool   `json:"enabled"`
	Path           string `json:"path"`
	TimeoutSeconds int    `json:"timeout_seconds"`
	Retries        int    `json:"retries"`
	AutoRollback   bool   `json:"auto_rollback"`
}

// HookSpec represents a custom hook entry in one of the 5 canonical slots.
type HookSpec struct {
	ID     int64  `json:"id"`
	Name   string `json:"name"`
	Script string `json:"script"`
}

// UnmarshalJSON accepts either a structured HookSpec object or a plain script string.
func (h *HookSpec) UnmarshalJSON(data []byte) error {
	trimmed := strings.TrimSpace(string(data))
	if strings.HasPrefix(trimmed, "\"") {
		var script string
		if err := json.Unmarshal(data, &script); err != nil {
			return err
		}
		h.ID = 0
		h.Name = ""
		h.Script = script
		return nil
	}

	type hookSpecAlias HookSpec
	var alias hookSpecAlias
	if err := json.Unmarshal(data, &alias); err != nil {
		return err
	}
	*h = HookSpec(alias)
	return nil
}

// HooksConfig holds ordered custom hooks strictly across the 5 canonical slots.
type HooksConfig struct {
	BeforeClone   []HookSpec `json:"before_clone"`
	AfterClone    []HookSpec `json:"after_clone"`
	AfterInstall  []HookSpec `json:"after_install"`
	AfterActivate []HookSpec `json:"after_activate"`
	AfterPurge    []HookSpec `json:"after_purge"`
}

// CommitMeta holds git commit metadata extracted before .git is removed.
type CommitMeta struct {
	SHA     string
	Message string
	Author  string
}
