package cmd

import (
	"bytes"
	"encoding/json"
	"strings"
	"testing"
)

func TestParsePdnsApplyConfigArgs_PayloadStdinAndValidation(t *testing.T) {
	validKey := strings.Repeat("a1", 32)
	validJSON := `{"api_key":"` + validKey + `","webserver_address":"127.0.0.1","webserver_port":8081,"primary":true}`

	t.Run("reads valid JSON payload from stdin with --payload-stdin", func(t *testing.T) {
		payload, err := parsePdnsApplyConfigArgs([]string{"--payload-stdin"}, strings.NewReader(validJSON))
		if err != nil {
			t.Fatalf("expected valid stdin payload to succeed, got error: %v", err)
		}
		if payload.APIKey != validKey || payload.WebserverPort != 8081 || !payload.Primary {
			t.Fatalf("unexpected parsed payload: %+v", payload)
		}
	})

	t.Run("rejects empty stdin with --payload-stdin", func(t *testing.T) {
		var out bytes.Buffer
		err := runPdnsApplyConfigWithStdin([]string{"--payload-stdin"}, strings.NewReader("   \n"), &out)
		if err == nil {
			t.Fatal("expected error for empty stdin, got nil")
		}
		var env cliEnvelope
		if decErr := json.Unmarshal(out.Bytes(), &env); decErr != nil || env.Status != "error" {
			t.Fatalf("expected JSON error envelope, got %q (err=%v)", out.String(), decErr)
		}
	})

	t.Run("rejects conflicting --payload and --payload-stdin flags", func(t *testing.T) {
		var out bytes.Buffer
		err := runPdnsApplyConfigWithStdin(
			[]string{"--payload", validJSON, "--payload-stdin"},
			strings.NewReader(validJSON),
			&out,
		)
		if err == nil {
			t.Fatal("expected error when both --payload and --payload-stdin are supplied, got nil")
		}
		var env cliEnvelope
		if decErr := json.Unmarshal(out.Bytes(), &env); decErr != nil || env.Status != "error" {
			t.Fatalf("expected JSON error envelope, got %q (err=%v)", out.String(), decErr)
		}
	})

	t.Run("rejects oversized stdin payload exceeding 1 MiB", func(t *testing.T) {
		var out bytes.Buffer
		oversized := strings.Repeat("a", (1<<20)+64)
		err := runPdnsApplyConfigWithStdin([]string{"--payload-stdin"}, strings.NewReader(oversized), &out)
		if err == nil {
			t.Fatal("expected error for oversized stdin payload, got nil")
		}
		var env cliEnvelope
		if decErr := json.Unmarshal(out.Bytes(), &env); decErr != nil || env.Status != "error" {
			t.Fatalf("expected JSON error envelope, got %q (err=%v)", out.String(), decErr)
		}
	})
}
