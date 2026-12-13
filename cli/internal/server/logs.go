package server

import (
	"bytes"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"strings"
)

const (
	MinLogLines  = 1
	MaxLogLines  = 5000
	MaxTailBytes = 4 * 1024 * 1024 // 4 MiB hard cap to prevent OOM on huge log files
	tailChunkSz  = 64 * 1024
)

var (
	domainRegex   = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$`)
	usernameRegex = regexp.MustCompile(`^[a-z_][a-z0-9_-]{0,31}$`)

	ErrSymlinkDetected   = errors.New("symlink detected in log path")
	ErrNotRegularFile    = errors.New("log target is not a regular file")
	ErrUnauthorizedOwner = errors.New("log file owner UID is not authorized")
)

// DomainLogOptions configures confined reading of a tenant domain's error log.
type DomainLogOptions struct {
	HomeRoot    string
	Username    string
	Domain      string
	Lines       int
	ExpectedUID int // < 0 skips UID check (only for non-Unix or explicit opt-out in tests)
	AllowedUIDs []uint32
}

// LogResult is the structured output returned by ReadDomainLog and ReadSystemLog.
type LogResult struct {
	LogType string `json:"log_type"`
	File    string `json:"file"`
	Lines   int    `json:"lines"`
	Content string `json:"content"`
}

// ValidateLines ensures the requested line count is within safe bounds.
func ValidateLines(lines int) error {
	if lines < MinLogLines || lines > MaxLogLines {
		return fmt.Errorf("invalid lines count %d: must be between %d and %d", lines, MinLogLines, MaxLogLines)
	}
	return nil
}

// ValidateDomain strictly validates a lowercase ASCII FQDN without traversal or whitespace.
func ValidateDomain(domain string) error {
	if domain == "" || len(domain) > 253 {
		return fmt.Errorf("invalid domain %q: must be 1-253 characters", domain)
	}
	if strings.ContainsAny(domain, "/\\ \t\r\n") || strings.Contains(domain, "..") {
		return fmt.Errorf("invalid domain %q: contains forbidden characters", domain)
	}
	if !domainRegex.MatchString(domain) {
		return fmt.Errorf("invalid domain %q: must be a valid lowercase FQDN", domain)
	}
	return nil
}

// ValidateUsername strictly validates a non-root Linux tenant username.
func ValidateUsername(username string) error {
	if username == "" || username == "root" || !usernameRegex.MatchString(username) {
		return fmt.Errorf("invalid tenant username %q", username)
	}
	return nil
}

// ReadDomainLog safely reads the last N lines of a tenant domain error log
// anchored strictly under HomeRoot/Username without following any symlinks.
func ReadDomainLog(opts DomainLogOptions) (LogResult, error) {
	if err := ValidateLines(opts.Lines); err != nil {
		return LogResult{}, err
	}
	if err := ValidateUsername(opts.Username); err != nil {
		return LogResult{}, err
	}
	if err := ValidateDomain(opts.Domain); err != nil {
		return LogResult{}, err
	}
	if strings.TrimSpace(opts.HomeRoot) == "" {
		return LogResult{}, errors.New("home root directory is required")
	}

	candidates := [][]string{
		{opts.Domain, "logs", "error.log"},
		{"logs", opts.Domain, "error.log"},
	}

	for _, relParts := range candidates {
		fullPath := filepath.Join(append([]string{opts.HomeRoot, opts.Username}, relParts...)...)
		f, err := openConfinedRegularFile(opts.HomeRoot, opts.Username, relParts, opts.ExpectedUID, opts.AllowedUIDs)
		if err != nil {
			if errors.Is(err, os.ErrNotExist) {
				continue
			}
			// Never silently fall through on symlink, permission, non-regular, or owner mismatch errors.
			return LogResult{}, fmt.Errorf("refusing to read %s: %w", fullPath, err)
		}

		content, readErr := readTailLines(f, opts.Lines, MaxTailBytes)
		_ = f.Close()
		if readErr != nil {
			return LogResult{}, fmt.Errorf("failed reading %s: %w", fullPath, readErr)
		}

		return LogResult{
			LogType: "domain",
			File:    fullPath,
			Lines:   opts.Lines,
			Content: content,
		}, nil
	}

	// Neither candidate exists (and neither was a symlink/attack).
	defaultPath := filepath.Join(opts.HomeRoot, opts.Username, opts.Domain, "logs", "error.log")
	return LogResult{
		LogType: "domain",
		File:    defaultPath,
		Lines:   opts.Lines,
		Content: "",
	}, nil
}

// ReadSystemLog safely reads a non-domain system log (ols-error, ols-access, panel-error),
// rejecting symlinks and non-regular files before reading.
func ReadSystemLog(logType, filePath string, lines int) (LogResult, error) {
	if err := ValidateLines(lines); err != nil {
		return LogResult{}, err
	}
	if strings.TrimSpace(filePath) == "" {
		return LogResult{}, errors.New("log file path is required")
	}

	f, err := openSystemRegularFile(filePath)
	if err != nil {
		if errors.Is(err, os.ErrNotExist) {
			return LogResult{
				LogType: logType,
				File:    filePath,
				Lines:   lines,
				Content: "",
			}, nil
		}
		return LogResult{}, fmt.Errorf("refusing to read %s: %w", filePath, err)
	}
	defer f.Close()

	content, err := readTailLines(f, lines, MaxTailBytes)
	if err != nil {
		return LogResult{}, fmt.Errorf("failed reading %s: %w", filePath, err)
	}

	return LogResult{
		LogType: logType,
		File:    filePath,
		Lines:   lines,
		Content: content,
	}, nil
}

// readTailLines reads at most maxBytes from the end of f and returns the last
// maxLines lines without loading an unbounded file into memory.
func readTailLines(f *os.File, maxLines int, maxBytes int64) (string, error) {
	info, err := f.Stat()
	if err != nil {
		return "", err
	}
	size := info.Size()
	if size == 0 {
		return "", nil
	}

	readLimit := size
	if readLimit > maxBytes {
		readLimit = maxBytes
	}

	var chunks [][]byte
	var totalRead int64
	newlineCount := 0
	offset := size

	for totalRead < readLimit {
		step := int64(tailChunkSz)
		if remaining := readLimit - totalRead; remaining < step {
			step = remaining
		}
		offset -= step
		buf := make([]byte, step)
		n, err := f.ReadAt(buf, offset)
		if err != nil && !errors.Is(err, io.EOF) {
			return "", err
		}
		buf = buf[:n]
		chunks = append(chunks, buf)
		totalRead += int64(n)

		// Count newlines; ignore a single trailing newline at EOF so we get exact line count.
		chunkToCount := buf
		if totalRead == int64(n) && len(chunkToCount) > 0 && chunkToCount[len(chunkToCount)-1] == '\n' {
			chunkToCount = chunkToCount[:len(chunkToCount)-1]
		}
		newlineCount += bytes.Count(chunkToCount, []byte{'\n'})
		if newlineCount >= maxLines {
			break
		}
	}

	// Reassemble chunks in forward order.
	data := make([]byte, 0, totalRead)
	for i := len(chunks) - 1; i >= 0; i-- {
		data = append(data, chunks[i]...)
	}

	// Trim trailing newline like `tail` + bash command substitution, then slice last maxLines.
	trimmed := strings.TrimRight(string(data), "\n")
	if trimmed == "" {
		return "", nil
	}
	allLines := strings.Split(trimmed, "\n")
	if len(allLines) > maxLines {
		allLines = allLines[len(allLines)-maxLines:]
	}
	return strings.Join(allLines, "\n"), nil
}
