<?php

declare(strict_types=1);

namespace App\Domains\Identity\Actions;

use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Jobs\SyncUserPackageCapabilitiesJob;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\Identity\Acl\AclGate;
use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Acl\ResellerPoolGate;
use App\Domains\Identity\Contracts\UserDriverInterface;
use App\Domains\Identity\Enums\UserRole;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\ValueObjects\LinuxUsername;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class UpdateUserAction
{
    public function __construct(
        protected UserDriverInterface $userDriver,
        protected ?AuditLoggerInterface $auditLogger = null,
        protected ?AclGate $aclGate = null,
        protected ?ResellerPoolGate $poolGate = null,
    ) {}

    /**
     * Update user profile, package quota, SSH keys, and (for Admins) role/reseller assignment.
     *
     * @param  array<string, mixed>  $data
     */
    public function handle(User $user, array $data, ?User $actor = null, ?string $ipAddress = null): User
    {
        $aclGate = $this->aclGate ?? app(AclGate::class);
        $poolGate = $this->poolGate ?? app(ResellerPoolGate::class);

        $currentRole = $user->role instanceof UserRole ? $user->role : UserRole::from((string) ($user->role ?? 'user'));
        if ($currentRole === UserRole::TeamMember) {
            throw new InvalidArgumentException('Team member accounts must be managed through team management.');
        }

        $targetRole = $currentRole;
        $targetResellerId = $user->reseller_id !== null ? (int) $user->reseller_id : null;

        if ($actor instanceof User && ! $actor->isAdmin() && ! $actor->isReseller()) {
            abort(403, 'You are not authorized to modify user accounts.');
        }

        if ($actor instanceof User && $actor->isReseller()) {
            // Resellers may only update their own child end-users.
            if ($currentRole !== UserRole::User || (int) $user->reseller_id !== (int) $actor->id) {
                abort(403, 'You are not authorized to modify this user account.');
            }

            // Forbid changing role or reseller_id by a Reseller.
            if (array_key_exists('role', $data)) {
                $requestedRole = $data['role'] instanceof UserRole ? $data['role']->value : (string) $data['role'];
                if ($requestedRole !== $currentRole->value) {
                    abort(403, 'Resellers cannot modify user roles.');
                }
            }

            if (array_key_exists('reseller_id', $data)) {
                $requestedResellerId = $data['reseller_id'] === null || $data['reseller_id'] === ''
                    ? null
                    : (int) $data['reseller_id'];
                if ($requestedResellerId !== $targetResellerId) {
                    abort(403, 'Resellers cannot reassign user ownership.');
                }
            }
        } else {
            if (array_key_exists('role', $data) && $data['role'] !== null && $data['role'] !== '') {
                $targetRole = $data['role'] instanceof UserRole ? $data['role'] : UserRole::from((string) $data['role']);
            }

            if ($targetRole === UserRole::TeamMember) {
                throw new InvalidArgumentException('Hosting accounts cannot be converted into team member accounts.');
            }

            if (array_key_exists('reseller_id', $data)) {
                $targetResellerId = ($data['reseller_id'] === null || $data['reseller_id'] === '')
                    ? null
                    : (int) $data['reseller_id'];
            }

            // Block demoting a Reseller while they still have child users.
            if ($currentRole === UserRole::Reseller && $targetRole !== UserRole::Reseller && $user->childUsers()->exists()) {
                throw new InvalidArgumentException("Cannot demote reseller '{$user->username}' while they still have assigned child users. Reassign child users first.");
            }

            // Enforce 1-level hierarchy invariants.
            if ($targetRole !== UserRole::User && $targetResellerId !== null) {
                throw new InvalidArgumentException('Admin and Reseller accounts must not belong to a reseller (reseller_id must be null).');
            }

            if ($targetResellerId !== null) {
                if ($targetResellerId === (int) $user->id) {
                    throw new InvalidArgumentException('A user cannot be assigned as their own reseller.');
                }

                $reseller = User::query()->find($targetResellerId);
                if (! $reseller instanceof User || ! $reseller->isReseller()) {
                    throw new InvalidArgumentException('reseller_id must reference an existing user with the reseller role.');
                }
            }
        }

        $username = new LinuxUsername($user->username);
        $previousPackage = $user->package;
        $packageChanged = (int) $user->package_id !== (int) $data['package_id'];
        $newPackage = null;

        if ($packageChanged) {
            $newPackage = Package::findOrFail($data['package_id']);

            if ($actor instanceof User && $actor->isReseller()) {
                $aclGate->authorize($actor, ResellerPermission::PackagesAssign);

                if (! $newPackage->isGlobal() && ! $newPackage->isOwnedByReseller($actor)) {
                    abort(403, 'You are not authorized to assign this hosting package.');
                }

                $poolGate->assertCanAssignUser($actor, $newPackage, existingChild: $user);
            }

            $this->userDriver->updateQuota($username, (int) $newPackage->disk_quota_mb);
        }

        $newKey = $data['ssh_public_key'] ?? null;
        $keyChanged = $newKey !== $user->ssh_public_key;

        if ($keyChanged) {
            $this->userDriver->updateSshKey($username, $newKey);
        }

        DB::transaction(function () use ($user, $data, $packageChanged, $newPackage, $keyChanged, $newKey, $targetRole, $targetResellerId): void {
            $user->name = $data['name'];
            $user->email = $data['email'];
            $user->role = $targetRole;
            $user->reseller_id = $targetResellerId;

            if (! empty($data['password'])) {
                $user->password = $data['password'];
            }

            if ($packageChanged && $newPackage) {
                // Lock the target Package row to prevent a delete-vs-assign race with DeletePackageAction.
                $lockedPackage = Package::query()->whereKey($newPackage->id)->lockForUpdate()->firstOrFail();
                $user->package_id = $lockedPackage->id;
            }

            if ($keyChanged) {
                $user->ssh_public_key = $newKey;
            }

            $user->save();
        });

        if ($packageChanged && $newPackage instanceof Package && ! $user->isAdmin()) {
            $revokedOsFeatures = [];
            foreach (PanelFeature::osBacked() as $osFeature) {
                $wasEnabled = $previousPackage instanceof Package && $previousPackage->hasFeature($osFeature);
                $isEnabled = $newPackage->hasFeature($osFeature);
                if ($wasEnabled && ! $isEnabled) {
                    $revokedOsFeatures[] = $osFeature->value;
                }
            }

            if ($revokedOsFeatures !== []) {
                SyncUserPackageCapabilitiesJob::dispatch((int) $user->id, $revokedOsFeatures);
            }
        }

        if ($actor) {
            ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
                'user_id' => $actor->id,
                'action' => 'user.update',
                'command' => "lc-cli user update {$user->username}",
                'status' => 'success',
                'ip_address' => $ipAddress,
                'details' => [
                    'username' => $user->username,
                    'role' => $targetRole->value,
                    'reseller_id' => $targetResellerId,
                    'package_id' => $user->package_id,
                ],
            ]);
        }

        return $user;
    }
}
