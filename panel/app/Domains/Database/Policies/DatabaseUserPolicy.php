<?php

declare(strict_types=1);

namespace App\Domains\Database\Policies;

use App\Domains\Database\Models\DatabaseUser;
use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Policies\OwnedResourcePolicy;

class DatabaseUserPolicy extends OwnedResourcePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, DatabaseUser $dbUser): bool
    {
        return $this->owns($user, $dbUser);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, DatabaseUser $dbUser): bool
    {
        return $this->allowsChildAction($user, $dbUser, ResellerPermission::DatabasesManage);
    }

    public function delete(User $user, DatabaseUser $dbUser): bool
    {
        return $this->allowsChildAction($user, $dbUser, ResellerPermission::DatabasesManage);
    }
}
