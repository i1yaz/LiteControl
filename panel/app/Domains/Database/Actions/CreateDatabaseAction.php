<?php

namespace App\Domains\Database\Actions;

use App\Domains\Database\Contracts\DatabaseDriverInterface;
use App\Domains\Database\Models\Database;
use App\Domains\Database\ValueObjects\DatabaseName;
use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Services\FeatureGate;
use App\Domains\HostingPlans\Services\QuotaGate;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use App\Domains\Shared\Contracts\DomainOwnershipCheckerInterface;
use App\Domains\Shared\ValueObjects\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class CreateDatabaseAction
{
    public function __construct(
        protected DatabaseDriverInterface $databaseDriver,
        protected ?AuditLoggerInterface $auditLogger = null,
        protected ?DomainOwnershipCheckerInterface $domainOwnershipChecker = null,
        protected ?FeatureGate $featureGate = null,
        protected ?QuotaGate $quotaGate = null,
    ) {}

    /**
     * Create a system database and corresponding model record.
     */
    public function handle(DatabaseName $dbName, User $targetUser, User $actor, ?int $domainId = null, ?string $ipAddress = null): Database
    {
        $context = new TenantContext(actor: $actor, owner: $targetUser);

        $featureGate = $this->featureGate ?? app(FeatureGate::class);
        $quotaGate = $this->quotaGate ?? app(QuotaGate::class);

        $featureGate->authorize($context, PanelFeature::Databases, ipAddress: $ipAddress);

        if ($domainId !== null) {
            $ownsDomain = ($this->domainOwnershipChecker ?? app(DomainOwnershipCheckerInterface::class))
                ->userOwnsDomainId((int) $targetUser->id, $domainId);

            if (! $ownsDomain) {
                throw new AuthorizationException('Selected domain does not belong to the database owner.');
            }
        }

        return DB::transaction(function () use ($dbName, $targetUser, $actor, $domainId, $ipAddress, $context, $quotaGate) {
            // Serialize concurrent database creations per owner to prevent TOCTOU quota bypass.
            User::query()->whereKey($targetUser->getKey())->lockForUpdate()->first();

            $quotaGate->assertCanCreate(
                context: $context,
                resourceType: QuotaGate::RESOURCE_DATABASES,
                currentActiveCount: $quotaGate->activeDatabaseCount($targetUser),
                errorField: 'db_name',
            );

            $database = new Database([
                'domain_id' => $domainId,
                'db_name' => $dbName->value,
                'size_bytes' => 0,
            ]);
            $database->user_id = $targetUser->id;
            $database->save();

            // Provision in MariaDB inside the transaction so a CLI failure rolls back the DB record.
            $this->databaseDriver->createDatabase($dbName);

            ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
                'user_id' => $actor->id,
                'action' => 'db.create',
                'command' => "lc-cli db create-db {$dbName->value}",
                'status' => 'success',
                'ip_address' => $ipAddress,
                'details' => ['db_name' => $dbName->value, 'user' => $targetUser->username],
            ]);

            return $database;
        });
    }
}
