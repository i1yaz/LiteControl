<?php

declare(strict_types=1);

namespace App\Domains\HostingPlans\Services;

use App\Domains\Database\Models\Database;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\Identity\Models\User;
use App\Domains\Mail\Models\MailAccount;
use App\Domains\Mail\Models\MailDomain;
use App\Domains\Shared\ValueObjects\TenantContext;
use App\Domains\WebServer\Models\Domain;
use App\Domains\WebServer\Models\FtpAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class QuotaGate
{
    public const RESOURCE_DOMAINS = 'domains';

    public const RESOURCE_SUBDOMAINS = 'subdomains';

    public const RESOURCE_DATABASES = 'databases';

    public const RESOURCE_FTP_ACCOUNTS = 'ftp_accounts';

    public const RESOURCE_EMAIL_ACCOUNTS = 'email_accounts';

    /**
     * Provisioning/teardown states excluded from active quota counts.
     *
     * @var list<string>
     */
    public const EXCLUDED_STATUSES = ['failed', 'deleting'];

    /**
     * Map of canonical resource types to Package column, human label, and default validation error key.
     *
     * @var array<string, array{column: string, label: string, field: string}>
     */
    private const RESOURCE_MAP = [
        self::RESOURCE_DOMAINS => [
            'column' => 'max_domains',
            'label' => 'domains',
            'field' => 'domain',
        ],
        self::RESOURCE_SUBDOMAINS => [
            'column' => 'max_subdomains',
            'label' => 'subdomains',
            'field' => 'subdomain_prefix',
        ],
        self::RESOURCE_DATABASES => [
            'column' => 'max_databases',
            'label' => 'databases',
            'field' => 'db_name',
        ],
        self::RESOURCE_FTP_ACCOUNTS => [
            'column' => 'max_ftp_accounts',
            'label' => 'FTP accounts',
            'field' => 'username',
        ],
        self::RESOURCE_EMAIL_ACCOUNTS => [
            'column' => 'max_email_accounts',
            'label' => 'email accounts',
            'field' => 'email',
        ],
    ];

    /**
     * Enforce numeric creation quota against $context->owner.
     *
     * Unlimited sentinel invariant: `null` or `<= 0` (canonical `0`, matching unsigned package
     * columns, `ResourceQuotas::UNLIMITED`, `ResellerPoolGate`, and `DatabaseSeeder`) denotes
     * unlimited. Feature-level disabling (zero allowed) is enforced via `FeatureGate` / `PanelFeature`.
     *
     * Downgrade-safe: invoke ONLY on creation/provisioning paths so over-quota accounts
     * can still view, edit, and delete existing resources.
     *
     * @throws ValidationException
     */
    public function assertCanCreate(
        TenantContext $context,
        string $resourceType,
        int $currentActiveCount,
        ?string $errorField = null,
        bool $allowAdminOverride = true,
    ): void {
        if (! isset(self::RESOURCE_MAP[$resourceType])) {
            throw new InvalidArgumentException("Unknown quota resource type: {$resourceType}");
        }

        // Admin-owned accounts are never blocked by missing/limited package quotas.
        if ($context->owner->isAdmin()) {
            return;
        }

        $meta = self::RESOURCE_MAP[$resourceType];
        $field = $errorField ?? $meta['field'];

        $package = $this->resolvePackage($context->owner);
        if (! $package instanceof Package) {
            if ($context->actor->isAdmin() && $allowAdminOverride) {
                Log::warning('Admin quota override applied (owner has no package).', [
                    'admin_quota_override' => true,
                    'resource' => $resourceType,
                    'actor_id' => $context->actor->id,
                    'owner_id' => $context->owner->id,
                ]);

                return;
            }

            throw ValidationException::withMessages([
                $field => 'No hosting package is assigned to this account.',
            ]);
        }

        $rawLimit = $package->{$meta['column']};

        // null or <= 0 (canonical 0) denotes unlimited.
        if ($rawLimit === null || (int) $rawLimit <= 0) {
            return;
        }

        $limit = (int) $rawLimit;

        if ($currentActiveCount >= $limit) {
            if ($context->actor->isAdmin() && $allowAdminOverride) {
                Log::warning('Admin quota override applied.', [
                    'admin_quota_override' => true,
                    'resource' => $resourceType,
                    'current_count' => $currentActiveCount,
                    'limit' => $limit,
                    'actor_id' => $context->actor->id,
                    'owner_id' => $context->owner->id,
                ]);

                return;
            }

            throw ValidationException::withMessages([
                $field => "Package limit reached: your package allows up to {$limit} {$meta['label']}.",
            ]);
        }
    }

    /**
     * Atomically serialize resource creation per tenant owner:
     * opens a DB transaction, acquires a row-level lock on the owner's User row,
     * re-counts active resources inside the lock, enforces `assertCanCreate()`,
     * and invokes `$callback` so the DB row is inserted before releasing the lock.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @throws ValidationException
     */
    public function withOwnerQuotaLock(
        TenantContext $context,
        string $resourceType,
        callable $callback,
        ?string $errorField = null,
        bool $allowAdminOverride = true,
    ): mixed {
        if (! isset(self::RESOURCE_MAP[$resourceType])) {
            throw new InvalidArgumentException("Unknown quota resource type: {$resourceType}");
        }

        return DB::transaction(function () use ($context, $resourceType, $callback, $errorField, $allowAdminOverride) {
            User::query()->whereKey($context->owner->getKey())->lockForUpdate()->first();

            $currentActiveCount = $this->activeCount($context->owner, $resourceType);

            $this->assertCanCreate(
                context: $context,
                resourceType: $resourceType,
                currentActiveCount: $currentActiveCount,
                errorField: $errorField,
                allowAdminOverride: $allowAdminOverride,
            );

            return $callback();
        });
    }

    public function activeCount(User $owner, string $resourceType): int
    {
        return match ($resourceType) {
            self::RESOURCE_DOMAINS => $this->activeDomainCount($owner),
            self::RESOURCE_SUBDOMAINS => $this->activeSubdomainCount($owner),
            self::RESOURCE_DATABASES => $this->activeDatabaseCount($owner),
            self::RESOURCE_FTP_ACCOUNTS => $this->activeFtpAccountCount($owner),
            self::RESOURCE_EMAIL_ACCOUNTS => $this->activeMailAccountCount($owner),
            default => throw new InvalidArgumentException("Unknown quota resource type: {$resourceType}"),
        };
    }

    public function activeDomainCount(User $owner): int
    {
        return Domain::query()
            ->where('user_id', $owner->id)
            ->where('type', '!=', 'subdomain')
            ->where(function ($query): void {
                $query->whereNull('status')
                    ->orWhereNotIn('status', self::EXCLUDED_STATUSES);
            })
            ->count();
    }

    public function activeSubdomainCount(User $owner): int
    {
        return Domain::query()
            ->where('user_id', $owner->id)
            ->where('type', 'subdomain')
            ->where(function ($query): void {
                $query->whereNull('status')
                    ->orWhereNotIn('status', self::EXCLUDED_STATUSES);
            })
            ->count();
    }

    public function activeDatabaseCount(User $owner): int
    {
        return Database::query()
            ->where('user_id', $owner->id)
            ->count();
    }

    public function activeFtpAccountCount(User $owner): int
    {
        return FtpAccount::query()
            ->where('user_id', $owner->id)
            ->where(function ($query): void {
                $query->whereNull('status')
                    ->orWhereNotIn('status', self::EXCLUDED_STATUSES);
            })
            ->count();
    }

    public function activeMailAccountCount(User $owner): int
    {
        $userDomainIds = MailDomain::query()
            ->where('user_id', $owner->id)
            ->pluck('id');

        if ($userDomainIds->isEmpty()) {
            return 0;
        }

        return MailAccount::query()
            ->whereIn('mail_domain_id', $userDomainIds)
            ->count();
    }

    private function resolvePackage(User $owner): ?Package
    {
        $owner->loadMissing('package');

        return $owner->package;
    }
}
