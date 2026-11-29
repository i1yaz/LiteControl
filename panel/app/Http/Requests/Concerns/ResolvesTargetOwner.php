<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Domains\Identity\Models\User;
use App\Domains\Shared\ValueObjects\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;

trait ResolvesTargetOwner
{
    /**
     * Validation rules for the target owner field.
     * Non-admin actors NEVER run `exists:users,id` validation (prevents user ID enumeration).
     *
     * @return array<string, array<int, string>>
     */
    protected function targetOwnerRules(string $field = 'owner_user_id', bool $requiredForAdmin = false): array
    {
        $actor = $this->user();

        if (! $actor instanceof User || ! $actor->isAdmin()) {
            return [];
        }

        return [
            $field => [
                $requiredForAdmin ? 'required' : 'nullable',
                'integer',
                'exists:users,id',
            ],
        ];
    }

    /**
     * Resolve the TenantContext (actor + owner) for this request.
     * Non-admin actors ALWAYS resolve owner = actor regardless of request input.
     */
    public function tenantContext(string $field = 'owner_user_id'): TenantContext
    {
        $actor = $this->user();

        if (! $actor instanceof User) {
            throw new AuthorizationException('Authenticated user is required to resolve tenant context.');
        }

        if (! $actor->isAdmin()) {
            return TenantContext::forSelf($actor);
        }

        $ownerId = $this->validated($field);

        if ($ownerId === null || $ownerId === '') {
            return TenantContext::forSelf($actor);
        }

        $owner = User::query()->findOrFail((int) $ownerId);

        return new TenantContext(actor: $actor, owner: $owner);
    }
}
