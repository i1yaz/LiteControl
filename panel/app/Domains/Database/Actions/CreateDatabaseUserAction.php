<?php

namespace App\Domains\Database\Actions;

use App\Domains\Database\Contracts\DatabaseDriverInterface;
use App\Domains\Database\Models\Database;
use App\Domains\Database\Models\DatabaseUser;
use App\Domains\Database\ValueObjects\DatabaseName;
use App\Domains\Database\ValueObjects\DatabaseUsername;
use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Services\FeatureGate;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use App\Domains\Shared\ValueObjects\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class CreateDatabaseUserAction
{
    public function __construct(
        protected DatabaseDriverInterface $databaseDriver,
        protected ?AuditLoggerInterface $auditLogger = null,
        protected ?FeatureGate $featureGate = null,
    ) {}

    /**
     * Create a database user, assign to database optionally, and record in DB.
     */
    public function handle(
        DatabaseUsername $username,
        string $password,
        User $targetUser,
        User $actor,
        ?int $databaseId = null,
        ?string $ipAddress = null
    ): DatabaseUser {
        $context = new TenantContext(actor: $actor, owner: $targetUser);
        ($this->featureGate ?? app(FeatureGate::class))
            ->authorize($context, PanelFeature::Databases, ipAddress: $ipAddress);

        $database = null;
        if ($databaseId !== null) {
            $database = Database::find($databaseId);
            if (! $database instanceof Database || ! $database->isOwnedBy($targetUser)) {
                throw new AuthorizationException('Selected database does not belong to the target owner.');
            }
        }

        $this->databaseDriver->createUser($username, $password);

        if ($database !== null) {
            $this->databaseDriver->grantUser($username, DatabaseName::fromString($database->db_name));
        }

        return DB::transaction(function () use ($username, $targetUser, $actor, $databaseId, $ipAddress) {
            $dbUser = new DatabaseUser([
                'database_id' => $databaseId,
                'db_username' => $username->value,
                'host' => 'localhost',
            ]);
            $dbUser->user_id = $targetUser->id;
            $dbUser->save();

            ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
                'user_id' => $actor->id,
                'action' => 'db_user.create',
                'command' => "lc-cli db create-user {$username->value}",
                'status' => 'success',
                'ip_address' => $ipAddress,
                'details' => ['db_username' => $username->value],
            ]);

            return $dbUser;
        });
    }
}
