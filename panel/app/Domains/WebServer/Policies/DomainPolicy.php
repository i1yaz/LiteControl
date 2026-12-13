<?php

declare(strict_types=1);

namespace App\Domains\WebServer\Policies;

use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Acl\Enums\TeamPermission;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Policies\OwnedResourcePolicy;
use App\Domains\WebServer\Models\Domain;

class DomainPolicy extends OwnedResourcePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allowsTeamPermission($user, TeamPermission::DomainsManage);
    }

    public function view(User $user, Domain $domain): bool
    {
        return $this->allowsTeamAction($user, $domain, TeamPermission::DomainsManage);
    }

    public function create(User $user): bool
    {
        return $this->allowsTeamPermission($user, TeamPermission::DomainsManage);
    }

    public function update(User $user, Domain $domain): bool
    {
        return $this->allowsChildAction($user, $domain, ResellerPermission::DomainsUpdate, TeamPermission::DomainsManage);
    }

    public function delete(User $user, Domain $domain): bool
    {
        return $this->allowsChildAction($user, $domain, ResellerPermission::DomainsDelete, TeamPermission::DomainsManage);
    }

    public function deploy(User $user, Domain $domain): bool
    {
        return $this->allowsChildAction($user, $domain, ResellerPermission::DomainsDeploy, TeamPermission::DeploymentsManage);
    }

    public function manageVhostConf(User $user, Domain $domain): bool
    {
        return $user->isAdmin();
    }
}
