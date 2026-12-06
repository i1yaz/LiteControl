package deploy

import (
	"context"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"net/url"
	"os"
	"path/filepath"
	"sync/atomic"
	"testing"
	"time"
)

func TestDownloadAndExtractTarball_RejectsSSRFAndDisallowedURLs(t *testing.T) {
	cases := []struct {
		name string
		url  string
	}{
		{name: "loopback_http", url: "http://127.0.0.1:8080/secret"},
		{name: "metadata_http", url: "http://169.254.169.254/latest/meta-data/"},
		{name: "metadata_https", url: "https://169.254.169.254/latest/meta-data/"},
		{name: "private_rfc1918", url: "https://10.0.0.1/archive.tar.gz"},
		{name: "non_allowlisted_host", url: "https://evil.example.com/archive.tar.gz"},
		{name: "embedded_userinfo", url: "https://user:pass@github.com/org/repo/archive/main.tar.gz"},
		{name: "http_on_github", url: "http://github.com/org/repo/archive/main.tar.gz"},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			releaseDir := filepath.Join(t.TempDir(), "releases", "20261206_01")
			_, err := DownloadAndExtractTarball(context.Background(), TarballFetchOptions{
				URL:        tc.url,
				ReleaseDir: releaseDir,
			}, io.Discard)
			if err == nil {
				t.Fatalf("expected error for disallowed tarball URL %q, got nil", tc.url)
			}
		})
	}
}

func TestHardenedTarballHTTPClient_BlocksPrivateIPsAndStripsAuthOnRedirect(t *testing.T) {
	// Verify isBlockedIP covers loopback, RFC1918, link-local, unspecified, multicast, and IPv4-mapped IPv6.
	blocked := []string{
		"127.0.0.1",
		"::1",
		"10.0.0.5",
		"172.16.0.1",
		"192.168.1.1",
		"169.254.169.254",
		"fe80::1",
		"0.0.0.0",
		"::",
		"224.0.0.1",
		"::ffff:127.0.0.1",
		"::ffff:169.254.169.254",
	}
	for _, rawIP := range blocked {
		ip := net.ParseIP(rawIP)
		if !isBlockedIP(ip) {
			t.Errorf("expected IP %s to be blocked", rawIP)
		}
	}

	client := NewHardenedTarballHTTPClient(5 * time.Second)

	// Dialing loopback directly must be refused by Dialer.Control.
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusOK)
	}))
	defer srv.Close()

	req, err := http.NewRequest(http.MethodGet, srv.URL, nil)
	if err != nil {
		t.Fatalf("new request: %v", err)
	}
	if _, err := client.Do(req); err == nil {
		t.Fatal("expected hardened HTTP client to refuse connection to loopback httptest server")
	}

	// CheckRedirect must reject non-https redirects.
	viaReq := &http.Request{URL: &url.URL{Scheme: "https", Host: "api.github.com"}}
	httpRedirectReq := &http.Request{URL: &url.URL{Scheme: "http", Host: "codeload.github.com"}, Header: http.Header{"Authorization": []string{"Bearer secret"}}}
	if err := client.CheckRedirect(httpRedirectReq, []*http.Request{viaReq}); err == nil {
		t.Fatal("expected CheckRedirect to reject http redirect")
	}

	// CheckRedirect must reject redirects to blocked literal IPs.
	ipRedirectReq := &http.Request{URL: &url.URL{Scheme: "https", Host: "169.254.169.254"}, Header: http.Header{"Authorization": []string{"Bearer secret"}}}
	if err := client.CheckRedirect(ipRedirectReq, []*http.Request{viaReq}); err == nil {
		t.Fatal("expected CheckRedirect to reject redirect to link-local metadata IP")
	}

	// CheckRedirect must strip Authorization on cross-host HTTPS redirect.
	crossHostReq := &http.Request{
		URL:    &url.URL{Scheme: "https", Host: "codeload.github.com"},
		Header: http.Header{"Authorization": []string{"Bearer secret"}},
	}
	if err := client.CheckRedirect(crossHostReq, []*http.Request{viaReq}); err != nil {
		t.Fatalf("expected valid cross-host https redirect to pass, got %v", err)
	}
	if got := crossHostReq.Header.Get("Authorization"); got != "" {
		t.Fatalf("expected Authorization header to be stripped on cross-host redirect, got %q", got)
	}
}

func TestCheckHealthWithBaseURL_RejectsSSRFPathsAndDoesNotFollowRedirects(t *testing.T) {
	badPaths := []string{
		"@evil.example.com/canary",
		"//@evil.example.com/canary",
		"//evil.example.com/canary",
		"/@evil.example.com/canary",
		"http://evil.example.com/canary",
		"/ok\\evil",
		"/ok\r\nX-Injected: 1",
	}

	for _, p := range badPaths {
		t.Run(p, func(t *testing.T) {
			err := checkHealthWithBaseURL(context.Background(), "http://127.0.0.1:80", "example.com", HealthCheckConfig{
				Enabled:        true,
				Path:           p,
				TimeoutSeconds: 1,
				Retries:        1,
			})
			if err == nil {
				t.Fatalf("expected error for malicious health_check_path %q, got nil", p)
			}
		})
	}

	// Verify 302 redirect is NOT followed to external target.
	var externalHits atomic.Int32
	externalSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		externalHits.Add(1)
		w.WriteHeader(http.StatusOK)
	}))
	defer externalSrv.Close()

	appSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, externalSrv.URL+"/metadata", http.StatusFound)
	}))
	defer appSrv.Close()

	err := checkHealthWithBaseURL(context.Background(), appSrv.URL, "example.com", HealthCheckConfig{
		Enabled:        true,
		Path:           "/up",
		TimeoutSeconds: 2,
		Retries:        1,
	})
	if err != nil {
		t.Fatalf("expected 302 response (non-5xx) to succeed without following redirect, got %v", err)
	}
	if externalHits.Load() != 0 {
		t.Fatalf("expected 0 hits on redirect target, got %d", externalHits.Load())
	}
}

func TestPathTraversalGuards_PublicHTMLAndSharedPaths(t *testing.T) {
	baseTmp := t.TempDir()
	domainRoot := filepath.Join(baseTmp, "domain")
	releaseDir := filepath.Join(domainRoot, "releases", "20261206_01")
	outsideSentinel := filepath.Join(baseTmp, "outside_canary.txt")

	if err := os.MkdirAll(releaseDir, 0o755); err != nil {
		t.Fatalf("mkdir releaseDir: %v", err)
	}
	if err := os.WriteFile(outsideSentinel, []byte("keep-me"), 0o644); err != nil {
		t.Fatalf("write sentinel: %v", err)
	}

	// ensurePublicHTMLSymlink must reject traversal and absolute paths.
	for _, badSubpath := range []string{"../../tmp/lc_poc_canary", "/etc/passwd", "public/../../evil", "public\\evil"} {
		if err := ensurePublicHTMLSymlink(domainRoot, badSubpath, 0, 0); err == nil {
			t.Errorf("expected ensurePublicHTMLSymlink to reject %q, got nil", badSubpath)
		}
	}

	// LinkSharedPaths must reject traversal and absolute paths without touching outsideSentinel.
	badSpecs := []Payload{
		{DomainRoot: domainRoot, SharedDirs: []string{"../../tmp/lc_poc_shared"}},
		{DomainRoot: domainRoot, SharedDirs: []string{"/etc"}},
		{DomainRoot: domainRoot, SharedFiles: []string{"../../outside_canary.txt"}},
		{DomainRoot: domainRoot, SharedFiles: []string{"/etc/passwd"}},
	}
	for _, spec := range badSpecs {
		if err := LinkSharedPaths(spec, releaseDir, 0, 0); err == nil {
			t.Errorf("expected LinkSharedPaths to reject spec %+v, got nil", spec)
		}
	}

	if _, err := os.Stat(outsideSentinel); err != nil {
		t.Fatalf("outside sentinel file should remain untouched, stat err: %v", err)
	}
}
