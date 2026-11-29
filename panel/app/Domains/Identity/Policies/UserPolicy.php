<?php

declare(strict_types=1);

namespace App\Domains\Identity\Policies;

use App\Domains\Identity\Acl\AclGate;
use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Enums\UserRole;
use App\Domains\Identity\Models\User;

class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        if ($actor->isAdmin()) {
            return true;
        }

        if ($actor->isReseller()) {
            return app(AclGate::class)->allows($actor, ResellerPermission::UsersView);
        }

        return false;
    }

    public function view(User $actor, User $target): bool
    {
        if ($actor->isAdmin() || (int) $actor->id === (int) $target->id) {
            return true;
        }

        if ($actor->isReseller()) {
            return $this->isManagedChild($actor, $target)
                && app(AclGate::class)->allows($actor, ResellerPermission::UsersView);
        }

        return false;
    }

    public function create(User $actor): bool
    {
        if ($actor->isAdmin()) {
            return true;
        }

        if ($actor->isReseller()) {
            return app(AclGate::class)->allows($actor, ResellerPermission::UsersCreate);
        }

        return false;
    }

    public function update(User $actor, User $target): bool
    {
        if ($actor->isAdmin() || (int) $actor->id === (int) $target->id) {
            return true;
        }

        if ($actor->isReseller()) {
            return $this->isManagedChild($actor, $target)
                && app(AclGate::class)->allows($actor, ResellerPermission::UsersUpdate);
        }

        return false;
    }

    public function suspend(User $actor, User $target): bool
    {
        if ((int) $actor->id === (int) $target->id || $target->isAdmin()) {
            return false;
        }

        if ($actor->isAdmin()) {
            return true;
        }

        if ($actor->isReseller()) {
            return $this->isManagedChild($actor, $target)
                && app(AclGate::class)->allows($actor, ResellerPermission::UsersSuspend);
        }

        return false;
    }

    public function delete(User $actor, User $target): bool
    {
        if ((int) $actor->id === (int) $target->id || $target->isAdmin()) {
            return false;
        }

        if ($actor->isAdmin()) {
            return true;
        }

        if ($actor->isReseller()) {
            return $this->isManagedChild($actor, $target)
                && app(AclGate::class)->allows($actor, ResellerPermission::UsersDelete);
        }

        return false;
    }

    public function impersonate(User $actor, User $target): bool
    {
        if (
            (int) $actor->id === (int) $target->id
            || $actor->isTeamMember()
            || $target->isAdmin()
            || $target->isTeamMember()
            || ! $target->isActive()
        ) {
            return false;
        }

        if ($actor->isAdmin()) {
            return true;
        }

        if ($actor->isReseller()) {
            return $this->isManagedChild($actor, $target)
                && app(AclGate::class)->allows($actor, ResellerPermission::UsersImpersonate);
        }

        return false;
    }

    private function isManagedChild(User $reseller, User $target): bool
    {
        return $target->role === UserRole::User
            && $target->reseller_id !== null
            && (int) $target->reseller_id === (int) $reseller->id;
    }
}
