<?php

declare(strict_types=1);

namespace App\Domains\SourceControl\Policies;

use App\Domains\Identity\Acl\Enums\TeamPermission;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Policies\OwnedResourcePolicy;
use App\Domains\SourceControl\Models\GitProvider;

class GitProviderPolicy extends OwnedResourcePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allowsTeamPermission($user, TeamPermission::DeploymentsManage);
    }

    public function create(User $user): bool
    {
        if (! $this->allowsTeamPermission($user, TeamPermission::DeploymentsManage)) {
            return false;
        }

        $owner = $user->effectiveAccountOwner();
        if (! $owner instanceof User) {
            return false;
        }

        $max = (int) config('litecontrol.max_git_providers_per_user', 10);

        return GitProvider::query()->forUser($owner->id)->count() < $max;
    }

    public function view(User $user, GitProvider $provider): bool
    {
        return $this->allowsTeamAction($user, $provider, TeamPermission::DeploymentsManage);
    }

    public function update(User $user, GitProvider $provider): bool
    {
        return $this->allowsTeamAction($user, $provider, TeamPermission::DeploymentsManage);
    }

    public function delete(User $user, GitProvider $provider): bool
    {
        return $this->allowsTeamAction($user, $provider, TeamPermission::DeploymentsManage);
    }

    public function bind(User $user, GitProvider $provider): bool
    {
        return $this->allowsTeamAction($user, $provider, TeamPermission::DeploymentsManage);
    }
}
