package deploy

import (
	"bytes"
	"os"
	"path/filepath"
	"testing"
)

func TestManageEnvRejectsTraversalInUserOrDomain(t *testing.T) {
	var out bytes.Buffer

	if err := ManageEnv(EnvOptions{
		Action: "read",
		User:   "../etc",
		Domain: "example.com",
	}, &out); err == nil {
		t.Fatal("expected error for path traversal in User, got nil")
	}

	if err := ManageEnv(EnvOptions{
		Action: "read",
		User:   "alice",
		Domain: "../../etc",
	}, &out); err == nil {
		t.Fatal("expected error for path traversal in Domain, got nil")
	}
}

func TestValidateEnvPathRejectsSymlinkedSharedDir(t *testing.T) {
	tmp := t.TempDir()
	realDir := filepath.Join(tmp, "real")
	if err := os.MkdirAll(realDir, 0755); err != nil {
		t.Fatal(err)
	}
	sharedLink := filepath.Join(tmp, "shared")
	if err := os.Symlink(realDir, sharedLink); err != nil {
		t.Skipf("symlink not supported in this environment: %v", err)
	}

	envPath := filepath.Join(sharedLink, ".env")
	if err := validateEnvPath(sharedLink, envPath); err == nil {
		t.Fatal("expected validateEnvPath to reject symlinked sharedDir, got nil")
	}
}
