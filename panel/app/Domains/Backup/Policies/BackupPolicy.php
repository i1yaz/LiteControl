<?php

declare(strict_types=1);

namespace App\Domains\Backup\Policies;

use App\Domains\Backup\Models\Backup;
use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Acl\Enums\TeamPermission;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Policies\OwnedResourcePolicy;

class BackupPolicy extends OwnedResourcePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allowsTeamPermission($user, TeamPermission::BackupsManage);
    }

    public function view(User $user, Backup $backup): bool
    {
        return $this->allowsTeamAction($user, $backup, TeamPermission::BackupsManage);
    }

    public function create(User $user): bool
    {
        return $this->allowsTeamPermission($user, TeamPermission::BackupsManage);
    }

    public function restore(User $user, Backup $backup): bool
    {
        return $this->allowsChildAction($user, $backup, ResellerPermission::BackupsManage, TeamPermission::BackupsManage);
    }

    public function delete(User $user, Backup $backup): bool
    {
        return $this->allowsChildAction($user, $backup, ResellerPermission::BackupsManage, TeamPermission::BackupsManage);
    }
}
