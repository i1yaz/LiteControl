<?php

declare(strict_types=1);

namespace App\Domains\Database\Policies;

use App\Domains\Database\Models\Database;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Policies\OwnedResourcePolicy;

class DatabasePolicy extends OwnedResourcePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Database $database): bool
    {
        return $this->owns($user, $database);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Database $database): bool
    {
        return $this->owns($user, $database);
    }

    public function delete(User $user, Database $database): bool
    {
        return $this->owns($user, $database);
    }
}
