<?php

declare(strict_types=1);

namespace App\Domains\Identity\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ReassignResellerUsersAction
{
    public function __construct(
        protected ?AuditLoggerInterface $auditLogger = null,
    ) {}

    /**
     * Reassign child users from a Reseller to either root (null) or another valid Reseller.
     *
     * @param  list<int>|null  $childUserIds  When null, reassigns all child users of $fromReseller.
     * @return int Number of reassigned child accounts.
     */
    public function handle(
        User $fromReseller,
        ?User $toReseller = null,
        ?User $actor = null,
        ?string $ipAddress = null,
        ?array $childUserIds = null,
    ): int {
        if (! $fromReseller->isReseller()) {
            throw new InvalidArgumentException("Source user '{$fromReseller->username}' is not a reseller.");
        }

        if ($toReseller instanceof User) {
            if (! $toReseller->isReseller()) {
                throw new InvalidArgumentException("Target user '{$toReseller->username}' must have the reseller role.");
            }

            if ((int) $toReseller->id === (int) $fromReseller->id) {
                throw new InvalidArgumentException('Cannot reassign child users to the same reseller.');
            }
        }

        $targetResellerId = $toReseller?->id;

        $count = DB::transaction(function () use ($fromReseller, $targetResellerId, $childUserIds, $actor, $ipAddress): int {
            $query = User::query()->where('reseller_id', $fromReseller->id);

            if ($childUserIds !== null) {
                $query->whereIn('id', $childUserIds);
            }

            $affected = $query->update(['reseller_id' => $targetResellerId]);

            if ($actor instanceof User) {
                ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
                    'user_id' => $actor->id,
                    'action' => 'reseller.reassign_users',
                    'command' => sprintf(
                        'reseller reassign %s -> %s',
                        $fromReseller->username,
                        $targetResellerId === null ? 'root' : (string) $targetResellerId,
                    ),
                    'status' => 'success',
                    'ip_address' => $ipAddress,
                    'details' => [
                        'from_reseller_id' => $fromReseller->id,
                        'to_reseller_id' => $targetResellerId,
                        'reassigned_count' => $affected,
                    ],
                ]);
            }

            return $affected;
        });

        return $count;
    }
}
