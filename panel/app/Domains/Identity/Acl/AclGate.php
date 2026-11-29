<?php

declare(strict_types=1);

namespace App\Domains\Identity\Acl;

use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Acl\Models\ResellerAclProfile;
use App\Domains\Identity\Acl\Models\ResellerProfile;
use App\Domains\Identity\Models\User;

class AclGate
{
    /**
     * Evaluate whether the given actor holds a ResellerPermission.
     *
     * - Admin: always true.
     * - Reseller: resolves acl_profile + permission_overrides (grant / revoke).
     *   Fails closed (false) if the reseller has no ResellerProfile row.
     * - Regular User: always false.
     */
    public function allows(User $actor, ResellerPermission $permission): bool
    {
        if ($actor->isAdmin()) {
            return true;
        }

        if (! $actor->isReseller()) {
            return false;
        }

        $actor->loadMissing('resellerProfile.aclProfile');

        $profile = $actor->resellerProfile;
        if (! $profile instanceof ResellerProfile) {
            return false;
        }

        $overrides = is_array($profile->permission_overrides) ? $profile->permission_overrides : [];
        $revoked = is_array($overrides['revoke'] ?? null) ? $overrides['revoke'] : [];
        if (in_array($permission->value, $revoked, true)) {
            return false;
        }

        $granted = is_array($overrides['grant'] ?? null) ? $overrides['grant'] : [];
        if (in_array($permission->value, $granted, true)) {
            return true;
        }

        $aclProfile = $profile->aclProfile;
        if (! $aclProfile instanceof ResellerAclProfile) {
            return false;
        }

        return $aclProfile->hasPermission($permission);
    }

    /**
     * Authorize a ResellerPermission or abort with 403.
     */
    public function authorize(User $actor, ResellerPermission $permission): void
    {
        if (! $this->allows($actor, $permission)) {
            abort(403, "Reseller permission '{$permission->value}' is required for this action.");
        }
    }

    /**
     * Resolve the full canonical ResellerPermission map for an actor (for UI/Inertia).
     *
     * @return array<string, bool>
     */
    public function resolvedPermissions(User $actor): array
    {
        $resolved = [];
        foreach (ResellerPermission::cases() as $permission) {
            $resolved[$permission->value] = $this->allows($actor, $permission);
        }

        return $resolved;
    }
}
