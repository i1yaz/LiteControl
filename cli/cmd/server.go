package cmd

import (
	"encoding/json"
	"flag"
	"fmt"
	"io"

	"github.com/litecontrol/lc-cli/internal/server"
)

// ExecuteServer handles `lc-cli server <subcommand> [flags]`.
func ExecuteServer(args []string, out io.Writer) error {
	if len(args) < 1 {
		return fmt.Errorf("usage: lc-cli server <read-log> [flags]")
	}

	switch args[0] {
	case "read-log":
		return executeServerReadLog(args[1:], out)
	default:
		return fmt.Errorf("unknown server subcommand %q (expected: read-log)", args[0])
	}
}

func executeServerReadLog(args []string, out io.Writer) error {
	fs := flag.NewFlagSet("server read-log", flag.ContinueOnError)
	fs.SetOutput(io.Discard)

	logType := fs.String("type", "", "Log type: domain, ols-error, ols-access, panel-error")
	homeRoot := fs.String("home-root", "/home", "Tenant home root directory (for domain logs)")
	username := fs.String("user", "", "Tenant username (for domain logs)")
	domain := fs.String("domain", "", "Domain name (for domain logs)")
	filePath := fs.String("path", "", "System log file path (for non-domain logs)")
	lines := fs.Int("lines", 100, "Number of lines to read (1..5000)")
	expectedUID := fs.Int("expected-uid", -1, "Expected tenant UID (-1 to skip UID check)")
	jsonOut := fs.Bool("json", false, "Output LiteControl JSON envelope")

	if err := fs.Parse(args); err != nil {
		return err
	}

	var (
		res server.LogResult
		err error
	)

	switch *logType {
	case "domain":
		res, err = server.ReadDomainLog(server.DomainLogOptions{
			HomeRoot:    *homeRoot,
			Username:    *username,
			Domain:      *domain,
			Lines:       *lines,
			ExpectedUID: *expectedUID,
		})
	case "ols-error", "ols-access", "panel-error":
		res, err = server.ReadSystemLog(*logType, *filePath, *lines)
	default:
		return fmt.Errorf("invalid log type %q", *logType)
	}

	if err != nil {
		return err
	}

	if *jsonOut {
		envelope := struct {
			Status  string           `json:"status"`
			Message string           `json:"message"`
			Data    server.LogResult `json:"data"`
		}{
			Status:  "success",
			Message: "Log entries retrieved.",
			Data:    res,
		}
		enc := json.NewEncoder(out)
		enc.SetEscapeHTML(false)
		return enc.Encode(envelope)
	}

	if res.Content != "" {
		_, err = fmt.Fprintln(out, res.Content)
		return err
	}
	return nil
}
