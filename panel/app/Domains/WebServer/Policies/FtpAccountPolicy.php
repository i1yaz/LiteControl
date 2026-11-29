<?php

declare(strict_types=1);

namespace App\Domains\WebServer\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Shared\Policies\OwnedResourcePolicy;
use App\Domains\WebServer\Models\FtpAccount;

class FtpAccountPolicy extends OwnedResourcePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, FtpAccount $ftpAccount): bool
    {
        return $this->owns($user, $ftpAccount);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, FtpAccount $ftpAccount): bool
    {
        return $this->owns($user, $ftpAccount);
    }

    public function delete(User $user, FtpAccount $ftpAccount): bool
    {
        return $this->owns($user, $ftpAccount);
    }
}
