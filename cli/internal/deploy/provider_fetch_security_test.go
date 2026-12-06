package deploy

import (
	"strings"
	"testing"
)

func TestFetchPayloadValidateRejectsUnsafeURLsAndRefs(t *testing.T) {
	t.Parallel()

	invalidURLs := []struct {
		name string
		url  string
	}{
		{"http scheme", "http://github.com/acme/repo.git"},
		{"file scheme", "file:///etc/passwd"},
		{"ext protocol", "ext::sh -c id% /dev/null"},
		{"leading dash flag", "--upload-pack=evil"},
		{"control char newline", "https://github.com/acme/repo.git\n--upload-pack=evil"},
		{"space in url", "https://github.com/acme/repo.git --upload-pack=evil"},
		{"missing host", "https:///acme/repo.git"},
	}

	for _, tc := range invalidURLs {
		t.Run("clone_url_"+tc.name, func(t *testing.T) {
			p := FetchPayload{
				SchemaVersion: SupportedFetchSchemaVersion,
				Mode:          "shallow_clone",
				CommitSHA:     "deadbeef",
				Branch:        "main",
				CloneURL:      tc.url,
				Credentials: FetchCredentials{
					HTTPSUsername: "x-access-token",
					HTTPSToken:    "ghs_test",
				},
			}
			if err := p.Validate(); err == nil {
				t.Fatalf("expected error for invalid clone_url %q, got nil", tc.url)
			}
		})

		t.Run("tarball_url_"+tc.name, func(t *testing.T) {
			p := FetchPayload{
				SchemaVersion: SupportedFetchSchemaVersion,
				Mode:          "tarball",
				CommitSHA:     "deadbeef",
				TarballURL:    tc.url,
				Credentials: FetchCredentials{
					AuthHeader: "Bearer ghs_test",
				},
			}
			if err := p.Validate(); err == nil {
				t.Fatalf("expected error for invalid tarball_url %q, got nil", tc.url)
			}
		})
	}

	t.Run("branch_leading_dash", func(t *testing.T) {
		p := FetchPayload{
			SchemaVersion: SupportedFetchSchemaVersion,
			Mode:          "shallow_clone",
			CommitSHA:     "deadbeef",
			Branch:        "--upload-pack=evil",
			CloneURL:      "https://github.com/acme/repo.git",
			Credentials: FetchCredentials{
				HTTPSUsername: "x-access-token",
				HTTPSToken:    "ghs_test",
			},
		}
		if err := p.Validate(); err == nil {
			t.Fatal("expected error for leading-dash branch, got nil")
		}
	})

	t.Run("valid_shallow_clone", func(t *testing.T) {
		p := FetchPayload{
			SchemaVersion: SupportedFetchSchemaVersion,
			Mode:          "shallow_clone",
			CommitSHA:     "deadbeef",
			Branch:        "main",
			CloneURL:      "https://github.com/acme/repo.git",
			Credentials: FetchCredentials{
				HTTPSUsername: "x-access-token",
				HTTPSToken:    "ghs_test",
			},
		}
		if err := p.Validate(); err != nil {
			t.Fatalf("expected valid shallow_clone payload, got error: %v", err)
		}
	})

	t.Run("valid_tarball", func(t *testing.T) {
		p := FetchPayload{
			SchemaVersion: SupportedFetchSchemaVersion,
			Mode:          "tarball",
			CommitSHA:     "deadbeef",
			TarballURL:    "https://api.github.com/repositories/12345/tarball/deadbeef",
			Credentials: FetchCredentials{
				AuthHeader: "Bearer ghs_test",
			},
		}
		if err := p.Validate(); err != nil {
			t.Fatalf("expected valid tarball payload, got error: %v", err)
		}
	})
}

func TestBuildProviderShallowCloneCommandHardening(t *testing.T) {
	t.Parallel()

	cmd, err := buildProviderShallowCloneCommand("main", "https://github.com/acme/repo.git", "/tmp/release")
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}

	if !strings.Contains(cmd, "-c protocol.file.allow=never") {
		t.Errorf("expected command to disable file protocol, got: %s", cmd)
	}
	if !strings.Contains(cmd, "-c protocol.ext.allow=never") {
		t.Errorf("expected command to disable ext protocol, got: %s", cmd)
	}
	if !strings.Contains(cmd, " -- 'https://github.com/acme/repo.git' ") {
		t.Errorf("expected '--' separator before clone URL, got: %s", cmd)
	}

	if _, err := buildProviderShallowCloneCommand("--upload-pack=evil", "https://github.com/acme/repo.git", "/tmp/release"); err == nil {
		t.Fatal("expected error for leading-dash branch")
	}
	if _, err := buildProviderShallowCloneCommand("main", "--upload-pack=evil", "/tmp/release"); err == nil {
		t.Fatal("expected error for leading-dash clone URL")
	}
}
