<?php

declare(strict_types=1);

namespace App\Domains\Shared\Concerns;

use App\Domains\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait BelongsToTenant
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function ownerId(): int
    {
        return (int) $this->getAttribute('user_id');
    }

    public function isOwnedBy(User|int $user): bool
    {
        $userId = $user instanceof User ? (int) $user->getKey() : $user;

        return $this->ownerId() === $userId;
    }

    /**
     * Scope a query to records visible to the given actor.
     * Always uses explicit local scopes — NEVER Eloquent Global Scopes.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeVisibleTo(Builder $query, User $actor): Builder
    {
        if ($actor->isAdmin()) {
            return $query;
        }

        return $query->where($query->qualifyColumn('user_id'), $actor->getKey());
    }
}
