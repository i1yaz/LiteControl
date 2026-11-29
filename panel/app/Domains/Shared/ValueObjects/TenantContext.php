<?php

declare(strict_types=1);

namespace App\Domains\Shared\ValueObjects;

use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\TenantOwned;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

final readonly class TenantContext
{
    public function __construct(
        public User $actor,
        public User $owner,
    ) {}

    public static function forSelf(User $actor): self
    {
        return new self(actor: $actor, owner: $actor);
    }

    public static function forOwnedResource(User $actor, TenantOwned $resource): self
    {
        $owner = null;

        if ($resource instanceof Model) {
            if ($resource->relationLoaded('user')) {
                $loaded = $resource->getRelation('user');
                if ($loaded instanceof User) {
                    $owner = $loaded;
                }
            } elseif (method_exists($resource, 'user')) {
                $loaded = $resource->user()->getResults();
                if ($loaded instanceof User) {
                    $owner = $loaded;
                }
            }
        }

        if (! $owner instanceof User) {
            $owner = User::query()->find($resource->ownerId());
        }

        if (! $owner instanceof User) {
            throw new RuntimeException(sprintf(
                'Unable to resolve owner (user_id=%d) for %s.',
                $resource->ownerId(),
                $resource::class,
            ));
        }

        return new self(actor: $actor, owner: $owner);
    }

    public function isActingOnBehalfOfAnother(): bool
    {
        return (int) $this->actor->getKey() !== (int) $this->owner->getKey();
    }
}
