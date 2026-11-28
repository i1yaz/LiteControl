package waf

import (
	"bufio"
	"encoding/json"
	"fmt"
	"os"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"
)

const (
	defaultAuditLimit = 50
	maxAuditLimit     = 500
	redactedToken     = "[REDACTED]"
)

var (
	sensitiveHeaders = map[string]struct{}{
		"authorization":       {},
		"proxy-authorization": {},
		"cookie":              {},
		"set-cookie":          {},
		"x-api-key":           {},
		"x-auth-token":        {},
		"x-csrf-token":        {},
		"x-xsrf-token":        {},
	}

	// Scrub sensitive query/body key=value pairs (password, token, secret, csrf, api_key, etc.).
	sensitiveParamRegex = regexp.MustCompile(`(?i)\b(password|passwd|pwd|token|access_token|refresh_token|secret|api_key|apikey|csrf|_token|session|sid)\s*([=:])\s*([^\s&;,\"'\)]+)`)
	bearerRegex         = regexp.MustCompile(`(?i)(Bearer|Basic)\s+[A-Za-z0-9._~+/=-]+`)

	// ModSecurity serial audit boundary: --<txid>-<section>-- (v2) or ---<txid>---<section>-- (libmodsecurity v3)
	serialBoundaryRegex = regexp.MustCompile(`^-{2,3}([A-Za-z0-9_-]+)-{1,3}([A-Z])--$`)
	// Section A line: [29/Nov/2026:01:12:34 +0000] <unique_id> <client_ip> <client_port> <server_ip> <server_port>
	serialSectionARegex = regexp.MustCompile(`^\[([^\]]+)\]\s+(\S+)\s+(\S+)\s+\d+\s+\S+\s+\d+`)
	// Section H rule attributes
	ruleIDRegex       = regexp.MustCompile(`\[id "(\d+)"\]`)
	ruleMsgRegex      = regexp.MustCompile(`\[msg "([^"]*)"\]`)
	ruleTagRegex      = regexp.MustCompile(`\[tag "([^"]*)"\]`)
	anomalyScoreRegex = regexp.MustCompile(`(?i)Total Score:\s*(\d+)`)
	httpStatusRegex   = regexp.MustCompile(`^HTTP/\S+\s+(\d{3})`)
)

// QueryAuditLogFile reads a ModSecurity audit log (JSON lines or Serial format),
// redacts sensitive headers/fields, filters by AuditQueryFilter, and returns normalized AuditHits.
func QueryAuditLogFile(path string, filter AuditQueryFilter) ([]AuditHit, error) {
	f, err := os.Open(path)
	if err != nil {
		if os.IsNotExist(err) {
			return []AuditHit{}, nil
		}
		return nil, fmt.Errorf("open audit log %s: %w", path, err)
	}
	defer f.Close()

	var allHits []AuditHit

	scanner := bufio.NewScanner(f)
	// Support large audit lines (up to 2 MiB) safely.
	scanner.Buffer(make([]byte, 64*1024), 2*1024*1024)

	var serialLines []string
	inSerialTx := false

	for scanner.Scan() {
		line := scanner.Text()
		trimmed := strings.TrimSpace(line)

		if !inSerialTx && strings.HasPrefix(trimmed, "{") {
			if hit, ok := parseJSONAuditLine(trimmed); ok {
				allHits = append(allHits, hit)
			}
			continue
		}

		if m := serialBoundaryRegex.FindStringSubmatch(trimmed); len(m) == 3 {
			section := m[2]
			if section == "A" {
				if len(serialLines) > 0 {
					if hit, ok := parseSerialTransaction(serialLines); ok {
						allHits = append(allHits, hit)
					}
				}
				serialLines = []string{line}
				inSerialTx = true
				continue
			}
			if inSerialTx {
				serialLines = append(serialLines, line)
				if section == "Z" {
					if hit, ok := parseSerialTransaction(serialLines); ok {
						allHits = append(allHits, hit)
					}
					serialLines = nil
					inSerialTx = false
				}
				continue
			}
		}

		if inSerialTx {
			serialLines = append(serialLines, line)
		}
	}

	if err := scanner.Err(); err != nil {
		return nil, fmt.Errorf("read audit log %s: %w", path, err)
	}
	if len(serialLines) > 0 {
		if hit, ok := parseSerialTransaction(serialLines); ok {
			allHits = append(allHits, hit)
		}
	}

	return filterAndPaginateHits(allHits, filter), nil
}

// RedactSensitiveText scrubs sensitive headers, bearer tokens, and query/body credentials.
func RedactSensitiveText(input string) string {
	if input == "" {
		return ""
	}
	out := bearerRegex.ReplaceAllString(input, "$1 "+redactedToken)
	out = sensitiveParamRegex.ReplaceAllString(out, "$1$2"+redactedToken)
	return out
}

// RedactHeaderValue redacts sensitive HTTP headers by name.
func RedactHeaderValue(name, value string) string {
	if _, sensitive := sensitiveHeaders[strings.ToLower(strings.TrimSpace(name))]; sensitive {
		return redactedToken
	}
	return RedactSensitiveText(value)
}

type modsecJSONAudit struct {
	Transaction struct {
		ID        string `json:"id"`
		TimeStamp string `json:"time_stamp"`
		ClientIP  string `json:"client_ip"`
		Request   struct {
			Method  string            `json:"method"`
			URI     string            `json:"uri"`
			Headers map[string]string `json:"headers"`
		} `json:"request"`
		Response struct {
			HTTPCode int `json:"http_code"`
		} `json:"response"`
		Messages []struct {
			Message string `json:"message"`
			Details struct {
				RuleID string   `json:"ruleId"`
				Tags   []string `json:"tags"`
			} `json:"details"`
		} `json:"messages"`
	} `json:"transaction"`
}

func parseJSONAuditLine(line string) (AuditHit, bool) {
	var raw modsecJSONAudit
	if err := json.Unmarshal([]byte(line), &raw); err != nil {
		return AuditHit{}, false
	}
	tx := raw.Transaction
	if tx.ID == "" && tx.Request.URI == "" && len(tx.Messages) == 0 {
		return AuditHit{}, false
	}

	domain := ""
	var headerParts []string
	var headerKeys []string
	for k := range tx.Request.Headers {
		headerKeys = append(headerKeys, k)
	}
	sort.Strings(headerKeys)

	for _, k := range headerKeys {
		v := tx.Request.Headers[k]
		if strings.EqualFold(k, "Host") {
			domain = normalizeHostHeader(v)
		}
		headerParts = append(headerParts, fmt.Sprintf("%s: %s", k, RedactHeaderValue(k, v)))
	}

	var rules []AuditRuleMatch
	anomalyScore := 0
	denied := false
	for _, msg := range tx.Messages {
		id, _ := strconv.Atoi(strings.TrimSpace(msg.Details.RuleID))
		cleanMsg := RedactSensitiveText(msg.Message)
		if m := anomalyScoreRegex.FindStringSubmatch(msg.Message); len(m) == 2 {
			if sc, err := strconv.Atoi(m[1]); err == nil && sc > anomalyScore {
				anomalyScore = sc
			}
		}
		if strings.Contains(strings.ToLower(msg.Message), "access denied") {
			denied = true
		}
		tags := msg.Details.Tags
		if tags == nil {
			tags = []string{}
		}
		rules = append(rules, AuditRuleMatch{
			ID:      id,
			Message: cleanMsg,
			Tags:    tags,
		})
	}
	if rules == nil {
		rules = []AuditRuleMatch{}
	}

	action := "detected"
	if tx.Response.HTTPCode == 403 || tx.Response.HTTPCode == 406 || tx.Response.HTTPCode == 413 || denied {
		action = "blocked"
	}

	redactedURI := RedactSensitiveText(tx.Request.URI)
	summary := fmt.Sprintf("%s %s", tx.Request.Method, redactedURI)
	if len(headerParts) > 0 {
		summary += " | " + strings.Join(headerParts, "; ")
	}

	return AuditHit{
		ID:                     tx.ID,
		Timestamp:              normalizeAuditTimestamp(tx.TimeStamp),
		Domain:                 domain,
		ClientIP:               tx.ClientIP,
		Method:                 tx.Request.Method,
		URI:                    redactedURI,
		HTTPStatus:             tx.Response.HTTPCode,
		Action:                 action,
		AnomalyScore:           anomalyScore,
		Rules:                  rules,
		RedactedRequestSummary: summary,
	}, true
}

func parseSerialTransaction(lines []string) (AuditHit, bool) {
	sections := make(map[string][]string)
	current := ""
	txID := ""

	for _, line := range lines {
		trimmed := strings.TrimSpace(line)
		if m := serialBoundaryRegex.FindStringSubmatch(trimmed); len(m) == 3 {
			if txID == "" {
				txID = m[1]
			}
			current = m[2]
			continue
		}
		if current != "" {
			sections[current] = append(sections[current], line)
		}
	}

	if txID == "" && len(sections) == 0 {
		return AuditHit{}, false
	}

	hit := AuditHit{
		ID:    txID,
		Rules: []AuditRuleMatch{},
	}

	// Section A: timestamp + unique_id + client IP
	for _, l := range sections["A"] {
		if m := serialSectionARegex.FindStringSubmatch(strings.TrimSpace(l)); len(m) == 4 {
			hit.Timestamp = normalizeAuditTimestamp(m[1])
			if m[2] != "" {
				hit.ID = m[2]
			}
			hit.ClientIP = m[3]
			break
		}
	}

	// Section B: request line + headers
	var headerParts []string
	for idx, l := range sections["B"] {
		trimmed := strings.TrimSpace(l)
		if trimmed == "" {
			continue
		}
		if idx == 0 {
			parts := strings.Fields(trimmed)
			if len(parts) >= 2 {
				hit.Method = parts[0]
				hit.URI = RedactSensitiveText(parts[1])
			}
			continue
		}
		k, v, ok := strings.Cut(trimmed, ":")
		if !ok {
			continue
		}
		k = strings.TrimSpace(k)
		v = strings.TrimSpace(v)
		if strings.EqualFold(k, "Host") {
			hit.Domain = normalizeHostHeader(v)
		}
		headerParts = append(headerParts, fmt.Sprintf("%s: %s", k, RedactHeaderValue(k, v)))
	}

	// Section F: response status
	for _, l := range sections["F"] {
		if m := httpStatusRegex.FindStringSubmatch(strings.TrimSpace(l)); len(m) == 2 {
			hit.HTTPStatus, _ = strconv.Atoi(m[1])
			break
		}
	}

	// Section H: audit trailer / matched rules (supports both ModSecurity v2 "Message:" and libmodsecurity v3 "ModSecurity:")
	denied := false
	for _, l := range sections["H"] {
		trimmed := strings.TrimSpace(l)
		if !strings.HasPrefix(trimmed, "Message:") && !strings.HasPrefix(trimmed, "ModSecurity:") {
			continue
		}
		if strings.Contains(strings.ToLower(trimmed), "access denied") {
			denied = true
		}
		if m := anomalyScoreRegex.FindStringSubmatch(trimmed); len(m) == 2 {
			if sc, err := strconv.Atoi(m[1]); err == nil && sc > hit.AnomalyScore {
				hit.AnomalyScore = sc
			}
		}

		ruleID := 0
		if m := ruleIDRegex.FindStringSubmatch(trimmed); len(m) == 2 {
			ruleID, _ = strconv.Atoi(m[1])
		}
		msg := ""
		if m := ruleMsgRegex.FindStringSubmatch(trimmed); len(m) == 2 {
			msg = RedactSensitiveText(m[1])
		} else {
			msg = RedactSensitiveText(strings.TrimPrefix(trimmed, "Message: "))
		}
		var tags []string
		for _, tm := range ruleTagRegex.FindAllStringSubmatch(trimmed, -1) {
			if len(tm) == 2 {
				tags = append(tags, tm[1])
			}
		}
		if tags == nil {
			tags = []string{}
		}
		if ruleID > 0 || msg != "" {
			hit.Rules = append(hit.Rules, AuditRuleMatch{
				ID:      ruleID,
				Message: msg,
				Tags:    tags,
			})
		}
	}

	hit.Action = "detected"
	if hit.HTTPStatus == 403 || hit.HTTPStatus == 406 || hit.HTTPStatus == 413 || denied {
		hit.Action = "blocked"
	}

	summary := strings.TrimSpace(fmt.Sprintf("%s %s", hit.Method, hit.URI))
	if len(headerParts) > 0 {
		summary += " | " + strings.Join(headerParts, "; ")
	}
	hit.RedactedRequestSummary = summary

	return hit, true
}

func normalizeHostHeader(host string) string {
	host = strings.ToLower(strings.TrimSpace(host))
	if idx := strings.Index(host, ":"); idx != -1 {
		host = host[:idx]
	}
	return host
}

func normalizeAuditTimestamp(ts string) string {
	ts = strings.TrimSpace(ts)
	if ts == "" {
		return ""
	}
	layouts := []string{
		time.RFC3339,
		"02/Jan/2006:15:04:05 -0700",
		"Mon Jan 02 15:04:05 2006",
		"Mon Jan _2 15:04:05 2006",
	}
	for _, layout := range layouts {
		if parsed, err := time.Parse(layout, ts); err == nil {
			return parsed.UTC().Format(time.RFC3339)
		}
	}
	return ts
}

func filterAndPaginateHits(hits []AuditHit, filter AuditQueryFilter) []AuditHit {
	var sinceTime, untilTime time.Time
	hasSince := false
	hasUntil := false
	if filter.Since != "" {
		if t, err := time.Parse(time.RFC3339, filter.Since); err == nil {
			sinceTime = t
			hasSince = true
		}
	}
	if filter.Until != "" {
		if t, err := time.Parse(time.RFC3339, filter.Until); err == nil {
			untilTime = t
			hasUntil = true
		}
	}

	domainFilter := strings.ToLower(strings.TrimSpace(filter.Domain))
	ipFilter := strings.TrimSpace(filter.ClientIP)
	actionFilter := strings.ToLower(strings.TrimSpace(filter.Action))

	var matched []AuditHit
	for _, h := range hits {
		if domainFilter != "" && strings.ToLower(h.Domain) != domainFilter {
			continue
		}
		if ipFilter != "" && h.ClientIP != ipFilter {
			continue
		}
		if actionFilter != "" && strings.ToLower(h.Action) != actionFilter {
			continue
		}
		if filter.RuleID > 0 {
			found := false
			for _, r := range h.Rules {
				if r.ID == filter.RuleID {
					found = true
					break
				}
			}
			if !found {
				continue
			}
		}
		if hasSince || hasUntil {
			if t, err := time.Parse(time.RFC3339, h.Timestamp); err == nil {
				if hasSince && t.Before(sinceTime) {
					continue
				}
				if hasUntil && t.After(untilTime) {
					continue
				}
			}
		}
		matched = append(matched, h)
	}

	// Sort newest first.
	sort.SliceStable(matched, func(i, j int) bool {
		return matched[i].Timestamp > matched[j].Timestamp
	})

	offset := filter.Offset
	if offset < 0 {
		offset = 0
	}
	if offset >= len(matched) {
		return []AuditHit{}
	}

	limit := filter.Limit
	if limit <= 0 {
		limit = defaultAuditLimit
	}
	if limit > maxAuditLimit {
		limit = maxAuditLimit
	}

	end := offset + limit
	if end > len(matched) {
		end = len(matched)
	}
	return matched[offset:end]
}
