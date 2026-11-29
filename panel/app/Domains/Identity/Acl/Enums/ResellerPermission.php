<?php

declare(strict_types=1);

namespace App\Domains\Identity\Acl\Enums;

enum ResellerPermission: string
{
    // Users
    case UsersView = 'users.view';
    case UsersCreate = 'users.create';
    case UsersUpdate = 'users.update';
    case UsersSuspend = 'users.suspend';
    case UsersDelete = 'users.delete';
    case UsersImpersonate = 'users.impersonate';

    // Domains
    case DomainsCreate = 'domains.create';
    case DomainsUpdate = 'domains.update';
    case DomainsDelete = 'domains.delete';
    case DomainsDeploy = 'domains.deploy';

    // Packages
    case PackagesManage = 'packages.manage';
    case PackagesAssign = 'packages.assign';

    // Services
    case DatabasesManage = 'databases.manage';
    case BackupsManage = 'backups.manage';
    case MailManage = 'mail.manage';
    case DnsManage = 'dns.manage';

    public function label(): string
    {
        return match ($this) {
            self::UsersView => 'View Child Users',
            self::UsersCreate => 'Create Child Users',
            self::UsersUpdate => 'Update Child Users',
            self::UsersSuspend => 'Suspend / Unsuspend Child Users',
            self::UsersDelete => 'Delete Child Users',
            self::UsersImpersonate => 'Impersonate Child Users',
            self::DomainsCreate => 'Create Domains for Child Users',
            self::DomainsUpdate => 'Update Child Domains',
            self::DomainsDelete => 'Delete Child Domains',
            self::DomainsDeploy => 'Manage & Trigger Child Deployments',
            self::PackagesManage => 'Create & Manage Reseller Packages',
            self::PackagesAssign => 'Assign Packages to Child Users',
            self::DatabasesManage => 'Manage Child Databases',
            self::BackupsManage => 'Manage Child Backups',
            self::MailManage => 'Manage Child Mail Services',
            self::DnsManage => 'Manage Child DNS Zones',
        };
    }

    public function group(): string
    {
        return match ($this) {
            self::UsersView,
            self::UsersCreate,
            self::UsersUpdate,
            self::UsersSuspend,
            self::UsersDelete,
            self::UsersImpersonate => 'Users',
            self::DomainsCreate,
            self::DomainsUpdate,
            self::DomainsDelete,
            self::DomainsDeploy => 'Domains',
            self::PackagesManage,
            self::PackagesAssign => 'Packages',
            self::DatabasesManage,
            self::BackupsManage,
            self::MailManage,
            self::DnsManage => 'Services',
        };
    }

    /**
     * @return list<string>
     */
    public static function basicPreset(): array
    {
        return [
            self::UsersView->value,
            self::UsersCreate->value,
            self::UsersUpdate->value,
            self::UsersSuspend->value,
            self::UsersDelete->value,
            self::DomainsCreate->value,
            self::DomainsUpdate->value,
            self::DomainsDelete->value,
            self::PackagesAssign->value,
            self::DatabasesManage->value,
            self::BackupsManage->value,
            self::MailManage->value,
            self::DnsManage->value,
        ];
    }

    /**
     * @return list<string>
     */
    public static function agencyFullPreset(): array
    {
        return array_map(
            static fn (self $case): string => $case->value,
            self::cases(),
        );
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $case): string => $case->value,
            self::cases(),
        );
    }

    /**
     * @return list<array{key: string, label: string, group: string}>
     */
    public static function catalog(): array
    {
        return array_map(
            static fn (self $case): array => [
                'key' => $case->value,
                'label' => $case->label(),
                'group' => $case->group(),
            ],
            self::cases(),
        );
    }
}
