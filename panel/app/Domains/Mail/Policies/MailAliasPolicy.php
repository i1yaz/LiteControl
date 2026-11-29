<?php

declare(strict_types=1);

namespace App\Domains\Mail\Policies;

use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Models\User;
use App\Domains\Mail\Models\MailAlias;
use App\Domains\Shared\Policies\OwnedResourcePolicy;

class MailAliasPolicy extends OwnedResourcePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, MailAlias $mailAlias): bool
    {
        return $mailAlias->mailDomain !== null && $this->owns($user, $mailAlias->mailDomain);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, MailAlias $mailAlias): bool
    {
        return $mailAlias->mailDomain !== null
            && $this->allowsChildAction($user, $mailAlias->mailDomain, ResellerPermission::MailManage);
    }

    public function delete(User $user, MailAlias $mailAlias): bool
    {
        return $mailAlias->mailDomain !== null
            && $this->allowsChildAction($user, $mailAlias->mailDomain, ResellerPermission::MailManage);
    }
}
