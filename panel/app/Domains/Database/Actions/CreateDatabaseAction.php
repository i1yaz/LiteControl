<?php

namespace App\Domains\Database\Actions;

use App\Domains\Database\Contracts\DatabaseDriverInterface;
use App\Domains\Database\Models\Database;
use App\Domains\Database\ValueObjects\DatabaseName;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use App\Domains\Shared\Contracts\DomainOwnershipCheckerInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateDatabaseAction
{
    public function __construct(
        protected DatabaseDriverInterface $databaseDriver,
        protected ?AuditLoggerInterface $auditLogger = null,
        protected ?DomainOwnershipCheckerInterface $domainOwnershipChecker = null,
    ) {}

    /**
     * Create a system database and corresponding model record.
     */
    public function handle(DatabaseName $dbName, User $targetUser, User $actor, ?int $domainId = null, ?string $ipAddress = null): Database
    {
        $targetUser->loadMissing('package');

        if (! $actor->isAdmin() && $targetUser->package) {
            $currentDbCount = Database::where('user_id', $targetUser->id)->count();
            if ($currentDbCount >= $targetUser->package->max_databases) {
                throw ValidationException::withMessages([
                    'db_name' => "Package limit reached: your package allows up to {$targetUser->package->max_databases} databases.",
                ]);
            }
        }

        if ($domainId !== null) {
            $ownsDomain = ($this->domainOwnershipChecker ?? app(DomainOwnershipCheckerInterface::class))
                ->userOwnsDomainId((int) $targetUser->id, $domainId);

            if (! $ownsDomain) {
                throw new AuthorizationException('Selected domain does not belong to the database owner.');
            }
        }

        $this->databaseDriver->createDatabase($dbName);

        return DB::transaction(function () use ($dbName, $targetUser, $actor, $domainId, $ipAddress) {
            $database = new Database([
                'domain_id' => $domainId,
                'db_name' => $dbName->value,
                'size_bytes' => 0,
            ]);
            $database->user_id = $targetUser->id;
            $database->save();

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
