<?php

declare(strict_types=1);

namespace App\Domains\Identity\Policies;

use App\Domains\Identity\Acl\AclGate;
use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Enums\UserRole;
use App\Domains\Identity\Models\AccountMember;
use App\Domains\Identity\Models\User;

class AccountMemberPolicy
{
    public function viewAny(User $actor): bool
    {
        if ($actor->isTeamMember()) {
            return false;
        }

        if ($actor->role === UserRole::User || $actor->isAdmin()) {
            return true;
        }

        if ($actor->isReseller()) {
            return app(AclGate::class)->allows($actor, ResellerPermission::UsersUpdate);
        }

        return false;
    }

    public function create(User $actor, ?User $accountOwner = null): bool
    {
        if ($actor->isTeamMember()) {
            return false;
        }

        if ($accountOwner instanceof User) {
            return $this->canManageAccountOwner($actor, $accountOwner);
        }

        if ($actor->role === UserRole::User || $actor->isAdmin()) {
            return true;
        }

        if ($actor->isReseller()) {
            return app(AclGate::class)->allows($actor, ResellerPermission::UsersUpdate);
        }

        return false;
    }

    public function update(User $actor, AccountMember $member): bool
    {
        if ($actor->isTeamMember()) {
            return false;
        }

        $member->loadMissing('accountOwner');
        $owner = $member->accountOwner;

        return $owner instanceof User && $this->canManageAccountOwner($actor, $owner);
    }

    public function delete(User $actor, AccountMember $member): bool
    {
        return $this->update($actor, $member);
    }

    private function canManageAccountOwner(User $actor, User $accountOwner): bool
    {
        if ($accountOwner->role !== UserRole::User) {
            return false;
        }

        if ($actor->isAdmin()) {
            return true;
        }

        if ((int) $actor->id === (int) $accountOwner->id) {
            return true;
        }

        if ($actor->isReseller()) {
            return $accountOwner->reseller_id !== null
                && (int) $accountOwner->reseller_id === (int) $actor->id
                && app(AclGate::class)->allows($actor, ResellerPermission::UsersUpdate);
        }

        return false;
    }
}
