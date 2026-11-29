<?php

declare(strict_types=1);

namespace App\Domains\Shared\Policies;

use App\Domains\Identity\Acl\AclGate;
use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Acl\Enums\TeamPermission;
use App\Domains\Identity\Acl\TeamAclGate;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\TenantOwned;
use Illuminate\Database\Eloquent\Model;

abstract class OwnedResourcePolicy
{
    public function before(User $user, string $ability): ?bool
    {
        return $user->isAdmin() ? true : null;
    }

    /**
     * Check whether the actor owns the resource directly, belongs to the owner's team,
     * or manages its owner as a Reseller.
     * Short-circuits on direct ownership first to avoid unnecessary queries / N+1 loads.
     */
    protected function owns(User $user, TenantOwned $resource): bool
    {
        if ($user->isTeamMember()) {
            $owner = $user->effectiveAccountOwner();

            return $owner instanceof User && $resource->ownerId() === (int) $owner->getKey();
        }

        if ($resource->isOwnedBy($user)) {
            return true;
        }

        if (! $user->isReseller()) {
            return false;
        }

        if ($resource instanceof Model && $resource->relationLoaded('user')) {
            $owner = $resource->getRelation('user');

            return $owner instanceof User
                && $owner->reseller_id !== null
                && (int) $owner->reseller_id === (int) $user->getKey();
        }

        return User::query()
            ->whereKey($resource->ownerId())
            ->where('reseller_id', $user->getKey())
            ->exists();
    }

    /**
     * Enforce TeamPermission for TeamMember actors (non-team-members pass through).
     */
    protected function allowsTeamPermission(User $user, TeamPermission $permission): bool
    {
        return app(TeamAclGate::class)->allows($user, $permission);
    }

    /**
     * Enforce ownership plus TeamPermission for TeamMember actors.
     */
    protected function allowsTeamAction(User $user, TenantOwned $resource, TeamPermission $permission): bool
    {
        if (! $this->owns($user, $resource)) {
            return false;
        }

        return $this->allowsTeamPermission($user, $permission);
    }

    /**
     * Enforce ownership plus ResellerPermission ACL (for Resellers acting on child resources)
     * and TeamPermission ACL (for TeamMembers acting on parent owner resources).
     */
    protected function allowsChildAction(
        User $user,
        TenantOwned $resource,
        ResellerPermission $permission,
        ?TeamPermission $teamPermission = null,
    ): bool {
        if ($user->isTeamMember()) {
            return $teamPermission instanceof TeamPermission
                && $this->allowsTeamAction($user, $resource, $teamPermission);
        }

        if ($resource->isOwnedBy($user)) {
            return true;
        }

        if (! $this->owns($user, $resource)) {
            return false;
        }

        if ($user->isReseller()) {
            return app(AclGate::class)->allows($user, $permission);
        }

        return false;
    }
}
