<?php

declare(strict_types=1);

namespace App\Domains\HostingPlans\Enums;

enum PanelFeature: string
{
    case Domains = 'domains';
    case AtomicDeployment = 'atomic_deployment';
    case Ftp = 'ftp';
    case FileManager = 'file_manager';
    case Databases = 'databases';
    case Backups = 'backups';
    case Dns = 'dns';
    case Ssl = 'ssl';
    case PhpSettings = 'php_settings';
    case Waf = 'waf';
    case Mail = 'mail';

    /**
     * Sensible default feature flags for standard hosting packages.
     *
     * @return array<string, bool>
     */
    public static function defaults(): array
    {
        return [
            self::Domains->value => true,
            self::AtomicDeployment->value => true,
            self::Ftp->value => true,
            self::FileManager->value => true,
            self::Databases->value => true,
            self::Backups->value => true,
            self::Dns->value => false,
            self::Ssl->value => true,
            self::PhpSettings->value => true,
            self::Waf->value => true,
            self::Mail->value => true,
        ];
    }

    /**
     * Feature map with every PanelFeature enabled (e.g. Unlimited packages).
     *
     * @return array<string, bool>
     */
    public static function allEnabled(): array
    {
        $map = [];
        foreach (self::cases() as $case) {
            $map[$case->value] = true;
        }

        return $map;
    }

    /**
     * Feature map with every PanelFeature disabled (fail-closed baseline).
     *
     * @return array<string, bool>
     */
    public static function allDisabled(): array
    {
        $map = [];
        foreach (self::cases() as $case) {
            $map[$case->value] = false;
        }

        return $map;
    }

    /**
     * OS-backed features requiring daemon reconciliation when revoked.
     *
     * Invariant: `Ftp` and `Mail` are OS-backed (revocation suspends accounts and terminates
     * active Pure-FTPd / Dovecot sessions). `Databases` is intentionally panel-management-only
     * revocation so editing a hosting plan does not break live tenant web applications that
     * depend on existing MariaDB credentials.
     *
     * @return list<self>
     */
    public static function osBacked(): array
    {
        return [
            self::Ftp,
            self::Mail,
        ];
    }

    /**
     * Optional on-demand module key required for this feature to function, or null for core features.
     */
    public function requiredModule(): ?string
    {
        return match ($this) {
            self::Ftp => 'ftp',
            self::Dns => 'dns',
            self::Mail => 'mail_core',
            self::Waf => 'modsecurity',
            default => null,
        };
    }

    /**
     * Normalize an arbitrary input array into a strict array<string, bool> map
     * containing only canonical PanelFeature keys.
     *
     * @param  array<string, mixed>|null  $features
     * @param  array<string, bool>|null  $fallback
     * @return array<string, bool>
     */
    public static function normalize(?array $features, ?array $fallback = null): array
    {
        $base = $fallback ?? self::defaults();
        $normalized = [];

        foreach (self::cases() as $case) {
            $key = $case->value;
            if ($features !== null && array_key_exists($key, $features)) {
                $normalized[$key] = filter_var($features[$key], FILTER_VALIDATE_BOOLEAN);
            } else {
                $normalized[$key] = (bool) ($base[$key] ?? false);
            }
        }

        return $normalized;
    }

    public function label(): string
    {
        return match ($this) {
            self::Domains => 'Domains & Subdomains',
            self::AtomicDeployment => 'Atomic Deployment',
            self::Ftp => 'FTP Accounts',
            self::FileManager => 'File Manager',
            self::Databases => 'MySQL Databases',
            self::Backups => 'Backups & Snapshots',
            self::Dns => 'DNS Management',
            self::Ssl => 'SSL Certificates',
            self::PhpSettings => 'PHP Settings',
            self::Waf => 'Per-Domain WAF',
            self::Mail => 'Mail Accounts',
        };
    }

    /**
     * Structured metadata list for UI forms.
     *
     * @return list<array{key: string, label: string, os_backed: bool, default: bool, required_module: ?string}>
     */
    public static function catalog(): array
    {
        $defaults = self::defaults();
        $osBacked = self::osBacked();

        return array_map(
            static fn (self $case): array => [
                'key' => $case->value,
                'label' => $case->label(),
                'os_backed' => in_array($case, $osBacked, true),
                'default' => $defaults[$case->value] ?? false,
                'required_module' => $case->requiredModule(),
            ],
            self::cases(),
        );
    }
}
