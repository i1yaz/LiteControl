<?php

declare(strict_types=1);

namespace App\Domains\Identity\Acl\Enums;

enum TeamRole: string
{
    case Administrator = 'administrator';
    case Web = 'web';
    case Database = 'database';
    case Email = 'email';

    public function label(): string
    {
        return match ($this) {
            self::Administrator => 'Administrator',
            self::Web => 'Web',
            self::Database => 'Database',
            self::Email => 'Email',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Administrator => 'Full scoped access to all hosting modules (domains, deployments, files, FTP, databases, backups, email, SSL/WAF).',
            self::Web => 'Manage domains, subdomains, aliases, deployments, Git providers, FTP, File Manager, SSL, WAF, and PHP settings.',
            self::Database => 'Manage MySQL databases and database users.',
            self::Email => 'Manage mail domains, email accounts, forwarders, DKIM, and spam filter.',
        };
    }

    /**
     * @return list<TeamPermission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Administrator => [
                TeamPermission::DomainsManage,
                TeamPermission::DeploymentsManage,
                TeamPermission::FilesManage,
                TeamPermission::FtpManage,
                TeamPermission::DatabasesManage,
                TeamPermission::BackupsManage,
                TeamPermission::MailManage,
                TeamPermission::SecurityManage,
            ],
            self::Web => [
                TeamPermission::DomainsManage,
                TeamPermission::DeploymentsManage,
                TeamPermission::FilesManage,
                TeamPermission::FtpManage,
                TeamPermission::SecurityManage,
            ],
            self::Database => [
                TeamPermission::DatabasesManage,
            ],
            self::Email => [
                TeamPermission::MailManage,
            ],
        };
    }

    public function hasPermission(TeamPermission $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }

    /**
     * @return list<array{value: string, label: string, description: string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $role): array => [
                'value' => $role->value,
                'label' => $role->label(),
                'description' => $role->description(),
            ],
            self::cases(),
        );
    }
}
