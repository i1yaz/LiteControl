<?php

declare(strict_types=1);

namespace App\Domains\Identity\Acl;

use App\Domains\Identity\Acl\Enums\TeamPermission;
use App\Domains\Identity\Acl\Enums\TeamRole;
use App\Domains\Identity\Models\AccountMember;
use App\Domains\Identity\Models\User;

class TeamAclGate
{
    /**
     * Evaluate whether the given actor holds a TeamPermission.
     *
     * - Non-team-members pass through (true), governed by existing Gates 1-4.
     * - TeamMember: fails closed (false) if missing an active account_members record
     *   or if the parent account owner is missing/inactive.
     */
    public function allows(User $actor, TeamPermission $permission): bool
    {
        if (! $actor->isTeamMember()) {
            return true;
        }

        $actor->loadMissing('accountMembership.accountOwner');

        $membership = $actor->accountMembership;
        if (! $membership instanceof AccountMember || ! $membership->isActive()) {
            return false;
        }

        $owner = $membership->accountOwner;
        if (! $owner instanceof User || ! $owner->isActive()) {
            return false;
        }

        $role = $membership->role instanceof TeamRole
            ? $membership->role
            : TeamRole::tryFrom((string) $membership->role);

        if (! $role instanceof TeamRole) {
            return false;
        }

        return $role->hasPermission($permission);
    }

    /**
     * Authorize a TeamPermission or abort with 403.
     */
    public function authorize(User $actor, TeamPermission $permission): void
    {
        if (! $this->allows($actor, $permission)) {
            abort(403, "Team permission '{$permission->value}' is required for this action.");
        }
    }

    /**
     * Resolve the full canonical TeamPermission map for an actor (for UI/Inertia).
     *
     * @return array<string, bool>
     */
    public function resolvedPermissions(User $actor): array
    {
        $resolved = [];
        foreach (TeamPermission::cases() as $permission) {
            $resolved[$permission->value] = $this->allows($actor, $permission);
        }

        return $resolved;
    }
}
