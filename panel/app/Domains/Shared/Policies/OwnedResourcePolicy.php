<?php

declare(strict_types=1);

namespace App\Domains\Shared\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\TenantOwned;

abstract class OwnedResourcePolicy
{
    public function before(User $user, string $ability): ?bool
    {
        return $user->isAdmin() ? true : null;
    }

    protected function owns(User $user, TenantOwned $resource): bool
    {
        return $resource->isOwnedBy($user);
    }
}
