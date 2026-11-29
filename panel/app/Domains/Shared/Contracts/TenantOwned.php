<?php

declare(strict_types=1);

namespace App\Domains\Shared\Contracts;

use App\Domains\Identity\Models\User;

interface TenantOwned
{
    public function ownerId(): int;

    public function isOwnedBy(User|int $user): bool;
}
