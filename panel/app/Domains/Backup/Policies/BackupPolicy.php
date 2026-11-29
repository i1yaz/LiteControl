<?php

declare(strict_types=1);

namespace App\Domains\Backup\Policies;

use App\Domains\Backup\Models\Backup;
use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Policies\OwnedResourcePolicy;

class BackupPolicy extends OwnedResourcePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Backup $backup): bool
    {
        return $this->owns($user, $backup);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function restore(User $user, Backup $backup): bool
    {
        return $this->allowsChildAction($user, $backup, ResellerPermission::BackupsManage);
    }

    public function delete(User $user, Backup $backup): bool
    {
        return $this->allowsChildAction($user, $backup, ResellerPermission::BackupsManage);
    }
}
