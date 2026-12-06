package deploy

import (
	"context"
	"crypto/tls"
	"errors"
	"fmt"
	"net/http"
	"net/url"
	"strings"
	"time"
)

// CheckHealth performs an HTTP GET against 127.0.0.1 with Host: <domain>
// and returns nil if a non-5xx response is received within the configured retries.
func CheckHealth(ctx context.Context, domain string, cfg HealthCheckConfig) error {
	return checkHealthWithBaseURL(ctx, "http://127.0.0.1", domain, cfg)
}

func checkHealthWithBaseURL(ctx context.Context, baseURL string, domain string, cfg HealthCheckConfig) error {
	if !cfg.Enabled {
		return nil
	}

	timeout := time.Duration(cfg.TimeoutSeconds) * time.Second
	if timeout <= 0 {
		timeout = 5 * time.Second
	}

	retries := cfg.Retries
	if retries < 1 {
		retries = 1
	}

	path := cfg.Path
	if path == "" {
		path = "/"
	}
	if !strings.HasPrefix(path, "/") || strings.HasPrefix(path, "//") {
		return fmt.Errorf("invalid health check path %q: must start with a single '/'", path)
	}
	for i := 0; i < len(path); i++ {
		c := path[i]
		if c == '@' || c == '\\' || c == ' ' || c == '\t' || c == '\r' || c == '\n' || c < 0x20 || c == 0x7f {
			return fmt.Errorf("invalid health check path %q: contains forbidden character", path)
		}
	}

	rel, err := url.ParseRequestURI(path)
	if err != nil {
		return fmt.Errorf("invalid health check path %q: %w", path, err)
	}
	if rel.Scheme != "" || rel.Host != "" || rel.User != nil {
		return fmt.Errorf("invalid health check path %q: must be a relative path without scheme, host, or userinfo", path)
	}

	base, err := url.Parse(baseURL)
	if err != nil || base.Scheme == "" || base.Host == "" {
		return errors.New("invalid health check base URL")
	}

	target := &url.URL{
		Scheme:   base.Scheme,
		Host:     base.Host,
		Path:     rel.Path,
		RawQuery: rel.RawQuery,
	}

	client := &http.Client{
		Timeout: timeout,
		Transport: &http.Transport{
			TLSClientConfig: &tls.Config{InsecureSkipVerify: true},
		},
		CheckRedirect: func(req *http.Request, via []*http.Request) error {
			return http.ErrUseLastResponse
		},
	}

	targetURL := target.String()
	var lastErr error

	for attempt := 1; attempt <= retries; attempt++ {
		req, err := http.NewRequestWithContext(ctx, http.MethodGet, targetURL, nil)
		if err != nil {
			return fmt.Errorf("build health check request: %w", err)
		}
		req.Host = domain

		resp, err := client.Do(req)
		if err == nil {
			_ = resp.Body.Close()
			if resp.StatusCode < 500 {
				return nil
			}
			lastErr = fmt.Errorf("health check returned HTTP %d", resp.StatusCode)
		} else {
			lastErr = fmt.Errorf("health check request failed: %w", err)
		}

		if attempt < retries {
			select {
			case <-ctx.Done():
				return ctx.Err()
			case <-time.After(500 * time.Millisecond):
			}
		}
	}

	return lastErr
}
