package server

import (
	"errors"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
)

func createSymlinkOrSkip(t *testing.T, target, link string) {
	t.Helper()
	if err := os.Symlink(target, link); err != nil {
		if runtime.GOOS == "windows" {
			t.Skipf("symlinks require elevated privileges on Windows: %v", err)
		}
		t.Fatalf("failed to create symlink %s -> %s: %v", link, target, err)
	}
}

func TestReadDomainLog_RejectsTraversalAndInvalidDomains(t *testing.T) {
	homeRoot := t.TempDir()
	invalidDomains := []string{
		"",
		"../../etc",
		"example.com/../../etc",
		"../secret",
		"-leading.example.com",
		"UPPER.example.com",
		"space domain.com",
		"nodot",
		"bad..example.com",
		strings.Repeat("a", 250) + ".com",
	}

	for _, dom := range invalidDomains {
		res, err := ReadDomainLog(DomainLogOptions{
			HomeRoot:    homeRoot,
			Username:    "tenant1",
			Domain:      dom,
			Lines:       10,
			ExpectedUID: -1,
		})
		if err == nil {
			t.Errorf("expected error for invalid domain %q, got result %+v", dom, res)
		}
		if res.Content != "" {
			t.Errorf("expected empty content for invalid domain %q, got %q", dom, res.Content)
		}
	}
}

func TestReadDomainLog_RejectsSymlinkedErrorLogAndParentDir(t *testing.T) {
	tmp := t.TempDir()
	homeRoot := filepath.Join(tmp, "home")
	secretDir := filepath.Join(tmp, "etc")
	secretFile := filepath.Join(secretDir, "hostname")

	if err := os.MkdirAll(secretDir, 0o755); err != nil {
		t.Fatal(err)
	}
	const secretMarker = "TOP-SECRET-HOST-TOKEN"
	if err := os.WriteFile(secretFile, []byte(secretMarker+"\n"), 0o644); err != nil {
		t.Fatal(err)
	}

	// Case 1: Symlink at <domain>/logs/error.log -> secretFile
	t.Run("symlinked_error_log", func(t *testing.T) {
		logsDir := filepath.Join(homeRoot, "tenant1", "example.com", "logs")
		if err := os.MkdirAll(logsDir, 0o755); err != nil {
			t.Fatal(err)
		}
		linkPath := filepath.Join(logsDir, "error.log")
		createSymlinkOrSkip(t, secretFile, linkPath)

		// Also plant a valid fallback file at logs/<domain>/error.log to prove we do NOT silently fall through.
		fallbackDir := filepath.Join(homeRoot, "tenant1", "logs", "example.com")
		if err := os.MkdirAll(fallbackDir, 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(filepath.Join(fallbackDir, "error.log"), []byte("fallback\n"), 0o644); err != nil {
			t.Fatal(err)
		}

		res, err := ReadDomainLog(DomainLogOptions{
			HomeRoot:    homeRoot,
			Username:    "tenant1",
			Domain:      "example.com",
			Lines:       20,
			ExpectedUID: -1,
		})
		if err == nil {
			t.Fatalf("expected symlink rejection error, got content=%q", res.Content)
		}
		if !errors.Is(err, ErrSymlinkDetected) {
			t.Errorf("expected ErrSymlinkDetected, got: %v", err)
		}
		if strings.Contains(res.Content, secretMarker) || res.Content != "" {
			t.Errorf("expected zero target content, got %q", res.Content)
		}
	})

	// Case 2: Symlinked parent directory <domain>/logs -> secretDir
	t.Run("symlinked_parent_dir", func(t *testing.T) {
		domainDir := filepath.Join(homeRoot, "tenant2", "example.net")
		if err := os.MkdirAll(domainDir, 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(filepath.Join(secretDir, "error.log"), []byte(secretMarker+"\n"), 0o644); err != nil {
			t.Fatal(err)
		}
		createSymlinkOrSkip(t, secretDir, filepath.Join(domainDir, "logs"))

		res, err := ReadDomainLog(DomainLogOptions{
			HomeRoot:    homeRoot,
			Username:    "tenant2",
			Domain:      "example.net",
			Lines:       20,
			ExpectedUID: -1,
		})
		if err == nil {
			t.Fatalf("expected symlink rejection error for parent dir, got content=%q", res.Content)
		}
		if !errors.Is(err, ErrSymlinkDetected) {
			t.Errorf("expected ErrSymlinkDetected, got: %v", err)
		}
		if strings.Contains(res.Content, secretMarker) || res.Content != "" {
			t.Errorf("expected zero target content, got %q", res.Content)
		}
	})
}

func TestReadDomainLog_ReadsGenuineRegularFileLastNLines(t *testing.T) {
	homeRoot := t.TempDir()
	logsDir := filepath.Join(homeRoot, "tenant3", "good.example.com", "logs")
	if err := os.MkdirAll(logsDir, 0o755); err != nil {
		t.Fatal(err)
	}
	logFile := filepath.Join(logsDir, "error.log")
	content := "line1\nline2\nline3\nline4\nline5\n"
	if err := os.WriteFile(logFile, []byte(content), 0o644); err != nil {
		t.Fatal(err)
	}

	res, err := ReadDomainLog(DomainLogOptions{
		HomeRoot:    homeRoot,
		Username:    "tenant3",
		Domain:      "good.example.com",
		Lines:       2,
		ExpectedUID: os.Getuid(),
	})
	if err != nil {
		t.Fatalf("unexpected error reading genuine log: %v", err)
	}
	if res.Content != "line4\nline5" {
		t.Errorf("expected 'line4\\nline5', got %q", res.Content)
	}
}

func TestReadSystemLog_RejectsSymlinkAndReadsRegular(t *testing.T) {
	tmp := t.TempDir()
	realLog := filepath.Join(tmp, "error.log")
	if err := os.WriteFile(realLog, []byte("a\nb\nc\n"), 0o644); err != nil {
		t.Fatal(err)
	}

	res, err := ReadSystemLog("ols-error", realLog, 2)
	if err != nil {
		t.Fatalf("unexpected error reading regular system log: %v", err)
	}
	if res.Content != "b\nc" {
		t.Errorf("expected 'b\\nc', got %q", res.Content)
	}

	linkLog := filepath.Join(tmp, "link-error.log")
	createSymlinkOrSkip(t, realLog, linkLog)

	res, err = ReadSystemLog("ols-error", linkLog, 2)
	if err == nil {
		t.Fatalf("expected symlink error for system log, got %+v", res)
	}
	if !errors.Is(err, ErrSymlinkDetected) {
		t.Errorf("expected ErrSymlinkDetected, got %v", err)
	}
}
