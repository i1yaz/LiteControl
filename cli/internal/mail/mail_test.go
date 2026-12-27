package mail

import (
	"context"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

type fakeRunner struct {
	calls     []string
	stdinData []string
	handlers  map[string]func(args ...string) (string, error)
	binaries  map[string]string
}

func (f *fakeRunner) Run(_ context.Context, name string, args ...string) (string, error) {
	key := name + " " + strings.Join(args, " ")
	f.calls = append(f.calls, strings.TrimSpace(key))

	if fn, ok := f.handlers[strings.TrimSpace(key)]; ok {
		return fn(args...)
	}
	if fn, ok := f.handlers[name]; ok {
		return fn(args...)
	}
	return "", nil
}

func (f *fakeRunner) RunWithStdin(_ context.Context, stdin string, name string, args ...string) (string, error) {
	key := name + " " + strings.Join(args, " ")
	f.calls = append(f.calls, strings.TrimSpace(key))
	f.stdinData = append(f.stdinData, stdin)

	if fn, ok := f.handlers[strings.TrimSpace(key)]; ok {
		return fn(args...)
	}
	if fn, ok := f.handlers[name]; ok {
		return fn(args...)
	}
	return "", nil
}

func (f *fakeRunner) LookPath(file string) (string, error) {
	if p, ok := f.binaries[file]; ok {
		return p, nil
	}
	return "", fmt.Errorf("not found: %s", file)
}

func TestParseOSRelease(t *testing.T) {
	cases := []struct {
		name       string
		content    string
		wantFamily OSFamily
		wantErr    bool
	}{
		{"debian12", "ID=debian\nVERSION_ID=\"12\"\nVERSION_CODENAME=bookworm\n", OSFamilyDebian, false},
		{"debian13", "ID=debian\nVERSION_ID=\"13\"\nVERSION_CODENAME=trixie\n", OSFamilyDebian, false},
		{"ubuntu2204", "ID=ubuntu\nVERSION_ID=\"22.04\"\nVERSION_CODENAME=jammy\n", OSFamilyDebian, false},
		{"ubuntu2404", "ID=ubuntu\nVERSION_ID=\"24.04\"\nVERSION_CODENAME=noble\n", OSFamilyDebian, false},
		{"ubuntu2604", "ID=ubuntu\nVERSION_ID=\"26.04\"\nVERSION_CODENAME=resolute\n", OSFamilyDebian, false},
		{"rocky9", "ID=\"rocky\"\nVERSION_ID=\"9.4\"\n", OSFamilyRHEL, false},
		{"alma10", "ID=\"almalinux\"\nVERSION_ID=\"10.0\"\n", OSFamilyRHEL, false},
		{"unsupported", "ID=arch\nVERSION_ID=\"rolling\"\n", "", true},
		{"ubuntu2004", "ID=ubuntu\nVERSION_ID=\"20.04\"\n", "", true},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			info, err := ParseOSRelease(tc.content)
			if tc.wantErr {
				if err == nil {
					t.Fatalf("expected error for %s, got nil", tc.name)
				}
				return
			}
			if err != nil {
				t.Fatalf("unexpected error: %v", err)
			}
			if info.Family != tc.wantFamily {
				t.Fatalf("got family %q, want %q", info.Family, tc.wantFamily)
			}
		})
	}
}

func TestProbeHelpers(t *testing.T) {
	if _, err := CheckPostfixVersion("3.8.6"); err != nil {
		t.Fatalf("expected Postfix 3.8.6 to pass: %v", err)
	}
	if _, err := CheckPostfixVersion("3.3.1"); err == nil {
		t.Fatalf("expected Postfix 3.3.1 to fail")
	}

	if _, s, err := DetectDovecotSeries("2.3.21 (47349e2482)"); err != nil || s != Dovecot23 {
		t.Fatalf("expected Dovecot 2.3, got %q err=%v", s, err)
	}
	if _, s, err := DetectDovecotSeries("2.4.1 (abc123)"); err != nil || s != Dovecot24 {
		t.Fatalf("expected Dovecot 2.4, got %q err=%v", s, err)
	}

	if got := DetectPasswordScheme("CRYPT MD5 SHA512-CRYPT ARGON2ID"); got != SchemeArgon2ID {
		t.Fatalf("expected ARGON2ID, got %s", got)
	}
	if got := DetectPasswordScheme("CRYPT MD5 SHA512-CRYPT"); got != SchemeSHA512Crypt {
		t.Fatalf("expected SHA512-CRYPT fallback, got %s", got)
	}
}

func TestRenderAllConfigsDovecot23And24(t *testing.T) {
	for _, series := range []DovecotSeries{Dovecot23, Dovecot24} {
		t.Run(string(series), func(t *testing.T) {
			files, err := RenderAllConfigs(TemplateData{
				Hostname:       "mail.example.com",
				DBHost:         "127.0.0.1",
				DBName:         "litecontrol",
				DBUser:         "lc_mail_ro",
				DBPassword:     "secret",
				DovecotSeries:  series,
				PasswordScheme: SchemeArgon2ID,
				RedisBinary:    "/usr/bin/valkey-server",
			})
			if err != nil {
				t.Fatalf("RenderAllConfigs failed: %v", err)
			}

			byPath := make(map[string]RenderedFile, len(files))
			for _, f := range files {
				byPath[f.RelPath] = f
			}

			// Postfix main.cf invariants
			mainCF := byPath["etc/postfix/main.cf"].Content
			for _, want := range []string{
				"myhostname = mail.example.com",
				"proxy:mysql:/etc/postfix/sql/domains.cf",
				"virtual_transport = lmtp:unix:private/dovecot-lmtp",
				"check_policy_service unix:private/quota-status",
				"smtpd_milters =\n",
				"non_smtpd_milters = inet:127.0.0.1:11332",
				"tls_server_sni_maps = hash:/etc/postfix/vmail_ssl.map",
				"sender_canonical_maps = tcp:127.0.0.1:10001",
			} {
				if !strings.Contains(mainCF, want) {
					t.Errorf("main.cf missing %q", want)
				}
			}

			// Postfix SQL maps permissions
			for _, sqlFile := range []string{
				"etc/postfix/sql/domains.cf",
				"etc/postfix/sql/mailboxes.cf",
				"etc/postfix/sql/mailbox-self.cf",
				"etc/postfix/sql/aliases.cf",
				"etc/postfix/sql/sender-mailboxes.cf",
				"etc/postfix/sql/sender-aliases.cf",
			} {
				rf, ok := byPath[sqlFile]
				if !ok {
					t.Fatalf("missing rendered file %s", sqlFile)
				}
				if rf.Mode != 0o640 {
					t.Errorf("%s mode = %o, want 0640", sqlFile, rf.Mode)
				}
			}

			// Rspamd-Light invariants
			dkim := byPath["etc/rspamd/local.d/dkim_signing.conf"].Content
			if !strings.Contains(dkim, "sign_local = false;") || !strings.Contains(dkim, "sign_authenticated = true;") {
				t.Errorf("dkim_signing.conf violated sign_local/sign_authenticated invariants")
			}
			ctrl := byPath["etc/rspamd/local.d/worker-controller.inc"].Content
			if !strings.Contains(ctrl, "enabled = false;") {
				t.Errorf("worker-controller.inc should be disabled by default")
			}

			// Dedicated lc-rspamd-redis invariants
			redisConf := byPath["etc/lc-rspamd-redis/redis.conf"].Content
			if !strings.Contains(redisConf, "maxmemory 32mb") || !strings.Contains(redisConf, "volatile-ttl") {
				t.Errorf("lc-rspamd-redis redis.conf missing memory/eviction settings")
			}

			// Versioned Dovecot invariants
			core := byPath["etc/dovecot/conf.d/99-litecontrol.conf"].Content
			if !strings.Contains(core, "ssl = required") || !strings.Contains(core, "login_trusted_networks = 127.0.0.1") {
				t.Errorf("dovecot core missing ssl=required or login_trusted_networks")
			}
			for _, folder := range []string{"mailbox Drafts", "mailbox Sent", "mailbox Junk", "mailbox Trash", "mailbox Archive"} {
				if !strings.Contains(core, folder) {
					t.Errorf("dovecot core missing auto-subscribed %q", folder)
				}
			}
			if series == Dovecot23 {
				if _, ok := byPath["etc/dovecot/dovecot-sql.conf.ext"]; !ok {
					t.Errorf("Dovecot 2.3 missing dovecot-sql.conf.ext")
				}
				if !strings.Contains(core, "mail_location =") || !strings.Contains(core, "sieve_before =") {
					t.Errorf("Dovecot 2.3 core missing mail_location or sieve_before")
				}
			} else {
				if _, ok := byPath["etc/dovecot/conf.d/auth-sql.conf.ext"]; !ok {
					t.Errorf("Dovecot 2.4 missing conf.d/auth-sql.conf.ext")
				}
				if !strings.Contains(core, "mail_driver = maildir") || !strings.Contains(core, "auth_allow_cleartext = no") {
					t.Errorf("Dovecot 2.4 core missing mail_driver or auth_allow_cleartext")
				}
			}
		})
	}
}

func TestInstallCoreAndUninstallCore(t *testing.T) {
	rootDir := t.TempDir()
	// Seed /etc/os-release (Ubuntu 24.04) and SELinux enforcing file
	if err := WriteFileAtomic(filepath.Join(rootDir, "etc", "os-release"), []byte("ID=ubuntu\nVERSION_ID=\"24.04\"\nVERSION_CODENAME=noble\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := WriteFileAtomic(filepath.Join(rootDir, "sys", "fs", "selinux", "enforce"), []byte("1\n"), 0o644); err != nil {
		t.Fatal(err)
	}

	runner := &fakeRunner{
		binaries: map[string]string{
			"redis-server": "/usr/bin/redis-server",
			"mariadb":      "/usr/bin/mariadb",
		},
		handlers: map[string]func(args ...string) (string, error){
			"postconf -h mail_version": func(...string) (string, error) { return "3.8.6\n", nil },
			"dovecot --version":        func(...string) (string, error) { return "2.3.21\n", nil },
			"doveadm pw -l":            func(...string) (string, error) { return "ARGON2ID SHA512-CRYPT\n", nil },
			"getent group vmail":       func(...string) (string, error) { return "", fmt.Errorf("missing") },
			"id -u vmail":              func(...string) (string, error) { return "", fmt.Errorf("missing") },
		},
	}

	reconciled := false
	res, err := InstallCore(context.Background(), InstallOptions{
		Hostname:   "mail.example.com",
		DBPassword: "ro-secret",
		RootDir:    rootDir,
		Runner:     runner,
		ReconcileFunc: func(_ context.Context, scope string) error {
			reconciled = (scope == "all")
			return nil
		},
	})
	if err != nil {
		t.Fatalf("InstallCore failed: %v", err)
	}
	if res.Status != "success" || res.DovecotSeries != Dovecot23 || res.PasswordScheme != SchemeArgon2ID {
		t.Fatalf("unexpected InstallResult: %+v", res)
	}
	if !reconciled {
		t.Fatalf("expected post-install reconcile to be called")
	}

	// Verify SELinux restorecon -RF, validation gates, and stdin-piped DB provisioning ran
	joinedCalls := strings.Join(runner.calls, "\n")
	if strings.Contains(joinedCalls, "IDENTIFIED BY") {
		t.Errorf("DB password SQL must never appear in command argv; calls:\n%s", joinedCalls)
	}
	for _, call := range runner.calls {
		if strings.Contains(call, "mariadb") && strings.Contains(call, " -e ") {
			t.Errorf("ensureReadonlyDBUser must pipe SQL over stdin instead of -e; call: %s", call)
		}
	}
	joinedStdin := strings.Join(runner.stdinData, "\n")
	for _, wantStdin := range []string{
		"NO_BACKSLASH_ESCAPES",
		"CREATE USER IF NOT EXISTS 'lc_mail_ro'@'127.0.0.1' IDENTIFIED BY 'ro-secret'",
		"ALTER USER 'lc_mail_ro'@'127.0.0.1' IDENTIFIED BY 'ro-secret'",
		"GRANT SELECT ON `litecontrol`.`v_dovecot_users` TO 'lc_mail_ro'@'127.0.0.1'",
	} {
		if !strings.Contains(joinedStdin, wantStdin) {
			t.Errorf("expected SQL %q on stdin; got:\n%s", wantStdin, joinedStdin)
		}
	}
	for _, want := range []string{
		"chown -R vmail:vmail",
		"chown -R root:postfix",
		"chown root:dovecot",
		"chown -R _rspamd:_rspamd",
		"chown root:_rspamd",
		"restorecon -RF /etc/postfix",
		"postfix check",
		"doveconf -n",
		"rspamadm configtest",
		"systemctl enable --now lc-rspamd-redis",
	} {
		if !strings.Contains(joinedCalls, want) {
			t.Errorf("expected command %q to run; calls:\n%s", want, joinedCalls)
		}
	}

	// Create a dummy mailbox file to test UninstallCore preserve vs purge
	mailboxMarker := filepath.Join(rootDir, "var", "vmail", "example.com", "info", "Maildir")
	if err := os.MkdirAll(mailboxMarker, 0o750); err != nil {
		t.Fatal(err)
	}

	// Uninstall without --purge-data must preserve /var/vmail
	if _, err := UninstallCore(context.Background(), UninstallOptions{
		PurgeData: false,
		RootDir:   rootDir,
		Runner:    runner,
	}); err != nil {
		t.Fatalf("UninstallCore (preserve) failed: %v", err)
	}
	if _, err := os.Stat(mailboxMarker); err != nil {
		t.Fatalf("expected /var/vmail to be preserved without --purge-data: %v", err)
	}

	// Uninstall with --purge-data must remove /var/vmail
	if _, err := UninstallCore(context.Background(), UninstallOptions{
		PurgeData: true,
		RootDir:   rootDir,
		Runner:    runner,
	}); err != nil {
		t.Fatalf("UninstallCore (purge) failed: %v", err)
	}
	if _, err := os.Stat(filepath.Join(rootDir, "var", "vmail")); !os.IsNotExist(err) {
		t.Fatalf("expected /var/vmail to be removed with --purge-data")
	}
}

func TestSecurityHardeningTemplates(t *testing.T) {
	files, err := RenderAllConfigs(TemplateData{
		Hostname:       "mail.example.com",
		DBHost:         "127.0.0.1",
		DBName:         "litecontrol",
		DBUser:         "lc_mail_ro",
		DBPassword:     "secret",
		DovecotSeries:  Dovecot24,
		PasswordScheme: SchemeArgon2ID,
		RedisBinary:    "/usr/bin/redis-server",
		RspamdUser:     "_rspamd",
	})
	if err != nil {
		t.Fatalf("RenderAllConfigs failed: %v", err)
	}

	byPath := make(map[string]RenderedFile, len(files))
	for _, f := range files {
		byPath[f.RelPath] = f
	}

	// Finding 1: Postfix port 25 SASL disabled, sender mismatch enforced globally,
	// permit_sasl_authenticated & permit_mynetworks omitted from main.cf.
	mainCF := byPath["etc/postfix/main.cf"].Content
	if !strings.Contains(mainCF, "smtpd_sasl_auth_enable = no") {
		t.Errorf("main.cf must disable SASL auth on port 25 (smtpd_sasl_auth_enable = no)")
	}
	if strings.Contains(mainCF, "smtpd_sasl_auth_enable = yes") {
		t.Errorf("main.cf must not enable SASL auth globally")
	}
	if !strings.Contains(mainCF, "smtpd_sender_restrictions = reject_sender_login_mismatch") {
		t.Errorf("main.cf must enforce smtpd_sender_restrictions = reject_sender_login_mismatch")
	}
	if strings.Contains(mainCF, "permit_sasl_authenticated") {
		t.Errorf("main.cf must omit permit_sasl_authenticated from port 25 smtpd_recipient_restrictions")
	}
	if strings.Contains(mainCF, "permit_mynetworks") {
		t.Errorf("main.cf must omit permit_mynetworks from port 25 smtpd_recipient_restrictions")
	}

	// master.cf keeps SASL + sender mismatch + Rspamd milter on submission (587) & smtps (465).
	masterCF := byPath["etc/postfix/master.cf"].Content
	for _, want := range []string{
		"-o smtpd_sasl_auth_enable=yes",
		"-o smtpd_sender_restrictions=reject_sender_login_mismatch",
		"-o smtpd_recipient_restrictions=permit_sasl_authenticated,reject",
		"-o smtpd_milters=inet:127.0.0.1:11332",
	} {
		if strings.Count(masterCF, want) < 2 {
			t.Errorf("master.cf must include %q on both submission and smtps", want)
		}
	}

	// Finding 2: lc-rspamd-redis runs unprivileged as _rspamd with systemd sandboxing
	// and dangerous Redis commands disabled.
	redisSvc := byPath["etc/systemd/system/lc-rspamd-redis.service"].Content
	if strings.Contains(redisSvc, "User=root") {
		t.Errorf("lc-rspamd-redis.service must never run as User=root")
	}
	for _, want := range []string{
		"User=_rspamd",
		"Group=_rspamd",
		"NoNewPrivileges=true",
		"ProtectSystem=strict",
		"ProtectHome=true",
		"PrivateTmp=true",
	} {
		if !strings.Contains(redisSvc, want) {
			t.Errorf("lc-rspamd-redis.service missing %q", want)
		}
	}

	redisConf := byPath["etc/lc-rspamd-redis/redis.conf"].Content
	for _, cmd := range []string{"CONFIG", "SAVE", "BGSAVE", "MODULE", "SLAVEOF", "REPLICAOF", "DEBUG"} {
		want := fmt.Sprintf(`rename-command %s ""`, cmd)
		if !strings.Contains(redisConf, want) {
			t.Errorf("lc-rspamd-redis redis.conf missing %q", want)
		}
	}

	// Finding 6: ratelimit.conf wires lc_ratelimits.map via custom_keywords Lua loader
	// while keeping default fallback buckets.
	ratelimitConf := byPath["etc/rspamd/local.d/ratelimit.conf"].Content
	if !strings.Contains(ratelimitConf, "lc_ratelimits.map") {
		t.Errorf("ratelimit.conf must reference lc_ratelimits.map")
	}
	if !strings.Contains(ratelimitConf, `custom_keywords = "/etc/rspamd/local.d/lc_ratelimits.lua";`) {
		t.Errorf("ratelimit.conf must wire custom_keywords to /etc/rspamd/local.d/lc_ratelimits.lua")
	}
	if !strings.Contains(ratelimitConf, "user = {") || !strings.Contains(ratelimitConf, "local_uid = {") {
		t.Errorf("ratelimit.conf must preserve default user and local_uid fallback buckets")
	}
	ratelimitLua, ok := byPath["etc/rspamd/local.d/lc_ratelimits.lua"]
	if !ok {
		t.Fatalf("missing rendered etc/rspamd/local.d/lc_ratelimits.lua")
	}
	if !strings.Contains(ratelimitLua.Content, "/etc/rspamd/local.d/lc_ratelimits.map") {
		t.Errorf("lc_ratelimits.lua must load /etc/rspamd/local.d/lc_ratelimits.map")
	}
}
