<?php

declare(strict_types=1);

namespace App\Domains\Mail\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Mail\Models\MailAccount;
use App\Domains\Shared\Policies\OwnedResourcePolicy;

class MailAccountPolicy extends OwnedResourcePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, MailAccount $mailAccount): bool
    {
        return $this->canAccess($user, $mailAccount);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, MailAccount $mailAccount): bool
    {
        return $this->canAccess($user, $mailAccount);
    }

    public function delete(User $user, MailAccount $mailAccount): bool
    {
        return $this->canAccess($user, $mailAccount);
    }

    private function canAccess(User $user, MailAccount $mailAccount): bool
    {
        return $mailAccount->mailDomain !== null && $this->owns($user, $mailAccount->mailDomain);
    }
}
