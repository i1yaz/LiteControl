<?php

declare(strict_types=1);

namespace App\Domains\WebServer\Policies;

use App\Domains\Identity\Acl\Enums\TeamPermission;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Policies\OwnedResourcePolicy;
use App\Domains\WebServer\Models\FtpAccount;

class FtpAccountPolicy extends OwnedResourcePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allowsTeamPermission($user, TeamPermission::FtpManage);
    }

    public function view(User $user, FtpAccount $ftpAccount): bool
    {
        return $this->allowsTeamAction($user, $ftpAccount, TeamPermission::FtpManage);
    }

    public function create(User $user): bool
    {
        return $this->allowsTeamPermission($user, TeamPermission::FtpManage);
    }

    public function update(User $user, FtpAccount $ftpAccount): bool
    {
        return $this->allowsTeamAction($user, $ftpAccount, TeamPermission::FtpManage);
    }

    public function delete(User $user, FtpAccount $ftpAccount): bool
    {
        return $this->allowsTeamAction($user, $ftpAccount, TeamPermission::FtpManage);
    }
}
