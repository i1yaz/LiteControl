<?php

declare(strict_types=1);

namespace App\Domains\Backup\Policies;

use App\Domains\Backup\Models\BackupSchedule;
use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Acl\Enums\TeamPermission;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Policies\OwnedResourcePolicy;

class BackupSchedulePolicy extends OwnedResourcePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allowsTeamPermission($user, TeamPermission::BackupsManage);
    }

    public function view(User $user, BackupSchedule $schedule): bool
    {
        return $this->allowsTeamAction($user, $schedule, TeamPermission::BackupsManage);
    }

    public function create(User $user): bool
    {
        return $this->allowsTeamPermission($user, TeamPermission::BackupsManage);
    }

    public function update(User $user, BackupSchedule $schedule): bool
    {
        return $this->allowsChildAction($user, $schedule, ResellerPermission::BackupsManage, TeamPermission::BackupsManage);
    }

    public function delete(User $user, BackupSchedule $schedule): bool
    {
        return $this->allowsChildAction($user, $schedule, ResellerPermission::BackupsManage, TeamPermission::BackupsManage);
    }
}
