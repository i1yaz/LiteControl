<?php

declare(strict_types=1);

namespace App\Domains\WebServer\Policies;

use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Policies\OwnedResourcePolicy;
use App\Domains\WebServer\Models\Domain;

class DomainPolicy extends OwnedResourcePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Domain $domain): bool
    {
        return $this->owns($user, $domain);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Domain $domain): bool
    {
        return $this->allowsChildAction($user, $domain, ResellerPermission::DomainsUpdate);
    }

    public function delete(User $user, Domain $domain): bool
    {
        return $this->allowsChildAction($user, $domain, ResellerPermission::DomainsDelete);
    }

    public function deploy(User $user, Domain $domain): bool
    {
        return $this->allowsChildAction($user, $domain, ResellerPermission::DomainsDeploy);
    }
}
