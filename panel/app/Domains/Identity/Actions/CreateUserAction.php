<?php

declare(strict_types=1);

namespace App\Domains\Identity\Actions;

use App\Domains\HostingPlans\Models\Package;
use App\Domains\Identity\Acl\AclGate;
use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Acl\ResellerPoolGate;
use App\Domains\Identity\Contracts\UserDriverInterface;
use App\Domains\Identity\Enums\UserRole;
use App\Domains\Identity\Events\UserCreated;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\ValueObjects\LinuxUsername;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CreateUserAction
{
    public function __construct(
        protected UserDriverInterface $userDriver,
        protected ?AuditLoggerInterface $auditLogger = null,
        protected ?AclGate $aclGate = null,
        protected ?ResellerPoolGate $poolGate = null,
    ) {}

    /**
     * Create a new hosting user, provision Linux user & quota, and optional primary domain.
     *
     * @param  array<string, mixed>  $data
     * @return array{user: User, domainCreated: bool, warning: ?string}
     */
    public function handle(array $data, ?User $actor = null, ?string $ipAddress = null): array
    {
        $username = new LinuxUsername($data['username']);
        $package = Package::findOrFail($data['package_id']);

        $aclGate = $this->aclGate ?? app(AclGate::class);
        $poolGate = $this->poolGate ?? app(ResellerPoolGate::class);

        if ($actor instanceof User && $actor->isReseller()) {
            // Prevent Reseller privilege escalation: force role = user and reseller_id = actor->id.
            $targetRole = UserRole::User;
            $resellerId = (int) $actor->id;

            // Creating a child user assigns a package -> require packages.assign ACL.
            $aclGate->authorize($actor, ResellerPermission::PackagesAssign);

            // Reseller may only assign global packages or their own reseller-scoped packages.
            if (! $package->isGlobal() && ! $package->isOwnedByReseller($actor)) {
                abort(403, 'You are not authorized to assign this hosting package.');
            }

            $poolGate->assertCanAssignUser($actor, $package);
        } else {
            $rawRole = $data['role'] ?? UserRole::User->value;
            $targetRole = $rawRole instanceof UserRole ? $rawRole : UserRole::from((string) $rawRole);
            $resellerId = isset($data['reseller_id']) && $data['reseller_id'] !== ''
                ? (int) $data['reseller_id']
                : null;

            $this->assertHierarchyInvariants($targetRole, $resellerId);

            if ($resellerId !== null) {
                $reseller = User::query()->findOrFail($resellerId);
                if (! $package->isGlobal() && ! $package->isOwnedByReseller($reseller)) {
                    throw new InvalidArgumentException('Assigned package must be global or owned by the target reseller.');
                }
            }
        }

        $provisionAndCreate = function () use ($data, $actor, $username, $package, $poolGate, $targetRole, $resellerId): User {
            if ($actor instanceof User && $actor->isReseller()) {
                $poolGate->assertCanAssignUser($actor, $package);
            }

            // 1. Create Linux user via UserDriverInterface (throws LcCliException on failure)
            $this->userDriver->createUser($username, $data['password'], (int) $package->disk_quota_mb);

            // 2. Set SSH public key if provided
            if (! empty($data['ssh_public_key'])) {
                try {
                    $this->userDriver->updateSshKey($username, $data['ssh_public_key']);
                } catch (\Throwable) {
                    // Non-fatal
                }
            }

            // 3. Create database user record (reseller_id assigned explicitly, never mass-assigned)
            return DB::transaction(function () use ($data, $username, $package, $targetRole, $resellerId): User {
                // Lock the target Package row to prevent a delete-vs-assign race with DeletePackageAction.
                $lockedPackage = Package::query()->whereKey($package->id)->lockForUpdate()->firstOrFail();

                $user = new User([
                    'username' => $username->value,
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'password' => $data['password'],
                    'role' => $targetRole->value,
                    'package_id' => $lockedPackage->id,
                    'home_directory' => "/home/{$username->value}",
                    'status' => 'active',
                    'ssh_public_key' => $data['ssh_public_key'] ?? null,
                ]);
                $user->reseller_id = $resellerId;
                $user->save();

                return $user;
            });
        };

        $user = ($actor instanceof User && $actor->isReseller())
            ? Cache::lock("reseller-pool:{$actor->id}", 60)->block(15, $provisionAndCreate)
            : $provisionAndCreate();

        $event = new UserCreated($user, $data, $actor);
        event($event);

        $domainCreated = $event->domainCreated;
        $warning = $event->warning;

        if ($actor) {
            ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
                'user_id' => $actor->id,
                'action' => 'user.create',
                'command' => "lc-cli user add {$user->username}",
                'status' => 'success',
                'ip_address' => $ipAddress,
                'details' => [
                    'username' => $user->username,
                    'role' => $targetRole->value,
                    'reseller_id' => $resellerId,
                    'package' => $package->name,
                    'domain' => $data['domain'] ?? null,
                ],
            ]);
        }

        return [
            'user' => $user,
            'domainCreated' => $domainCreated,
            'warning' => $warning,
        ];
    }

    private function assertHierarchyInvariants(UserRole $role, ?int $resellerId): void
    {
        if ($role === UserRole::TeamMember) {
            throw new InvalidArgumentException('Team member accounts must be created through team management.');
        }

        if ($role !== UserRole::User && $resellerId !== null) {
            throw new InvalidArgumentException('Admin and Reseller accounts must not belong to a reseller (reseller_id must be null).');
        }

        if ($resellerId !== null) {
            $reseller = User::query()->find($resellerId);
            if (! $reseller instanceof User || ! $reseller->isReseller()) {
                throw new InvalidArgumentException('reseller_id must reference an existing user with the reseller role.');
            }
        }
    }
}
