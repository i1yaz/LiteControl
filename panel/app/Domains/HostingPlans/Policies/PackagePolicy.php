<?php

declare(strict_types=1);

namespace App\Domains\HostingPlans\Policies;

use App\Domains\HostingPlans\Models\Package;
use App\Domains\Identity\Acl\AclGate;
use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Models\User;

class PackagePolicy
{
    public function viewAny(User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        if ($user->isReseller()) {
            $acl = app(AclGate::class);

            return $acl->allows($user, ResellerPermission::PackagesManage)
                || $acl->allows($user, ResellerPermission::PackagesAssign);
        }

        return false;
    }

    public function view(User $user, Package $package): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        if ($user->isReseller()) {
            if (! $package->isGlobal() && ! $package->isOwnedByReseller($user)) {
                return false;
            }

            $acl = app(AclGate::class);

            return $acl->allows($user, ResellerPermission::PackagesManage)
                || $acl->allows($user, ResellerPermission::PackagesAssign);
        }

        return false;
    }

    public function create(User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        if ($user->isReseller()) {
            return app(AclGate::class)->allows($user, ResellerPermission::PackagesManage);
        }

        return false;
    }

    public function update(User $user, Package $package): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        if ($user->isReseller()) {
            // Global root packages (reseller_id = null) are strictly read-only for resellers.
            return $package->isOwnedByReseller($user)
                && app(AclGate::class)->allows($user, ResellerPermission::PackagesManage);
        }

        return false;
    }

    public function delete(User $user, Package $package): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        if ($user->isReseller()) {
            return $package->isOwnedByReseller($user)
                && app(AclGate::class)->allows($user, ResellerPermission::PackagesManage);
        }

        return false;
    }
}
