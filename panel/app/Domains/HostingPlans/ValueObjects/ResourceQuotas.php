<?php

namespace App\Domains\HostingPlans\ValueObjects;

use InvalidArgumentException;

/**
 * Immutable numeric quota specification for a hosting package.
 *
 * Unlimited sentinel invariant: `0` (`self::UNLIMITED`) denotes unlimited across all quota
 * columns (`disk_quota_mb`, `bandwidth_mb`, and `max_*`), matching unsigned DB columns,
 * `DatabaseSeeder`, `QuotaGate`, and `ResellerPoolGate`. Feature-level disabling is enforced
 * via `PanelFeature` flags in `packages.features` rather than numeric zero limits.
 */
final readonly class ResourceQuotas
{
    public const UNLIMITED = 0;

    public const MIN_DISK_QUOTA_MB = 100;

    public const MAX_DISK_QUOTA_MB = 1048576;

    public const MIN_BANDWIDTH_MB = 100;

    public const MAX_BANDWIDTH_MB = 10485760;

    public const MAX_RESOURCE_COUNT = 1000;

    public function __construct(
        public int $diskQuotaMb,
        public int $bandwidthMb,
        public int $maxDomains,
        public int $maxSubdomains,
        public int $maxDatabases,
        public int $maxFtpAccounts,
        public int $maxEmailAccounts,
    ) {
        $this->assertUnlimitedOrRange($diskQuotaMb, self::MIN_DISK_QUOTA_MB, self::MAX_DISK_QUOTA_MB, 'disk_quota_mb');
        $this->assertUnlimitedOrRange($bandwidthMb, self::MIN_BANDWIDTH_MB, self::MAX_BANDWIDTH_MB, 'bandwidth_mb');
        $this->assertRange($maxDomains, self::UNLIMITED, self::MAX_RESOURCE_COUNT, 'max_domains');
        $this->assertRange($maxSubdomains, self::UNLIMITED, self::MAX_RESOURCE_COUNT, 'max_subdomains');
        $this->assertRange($maxDatabases, self::UNLIMITED, self::MAX_RESOURCE_COUNT, 'max_databases');
        $this->assertRange($maxFtpAccounts, self::UNLIMITED, self::MAX_RESOURCE_COUNT, 'max_ftp_accounts');
        $this->assertRange($maxEmailAccounts, self::UNLIMITED, self::MAX_RESOURCE_COUNT, 'max_email_accounts');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            diskQuotaMb: (int) ($data['disk_quota_mb'] ?? 0),
            bandwidthMb: (int) ($data['bandwidth_mb'] ?? 0),
            maxDomains: (int) ($data['max_domains'] ?? 0),
            maxSubdomains: (int) ($data['max_subdomains'] ?? 0),
            maxDatabases: (int) ($data['max_databases'] ?? 0),
            maxFtpAccounts: (int) ($data['max_ftp_accounts'] ?? 0),
            maxEmailAccounts: (int) ($data['max_email_accounts'] ?? 0),
        );
    }

    /**
     * @return array<string, int>
     */
    public function toArray(): array
    {
        return [
            'disk_quota_mb' => $this->diskQuotaMb,
            'bandwidth_mb' => $this->bandwidthMb,
            'max_domains' => $this->maxDomains,
            'max_subdomains' => $this->maxSubdomains,
            'max_databases' => $this->maxDatabases,
            'max_ftp_accounts' => $this->maxFtpAccounts,
            'max_email_accounts' => $this->maxEmailAccounts,
        ];
    }

    private function assertUnlimitedOrRange(int $value, int $min, int $max, string $field): void
    {
        if ($value === self::UNLIMITED) {
            return;
        }

        if ($value < $min || $value > $max) {
            throw new InvalidArgumentException("{$field} must be 0 (unlimited) or between {$min} and {$max}.");
        }
    }

    private function assertRange(int $value, int $min, int $max, string $field): void
    {
        if ($value < $min || $value > $max) {
            throw new InvalidArgumentException("{$field} must be between {$min} and {$max}.");
        }
    }
}
