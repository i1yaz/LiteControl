<?php

declare(strict_types=1);

namespace App\Domains\Database\Policies;

use App\Domains\Database\Models\Database;
use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Acl\Enums\TeamPermission;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Policies\OwnedResourcePolicy;

class DatabasePolicy extends OwnedResourcePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allowsTeamPermission($user, TeamPermission::DatabasesManage);
    }

    public function view(User $user, Database $database): bool
    {
        return $this->allowsTeamAction($user, $database, TeamPermission::DatabasesManage);
    }

    public function create(User $user): bool
    {
        return $this->allowsTeamPermission($user, TeamPermission::DatabasesManage);
    }

    public function update(User $user, Database $database): bool
    {
        return $this->allowsChildAction($user, $database, ResellerPermission::DatabasesManage, TeamPermission::DatabasesManage);
    }

    public function delete(User $user, Database $database): bool
    {
        return $this->allowsChildAction($user, $database, ResellerPermission::DatabasesManage, TeamPermission::DatabasesManage);
    }
}
