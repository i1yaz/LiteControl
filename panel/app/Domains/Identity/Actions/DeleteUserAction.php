<?php

declare(strict_types=1);

namespace App\Domains\Identity\Actions;

use App\Domains\Identity\Contracts\UserDriverInterface;
use App\Domains\Identity\Events\UserDeleted;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\ValueObjects\LinuxUsername;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use App\Exceptions\System\LcCliException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class DeleteUserAction
{
    public function __construct(
        protected UserDriverInterface $userDriver,
        protected ?AuditLoggerInterface $auditLogger = null
    ) {}

    /**
     * Delete a hosting user and dispatch UserDeleted for cross-domain cleanup.
     *
     * @throws InvalidArgumentException
     * @throws LcCliException
     */
    public function handle(User $user, ?User $actor = null, ?string $ipAddress = null): void
    {
        if (($actor && $user->id === $actor->id) || $user->isAdmin()) {
            throw new InvalidArgumentException('Cannot delete active administrator account.');
        }

        if ($user->isTeamMember()) {
            throw new InvalidArgumentException('Team member accounts must be removed through team management.');
        }

        if ($user->isReseller() && $user->childUsers()->exists()) {
            throw new InvalidArgumentException("Cannot delete reseller '{$user->username}' while they still have assigned child users. Reassign child users first.");
        }

        if ($user->isReseller() && $user->packages()->exists()) {
            throw new InvalidArgumentException("Cannot delete reseller '{$user->username}' while they still own custom hosting packages.");
        }

        $userId = $user->id;
        $username = new LinuxUsername($user->username);

        // 1. Remove linux user and home files via driver
        $this->userDriver->deleteUser($username, true);
        $this->userDriver->removePhpCliConfig($username);

        // 2. Dispatch UserDeleted before deleting the user record so ON DELETE RESTRICT
        //    listeners (e.g. Mail domain teardown) can clean up inside the same transaction.
        //    Queued listeners with $afterCommit = true still wait until the transaction commits.
        DB::transaction(function () use ($user, $userId, $username, $actor, $ipAddress) {
            UserDeleted::dispatch($userId, $username->value);

            // Clean up panel-only TeamMember user rows bound to this owner (no OS calls).
            $memberUserIds = $user->accountMembers()->pluck('member_user_id')->all();
            if ($memberUserIds !== []) {
                User::query()->whereIn('id', $memberUserIds)->delete();
            }

            $user->delete();

            if ($actor) {
                ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
                    'user_id' => $actor->id,
                    'action' => 'user.delete',
                    'command' => "lc-cli user delete {$username->value} --remove-home",
                    'status' => 'success',
                    'ip_address' => $ipAddress,
                    'details' => ['username' => $username->value],
                ]);
            }
        });
    }
}
