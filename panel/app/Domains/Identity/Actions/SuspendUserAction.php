<?php

declare(strict_types=1);

namespace App\Domains\Identity\Actions;

use App\Domains\Identity\Contracts\UserDriverInterface;
use App\Domains\Identity\Events\UserSuspended;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\ValueObjects\LinuxUsername;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use App\Exceptions\System\LcCliException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SuspendUserAction
{
    public function __construct(
        protected UserDriverInterface $userDriver,
        protected ?AuditLoggerInterface $auditLogger = null
    ) {}

    /**
     * Suspend a hosting user and dispatch UserSuspended.
     * Suspending a Reseller suspends only the Reseller by default ($cascadeToChildren = false).
     *
     * @throws InvalidArgumentException
     * @throws LcCliException
     */
    public function handle(
        User $user,
        ?User $actor = null,
        ?string $ipAddress = null,
        bool $cascadeToChildren = false,
    ): User {
        if ($user->isAdmin()) {
            throw new InvalidArgumentException('Administrator accounts cannot be suspended.');
        }

        $username = new LinuxUsername($user->username);
        $this->userDriver->suspendUser($username);

        DB::transaction(function () use ($user, $actor, $ipAddress, $cascadeToChildren): void {
            $user->update(['status' => 'suspended']);

            if ($actor) {
                ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
                    'user_id' => $actor->id,
                    'action' => 'user.suspend',
                    'command' => "lc-cli user suspend {$user->username}",
                    'status' => 'success',
                    'ip_address' => $ipAddress,
                    'details' => [
                        'username' => $user->username,
                        'cascade_to_children' => $cascadeToChildren,
                    ],
                ]);
            }
        });

        UserSuspended::dispatch($user->id, $user->username);

        if ($cascadeToChildren && $user->isReseller()) {
            $children = $user->childUsers()->where('status', 'active')->get();
            foreach ($children as $child) {
                $this->handle($child, $actor, $ipAddress, false);
            }
        }

        return $user;
    }
}
