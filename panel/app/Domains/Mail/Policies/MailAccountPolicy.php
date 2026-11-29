<?php

declare(strict_types=1);

namespace App\Domains\Mail\Policies;

use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Acl\Enums\TeamPermission;
use App\Domains\Identity\Models\User;
use App\Domains\Mail\Models\MailAccount;
use App\Domains\Shared\Policies\OwnedResourcePolicy;

class MailAccountPolicy extends OwnedResourcePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allowsTeamPermission($user, TeamPermission::MailManage);
    }

    public function view(User $user, MailAccount $mailAccount): bool
    {
        return $mailAccount->mailDomain !== null && $this->allowsTeamAction($user, $mailAccount->mailDomain, TeamPermission::MailManage);
    }

    public function create(User $user): bool
    {
        return $this->allowsTeamPermission($user, TeamPermission::MailManage);
    }

    public function update(User $user, MailAccount $mailAccount): bool
    {
        return $mailAccount->mailDomain !== null
            && $this->allowsChildAction($user, $mailAccount->mailDomain, ResellerPermission::MailManage, TeamPermission::MailManage);
    }

    public function delete(User $user, MailAccount $mailAccount): bool
    {
        return $mailAccount->mailDomain !== null
            && $this->allowsChildAction($user, $mailAccount->mailDomain, ResellerPermission::MailManage, TeamPermission::MailManage);
    }
}
