<?php

declare(strict_types=1);

namespace App\Domains\Database\Listeners;

use App\Domains\Database\Contracts\DatabaseDriverInterface;
use App\Domains\Database\Models\Database;
use App\Domains\Database\Models\DatabaseUser;
use App\Domains\Database\ValueObjects\DatabaseName;
use App\Domains\Database\ValueObjects\DatabaseUsername;
use App\Domains\Identity\Events\UserDeleted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

class CleanupUserDatabasesListener implements ShouldQueue
{
    public bool $afterCommit = true;

    public function __construct(
        protected DatabaseDriverInterface $databaseDriver,
    ) {}

    public function handle(UserDeleted $event): void
    {
        $dbUsers = DatabaseUser::where('user_id', $event->userId)->get();
        foreach ($dbUsers as $dbUser) {
            try {
                $this->databaseDriver->deleteUser(DatabaseUsername::fromString($dbUser->db_username));
            } catch (Throwable $e) {
                Log::warning('Failed to deprovision MariaDB user during user cleanup.', [
                    'user_id' => $event->userId,
                    'db_username' => $dbUser->db_username,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $databases = Database::where('user_id', $event->userId)->get();
        foreach ($databases as $database) {
            try {
                $dbName = DatabaseName::fromString($database->db_name);
                if ($dbName->isProtected()) {
                    continue;
                }

                $this->databaseDriver->deleteDatabase($dbName);
            } catch (Throwable $e) {
                Log::warning('Failed to deprovision MariaDB database during user cleanup.', [
                    'user_id' => $event->userId,
                    'db_name' => $database->db_name,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        DatabaseUser::where('user_id', $event->userId)->delete();
        Database::where('user_id', $event->userId)->delete();
    }
}
