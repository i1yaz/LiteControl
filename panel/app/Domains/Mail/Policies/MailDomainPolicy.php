<?php

declare(strict_types=1);

namespace App\Domains\Mail\Policies;

use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Models\User;
use App\Domains\Mail\Models\MailDomain;
use App\Domains\Shared\Policies\OwnedResourcePolicy;

class MailDomainPolicy extends OwnedResourcePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, MailDomain $mailDomain): bool
    {
        return $this->owns($user, $mailDomain);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, MailDomain $mailDomain): bool
    {
        return $this->allowsChildAction($user, $mailDomain, ResellerPermission::MailManage);
    }

    public function delete(User $user, MailDomain $mailDomain): bool
    {
        return $this->allowsChildAction($user, $mailDomain, ResellerPermission::MailManage);
    }
}
