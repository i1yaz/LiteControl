<?php

declare(strict_types=1);

namespace App\Domains\Mail\Policies;

use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Models\User;
use App\Domains\Mail\Models\MailDkimKey;
use App\Domains\Shared\Policies\OwnedResourcePolicy;

class MailDkimKeyPolicy extends OwnedResourcePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, MailDkimKey $mailDkimKey): bool
    {
        return $mailDkimKey->mailDomain !== null && $this->owns($user, $mailDkimKey->mailDomain);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, MailDkimKey $mailDkimKey): bool
    {
        return $mailDkimKey->mailDomain !== null
            && $this->allowsChildAction($user, $mailDkimKey->mailDomain, ResellerPermission::MailManage);
    }

    public function delete(User $user, MailDkimKey $mailDkimKey): bool
    {
        return $mailDkimKey->mailDomain !== null
            && $this->allowsChildAction($user, $mailDkimKey->mailDomain, ResellerPermission::MailManage);
    }
}
