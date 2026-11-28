package waf

import (
	"bufio"
	"context"
	"encoding/xml"
	"fmt"
	"io"
	"os"
	"os/user"
	"path/filepath"
	"runtime"
	"strconv"
	"strings"
)

const (
	OSFamilyDebian = "debian"
	OSFamilyRHEL   = "rhel"
)

// OSInfo describes the detected Linux distribution family.
type OSInfo struct {
	ID         string
	VersionID  string
	Family     string
	PrettyName string
}

// DetectOSFamily reads /etc/os-release (rooted at rootDir) and returns OSInfo.
func DetectOSFamily(rootDir string) (OSInfo, error) {
	path := filepath.Join(rootDir, "etc", "os-release")
	if rootDir == "" {
		path = "/etc/os-release"
	}
	data, err := os.ReadFile(path)
	if err != nil {
		return OSInfo{}, fmt.Errorf("read /etc/os-release: %w", err)
	}
	return ParseOSRelease(string(data))
}

// ParseOSRelease parses /etc/os-release into OSFamilyDebian or OSFamilyRHEL.
func ParseOSRelease(content string) (OSInfo, error) {
	fields := make(map[string]string)
	for _, line := range strings.Split(content, "\n") {
		line = strings.TrimSpace(line)
		if line == "" || strings.HasPrefix(line, "#") {
			continue
		}
		k, v, ok := strings.Cut(line, "=")
		if !ok {
			continue
		}
		fields[k] = strings.Trim(v, `"'`)
	}

	id := strings.ToLower(fields["ID"])
	idLike := strings.ToLower(fields["ID_LIKE"])
	info := OSInfo{
		ID:         id,
		VersionID:  fields["VERSION_ID"],
		PrettyName: fields["PRETTY_NAME"],
	}

	switch {
	case id == "ubuntu" || id == "debian" || strings.Contains(idLike, "debian") || strings.Contains(idLike, "ubuntu"):
		info.Family = OSFamilyDebian
	case id == "rhel" || id == "rocky" || id == "almalinux" || id == "centos" || id == "ol" ||
		strings.Contains(idLike, "rhel") || strings.Contains(idLike, "fedora") || strings.Contains(idLike, "centos"):
		info.Family = OSFamilyRHEL
	default:
		return OSInfo{}, fmt.Errorf("unsupported OS %q (supported: Ubuntu, Debian, RHEL/Rocky/AlmaLinux)", id)
	}

	return info, nil
}

// WorkerIdentity holds the OLS worker user and group parsed from httpd_config.conf.
type WorkerIdentity struct {
	User  string
	Group string
}

// ParseOlsWorkerIdentity dynamically parses `user` and `group` directives from
// `/usr/local/lsws/conf/httpd_config.conf` so ownership works identically across
// Ubuntu/Debian (`nobody:nogroup`) and RHEL/Rocky/AlmaLinux (`nobody:nobody`) or
// custom worker identities.
func ParseOlsWorkerIdentity(httpdConfPath string, osFamily string) WorkerIdentity {
	fallbackGroup := "nogroup"
	if osFamily == OSFamilyRHEL {
		fallbackGroup = "nobody"
	}
	id := WorkerIdentity{
		User:  "nobody",
		Group: fallbackGroup,
	}

	f, err := os.Open(httpdConfPath)
	if err != nil {
		return id
	}
	defer f.Close()

	braceDepth := 0
	scanner := bufio.NewScanner(f)
	for scanner.Scan() {
		line := strings.TrimSpace(scanner.Text())
		if line == "" || strings.HasPrefix(line, "#") {
			continue
		}

		// Track top-level vs nested blocks so we only match top-level `user` and `group`.
		if braceDepth == 0 {
			fields := strings.Fields(line)
			if len(fields) >= 2 {
				switch fields[0] {
				case "user":
					id.User = fields[1]
				case "group":
					id.Group = fields[1]
				}
			}
		}

		braceDepth += strings.Count(line, "{")
		braceDepth -= strings.Count(line, "}")
		if braceDepth < 0 {
			braceDepth = 0
		}
	}

	return id
}

// ParseLswsWorkerIdentity dynamically parses top-level `<user>` and `<group>` elements
// from LiteSpeed Enterprise's `/usr/local/lsws/conf/httpd_config.xml`, falling back
// to `nobody:nogroup` (Debian/Ubuntu) or `nobody:nobody` (RHEL/Rocky/AlmaLinux).
func ParseLswsWorkerIdentity(httpdXMLPath string, osFamily string) WorkerIdentity {
	fallbackGroup := "nogroup"
	if osFamily == OSFamilyRHEL {
		fallbackGroup = "nobody"
	}
	id := WorkerIdentity{
		User:  "nobody",
		Group: fallbackGroup,
	}

	f, err := os.Open(httpdXMLPath)
	if err != nil {
		return id
	}
	defer f.Close()

	dec := xml.NewDecoder(f)
	depth := 0
	for {
		tok, err := dec.Token()
		if err != nil {
			if err == io.EOF {
				break
			}
			return id
		}
		switch t := tok.(type) {
		case xml.StartElement:
			depth++
			// Top-level child of <httpServerConfig> is depth 2.
			if depth == 2 && (t.Name.Local == "user" || t.Name.Local == "group") {
				var val string
				if err := dec.DecodeElement(&val, &t); err == nil {
					val = strings.TrimSpace(val)
					if val != "" {
						if t.Name.Local == "user" {
							id.User = val
						} else {
							id.Group = val
						}
					}
				}
				// DecodeElement consumes the matching EndElement.
				depth--
			}
		case xml.EndElement:
			depth--
			if depth < 0 {
				depth = 0
			}
		}
	}

	return id
}

// ensureManagedWafDirectories creates LiteControl's managed WAF directories and audit log file
// with strict non-world-readable permissions and dynamic web server worker ownership.
func ensureManagedWafDirectories(opts AdapterOptions, layout SharedWafLayout, worker WorkerIdentity) error {
	layout = layout.normalized()
	dirs := []struct {
		path  string
		mode  os.FileMode
		chown bool
	}{
		{opts.hostPath(layout.BaseDir), 0o750, false},
		{opts.hostPath(filepath.Join(layout.BaseDir, "base")), 0o750, false},
		{opts.hostPath(filepath.Join(layout.BaseDir, "crs")), 0o750, false},
		{opts.hostPath(layout.CRSUpstreamDir()), 0o750, false},
		{opts.hostPath(filepath.Join(layout.BaseDir, "exclusions")), 0o750, false},
		{opts.hostPath(filepath.Join(layout.BaseDir, "domains")), 0o750, false},
		{opts.hostPath(layout.LogDir), 0o750, true},
		{opts.hostPath(layout.VarLibDir), 0o770, true},
		{opts.hostPath(layout.TmpDir()), 0o770, true},
		{opts.hostPath(layout.DataDir()), 0o770, true},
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
	auditHostPath := opts.hostPath(layout.AuditLogPath())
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

// ensureWafLogrotateConfig writes `/etc/logrotate.d/litecontrol-waf` with size cap and worker ownership.
func ensureWafLogrotateConfig(opts AdapterOptions, layout SharedWafLayout, worker WorkerIdentity) error {
	logrotateDir := opts.hostPath("/etc/logrotate.d")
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

// ChownWorker applies ownership for the given worker identity when running as root on Linux.
// On non-Linux or when user lookup fails in unprivileged test environments, it is a no-op.
func ChownWorker(path string, worker WorkerIdentity) error {
	if runtime.GOOS != "linux" || os.Geteuid() != 0 {
		return nil
	}

	u, err := user.Lookup(worker.User)
	if err != nil {
		return fmt.Errorf("lookup worker user %q: %w", worker.User, err)
	}
	g, err := user.LookupGroup(worker.Group)
	if err != nil {
		return fmt.Errorf("lookup worker group %q: %w", worker.Group, err)
	}

	uid, err := strconv.Atoi(u.Uid)
	if err != nil {
		return fmt.Errorf("parse uid %q: %w", u.Uid, err)
	}
	gid, err := strconv.Atoi(g.Gid)
	if err != nil {
		return fmt.Errorf("parse gid %q: %w", g.Gid, err)
	}

	return os.Chown(path, uid, gid)
}

// IsSelinuxEnforcing reports whether SELinux is currently in Enforcing mode.
func IsSelinuxEnforcing(rootDir string, runner CommandRunner) bool {
	if rootDir == "" && runtime.GOOS != "linux" {
		return false
	}

	enforcePath := "/sys/fs/selinux/enforce"
	if rootDir != "" {
		enforcePath = filepath.Join(rootDir, "sys", "fs", "selinux", "enforce")
	}
	if data, err := os.ReadFile(enforcePath); err == nil {
		return strings.TrimSpace(string(data)) == "1"
	}

	if runner != nil && (runtime.GOOS == "linux" || rootDir != "") {
		if out, err := runner.Run(context.Background(), "getenforce"); err == nil {
			return strings.TrimSpace(out) == "Enforcing"
		}
	}

	return false
}

// EnsureSELinuxContexts verifies `semanage` availability (installing policycoreutils-python-utils
// on RHEL-family if missing, or failing fast with an actionable error) and applies persistent
// SELinux file contexts (`httpd_config_t`, `httpd_log_t`, `httpd_var_lib_t`) plus `restorecon -RF`.
func EnsureSELinuxContexts(ctx context.Context, rootDir string, osFamily string, runner CommandRunner, layout SharedWafLayout) error {
	if !IsSelinuxEnforcing(rootDir, runner) {
		return nil
	}
	if runner == nil {
		return fmt.Errorf("SELinux is enforcing but no command runner is configured")
	}

	// Verify semanage exists; if missing on RHEL-family, install policycoreutils-python-utils or fail fast.
	if _, err := runner.LookPath("semanage"); err != nil {
		if osFamily == OSFamilyRHEL {
			pkgMgr := "dnf"
			if _, dnfErr := runner.LookPath("dnf"); dnfErr != nil {
				if _, yumErr := runner.LookPath("yum"); yumErr == nil {
					pkgMgr = "yum"
				} else {
					return fmt.Errorf("SELinux is enforcing and 'semanage' is missing (neither dnf nor yum found to install policycoreutils-python-utils); install policycoreutils-python-utils and retry")
				}
			}
			if _, instErr := runner.Run(ctx, pkgMgr, "install", "-y", "policycoreutils-python-utils"); instErr != nil {
				return fmt.Errorf("SELinux is enforcing and 'semanage' is missing; failed to install policycoreutils-python-utils: %w", instErr)
			}
			if _, verifyErr := runner.LookPath("semanage"); verifyErr != nil {
				return fmt.Errorf("SELinux is enforcing and 'semanage' is still unavailable after installing policycoreutils-python-utils")
			}
		} else {
			return fmt.Errorf("SELinux is enforcing but 'semanage' is not installed; install policycoreutils-python-utils (or semanage) and retry")
		}
	}

	layout = layout.normalized()
	rules := []struct {
		seType string
		dir    string
	}{
		{seType: "httpd_config_t", dir: layout.BaseDir},
		{seType: "httpd_log_t", dir: layout.LogDir},
		{seType: "httpd_var_lib_t", dir: layout.VarLibDir},
	}

	for _, r := range rules {
		pattern := strings.TrimRight(r.dir, "/") + "(/.*)?"
		// Add or modify persistent fcontext rule.
		if _, err := runner.Run(ctx, "semanage", "fcontext", "-a", "-t", r.seType, pattern); err != nil {
			if _, modErr := runner.Run(ctx, "semanage", "fcontext", "-m", "-t", r.seType, pattern); modErr != nil {
				return fmt.Errorf("semanage fcontext %s for %s failed: add=(%v) modify=(%v)", r.seType, r.dir, err, modErr)
			}
		}
		if _, err := runner.Run(ctx, "restorecon", "-RF", r.dir); err != nil {
			return fmt.Errorf("restorecon -RF %s: %w", r.dir, err)
		}
	}

	return nil
}
