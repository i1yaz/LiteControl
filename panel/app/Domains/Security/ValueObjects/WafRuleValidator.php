<?php

declare(strict_types=1);

namespace App\Domains\Security\ValueObjects;

use InvalidArgumentException;

/**
 * Engine-agnostic WAF validation & rule-hierarchy guardrails.
 * Mirrors cli/internal/waf/validate.go so invalid inputs are rejected
 * fail-fast before persisting to DB or invoking lc-cli.
 */
final class WafRuleValidator
{
    public const MIN_RULE_ID = 100000;

    public const MAX_RULE_ID = 999999;

    public const PROTECTED_SETUP_RULE_MIN = 900000;

    public const PROTECTED_SETUP_RULE_MAX = 901999;

    /** @var list<int> */
    public const PROTECTED_CORE_RULE_IDS = [949110, 959100, 980130, 980140];

    public const MIN_URI_EXCLUSION_MODSEC_ID = 1000000;

    public const MAX_URI_EXCLUSION_MODSEC_ID = 1999999;

    public const MAX_URI_PREFIX_LENGTH = 256;

    public const MAX_REASON_LENGTH = 255;

    public const MIN_REQUEST_BODY_LIMIT = 131072; // 128 KiB

    public const MAX_REQUEST_BODY_LIMIT = 104857600; // 100 MiB

    public const MIN_REQUEST_BODY_NO_FILES_LIMIT = 65536; // 64 KiB

    public const MAX_REQUEST_BODY_NO_FILES_LIMIT = 16777216; // 16 MiB

    public static function assertValidRuleId(int $ruleId): void
    {
        if ($ruleId < self::MIN_RULE_ID || $ruleId > self::MAX_RULE_ID) {
            throw new InvalidArgumentException(
                sprintf('Invalid rule_id %d: must be between %d and %d.', $ruleId, self::MIN_RULE_ID, self::MAX_RULE_ID)
            );
        }

        if ($ruleId >= self::PROTECTED_SETUP_RULE_MIN && $ruleId <= self::PROTECTED_SETUP_RULE_MAX) {
            throw new InvalidArgumentException(
                sprintf('Protected rule_id %d: OWASP CRS setup and initialization rules (%d-%d) cannot be excluded.', $ruleId, self::PROTECTED_SETUP_RULE_MIN, self::PROTECTED_SETUP_RULE_MAX)
            );
        }

        if (in_array($ruleId, self::PROTECTED_CORE_RULE_IDS, true)) {
            throw new InvalidArgumentException(
                sprintf('Protected rule_id %d: core anomaly evaluation and blocking rules cannot be excluded.', $ruleId)
            );
        }
    }

    public static function assertValidModSecExclusionId(int $modsecRuleId): void
    {
        if ($modsecRuleId < self::MIN_URI_EXCLUSION_MODSEC_ID || $modsecRuleId > self::MAX_URI_EXCLUSION_MODSEC_ID) {
            throw new InvalidArgumentException(
                sprintf(
                    'Invalid modsec_rule_id %d: must be in LiteControl private range %d-%d.',
                    $modsecRuleId,
                    self::MIN_URI_EXCLUSION_MODSEC_ID,
                    self::MAX_URI_EXCLUSION_MODSEC_ID
                )
            );
        }
    }

    public static function assertValidDetectionParanoiaLevel(int $paranoiaLevel, int $detectionParanoiaLevel): void
    {
        if ($paranoiaLevel < 1 || $paranoiaLevel > 4) {
            throw new InvalidArgumentException("Invalid paranoia_level {$paranoiaLevel}: must be between 1 and 4.");
        }

        if ($detectionParanoiaLevel === 0) {
            return;
        }

        if ($detectionParanoiaLevel < 1 || $detectionParanoiaLevel > 4) {
            throw new InvalidArgumentException("Invalid detection_paranoia_level {$detectionParanoiaLevel}: must be 0 or between 1 and 4.");
        }

        if ($detectionParanoiaLevel < $paranoiaLevel) {
            throw new InvalidArgumentException(
                "Invalid detection_paranoia_level {$detectionParanoiaLevel}: must be 0 or >= paranoia_level ({$paranoiaLevel})."
            );
        }
    }

    public static function assertValidBodyLimits(int $requestBodyLimit, int $requestBodyNoFilesLimit): void
    {
        if ($requestBodyLimit < self::MIN_REQUEST_BODY_LIMIT || $requestBodyLimit > self::MAX_REQUEST_BODY_LIMIT) {
            throw new InvalidArgumentException(
                sprintf('Invalid request_body_limit %d: must be between %d and %d bytes.', $requestBodyLimit, self::MIN_REQUEST_BODY_LIMIT, self::MAX_REQUEST_BODY_LIMIT)
            );
        }

        if ($requestBodyNoFilesLimit < self::MIN_REQUEST_BODY_NO_FILES_LIMIT || $requestBodyNoFilesLimit > self::MAX_REQUEST_BODY_NO_FILES_LIMIT) {
            throw new InvalidArgumentException(
                sprintf('Invalid request_body_no_files_limit %d: must be between %d and %d bytes.', $requestBodyNoFilesLimit, self::MIN_REQUEST_BODY_NO_FILES_LIMIT, self::MAX_REQUEST_BODY_NO_FILES_LIMIT)
            );
        }

        if ($requestBodyNoFilesLimit > $requestBodyLimit) {
            throw new InvalidArgumentException(
                sprintf('Invalid request_body_no_files_limit %d: cannot exceed request_body_limit %d.', $requestBodyNoFilesLimit, $requestBodyLimit)
            );
        }
    }

    public static function assertValidUriPrefix(string $prefix): void
    {
        if ($prefix === '' || ! str_starts_with($prefix, '/')) {
            throw new InvalidArgumentException("Invalid uri_prefix '{$prefix}': must start with '/'.");
        }

        if (strlen($prefix) > self::MAX_URI_PREFIX_LENGTH) {
            throw new InvalidArgumentException(
                sprintf('Invalid uri_prefix: exceeds max length of %d characters.', self::MAX_URI_PREFIX_LENGTH)
            );
        }

        if (str_contains($prefix, '..')) {
            throw new InvalidArgumentException("Invalid uri_prefix '{$prefix}': path traversal ('..') is not allowed.");
        }

        $len = strlen($prefix);
        for ($i = 0; $i < $len; $i++) {
            $ord = ord($prefix[$i]);
            if ($ord <= 0x20 || $ord >= 0x7F) {
                throw new InvalidArgumentException("Invalid uri_prefix '{$prefix}': contains whitespace or non-ASCII/control character.");
            }
            if (in_array($prefix[$i], ['"', "'", '`', '\\', ';'], true)) {
                throw new InvalidArgumentException("Invalid uri_prefix '{$prefix}': contains forbidden character '{$prefix[$i]}'.");
            }
        }
    }

    public static function assertValidDomainName(string $domain): void
    {
        if ($domain === '' || strlen($domain) > 253) {
            throw new InvalidArgumentException("Invalid domain '{$domain}'.");
        }

        if ($domain !== strtolower($domain)) {
            throw new InvalidArgumentException("Invalid domain '{$domain}': must be lowercase.");
        }

        if (str_contains($domain, '..') || preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/', $domain) !== 1) {
            throw new InvalidArgumentException("Invalid domain '{$domain}': must be a valid FQDN.");
        }
    }

    public static function assertValidReason(?string $reason): void
    {
        if ($reason === null || $reason === '') {
            return;
        }

        if (strlen($reason) > self::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException(
                sprintf('Invalid reason: exceeds max length of %d characters.', self::MAX_REASON_LENGTH)
            );
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new InvalidArgumentException('Invalid reason: contains control character or newline.');
        }
    }
}
