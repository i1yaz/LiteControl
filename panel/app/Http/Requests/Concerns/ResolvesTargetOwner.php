<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Domains\Identity\Acl\AclGate;
use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Acl\Enums\TeamPermission;
use App\Domains\Identity\Acl\TeamAclGate;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\ValueObjects\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;

trait ResolvesTargetOwner
{
    /**
     * Validation rules for the target owner field.
     * Non-admin actors (including Resellers) NEVER run `exists:users,id` validation
     * to prevent user ID enumeration via 422 responses.
     *
     * @return array<string, array<int, string>>
     */
    protected function targetOwnerRules(string $field = 'owner_user_id', bool $requiredForAdmin = false): array
    {
        $actor = $this->user();

        if (! $actor instanceof User) {
            return [];
        }

        if ($actor->isAdmin()) {
            return [
                $field => [
                    $requiredForAdmin ? 'required' : 'nullable',
                    'integer',
                    'exists:users,id',
                ],
            ];
        }

        if ($actor->isReseller()) {
            return [
                $field => ['nullable', 'integer'],
            ];
        }

        return [];
    }

    /**
     * Resolve the TenantContext (actor + owner) for this request.
     *
     * - Admin: may target any valid user ID (defaults to self).
     * - Reseller: may target only themselves or their own child users (users.reseller_id = actor->id);
     *   any foreign or nonexistent ID throws AuthorizationException (403) without leaking existence via 422.
     * - Regular user: ALWAYS resolves owner = actor regardless of request input.
     */
    public function tenantContext(
        string $field = 'owner_user_id',
        ?ResellerPermission $childCreatePermission = null,
        ?TeamPermission $teamPermission = null,
    ): TenantContext {
        $actor = $this->user();

        if (! $actor instanceof User) {
            throw new AuthorizationException('Authenticated user is required to resolve tenant context.');
        }

        if ($actor->isTeamMember()) {
            $owner = $actor->effectiveAccountOwner();
            if (! $owner instanceof User) {
                throw new AuthorizationException('Active team membership is required for this action.');
            }

            if ($teamPermission !== null) {
                app(TeamAclGate::class)->authorize($actor, $teamPermission);
            }

            return new TenantContext(actor: $actor, owner: $owner);
        }

        if ($actor->isAdmin()) {
            $ownerId = $this->validated($field);

            if ($ownerId === null || $ownerId === '') {
                return TenantContext::forSelf($actor);
            }

            $owner = User::query()->findOrFail((int) $ownerId);

            return new TenantContext(actor: $actor, owner: $owner);
        }

        if ($actor->isReseller()) {
            $rawOwnerId = $this->input($field);

            if ($rawOwnerId === null || $rawOwnerId === '' || (int) $rawOwnerId === (int) $actor->getKey()) {
                return TenantContext::forSelf($actor);
            }

            $owner = User::query()
                ->whereKey((int) $rawOwnerId)
                ->where('reseller_id', $actor->getKey())
                ->first();

            if (! $owner instanceof User) {
                throw new AuthorizationException('You are not authorized to act on behalf of the specified user.');
            }

            if ($childCreatePermission !== null) {
                app(AclGate::class)->authorize($actor, $childCreatePermission);
            }

            return new TenantContext(actor: $actor, owner: $owner);
        }

        return TenantContext::forSelf($actor);
    }
}
