<?php

namespace App\Domains\Database\Actions;

use App\Domains\Database\Contracts\DatabaseDriverInterface;
use App\Domains\Database\Models\Database;
use App\Domains\Database\Models\DatabaseUser;
use App\Domains\Database\ValueObjects\DatabaseName;
use App\Domains\Database\ValueObjects\DatabaseUsername;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class GrantDatabaseAccessAction
{
    public function __construct(
        protected DatabaseDriverInterface $databaseDriver,
        protected ?AuditLoggerInterface $auditLogger = null
    ) {}

    /**
     * Grant privileges to a database user on a specific database.
     */
    public function handle(DatabaseUsername $username, Database $database, User $actor, ?string $ipAddress = null): void
    {
        $dbUser = DatabaseUser::where('db_username', $username->value)->firstOrFail();

        if ($dbUser->ownerId() !== $database->ownerId()) {
            throw new AuthorizationException('Database user and target database must belong to the same owner.');
        }

        $dbName = DatabaseName::fromString($database->db_name);

        // Revoke privileges on previously assigned database when reassigning.
        if ($dbUser->database_id !== null && (int) $dbUser->database_id !== (int) $database->id) {
            $previousDb = Database::find($dbUser->database_id);
            if ($previousDb instanceof Database) {
                $previousDbName = DatabaseName::fromString($previousDb->db_name);
                if (! $previousDbName->isProtected()) {
                    $this->databaseDriver->revokeUser($username, $previousDbName);
                }
            }
        }

        $this->databaseDriver->grantUser($username, $dbName);

        DB::transaction(function () use ($dbUser, $username, $database, $actor, $ipAddress) {
            $dbUser->update(['database_id' => $database->id]);

            ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
                'user_id' => $actor->id,
                'action' => 'db_user.grant',
                'command' => "lc-cli db grant {$username->value} {$database->db_name}",
                'status' => 'success',
                'ip_address' => $ipAddress,
                'details' => ['db_username' => $username->value, 'db_name' => $database->db_name],
            ]);
        });
    }
}
