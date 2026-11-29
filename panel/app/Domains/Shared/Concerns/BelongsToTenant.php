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
     * - Admin: all records.
     * - Reseller: own records + records owned by assigned child users (users.reseller_id = actor->id).
     * - Regular User: strictly own records.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeVisibleTo(Builder $query, User $actor): Builder
    {
        if ($actor->isAdmin()) {
            return $query;
        }

        $column = $query->qualifyColumn('user_id');

        if ($actor->isReseller()) {
            return $query->where(function (Builder $q) use ($column, $actor): void {
                $q->where($column, $actor->getKey())
                    ->orWhereIn(
                        $column,
                        User::query()->select('id')->where('reseller_id', $actor->getKey()),
                    );
            });
        }

        if ($actor->isTeamMember()) {
            $owner = $actor->effectiveAccountOwner();
            if (! $owner instanceof User) {
                return $query->whereRaw('1 = 0');
            }

            return $query->where($column, $owner->getKey());
        }

        return $query->where($column, $actor->getKey());
    }
}
