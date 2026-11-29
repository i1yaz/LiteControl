<?php

declare(strict_types=1);

namespace App\Domains\HostingPlans\Enums;

enum PanelFeature: string
{
    case Domains = 'domains';
    case AtomicDeployment = 'atomic_deployment';
    case SshAccess = 'ssh_access';
    case WebTerminal = 'web_terminal';
    case Ftp = 'ftp';
    case FileManager = 'file_manager';
    case Databases = 'databases';
    case Backups = 'backups';
    case Dns = 'dns';
    case Cron = 'cron';
    case Ssl = 'ssl';
    case PhpSettings = 'php_settings';
    case Waf = 'waf';
    case Mail = 'mail';
    case Smtp = 'smtp';
    case ApiTokens = 'api_tokens';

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
            self::SshAccess->value => false,
            self::WebTerminal->value => false,
            self::Ftp->value => true,
            self::FileManager->value => true,
            self::Databases->value => true,
            self::Backups->value => true,
            self::Dns->value => false,
            self::Cron->value => true,
            self::Ssl->value => true,
            self::PhpSettings->value => true,
            self::Waf->value => true,
            self::Mail->value => true,
            self::Smtp->value => true,
            self::ApiTokens->value => false,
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
     * @return list<self>
     */
    public static function osBacked(): array
    {
        return [
            self::SshAccess,
            self::Ftp,
            self::Cron,
        ];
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
            self::SshAccess => 'SSH Access',
            self::WebTerminal => 'Web Terminal',
            self::Ftp => 'FTP Accounts',
            self::FileManager => 'File Manager',
            self::Databases => 'MySQL Databases',
            self::Backups => 'Backups & Snapshots',
            self::Dns => 'DNS Management',
            self::Cron => 'Cron Jobs',
            self::Ssl => 'SSL Certificates',
            self::PhpSettings => 'PHP Settings',
            self::Waf => 'Per-Domain WAF',
            self::Mail => 'Mail Accounts',
            self::Smtp => 'SMTP Relay / Outbound',
            self::ApiTokens => 'API Tokens',
        };
    }

    /**
     * Structured metadata list for UI forms.
     *
     * @return list<array{key: string, label: string, os_backed: bool, default: bool}>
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
            ],
            self::cases(),
        );
    }
}
