<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Domains\Identity\Models\User;
use Illuminate\Testing\TestResponse;

trait AssertsTenantIsolation
{
    /**
     * Assert standard multi-tenant isolation invariants for a tenant-scoped endpoint:
     *  - Other user (User B) receives 403 Forbidden
     *  - Mismatched nested route binding (if provided) receives 404 Not Found
     *  - Resource owner (User A) is allowed (not 403/404)
     *  - Administrator is allowed (not 403/404)
     *
     * @param  array<string, mixed>  $payload
     * @return array{owner: TestResponse, other: TestResponse, admin: TestResponse}
     */
    public function assertTenantIsolated(
        string $method,
        string $uri,
        User $owner,
        User $otherUser,
        User $admin,
        array $payload = [],
        ?string $mismatchedNestedUri = null,
        ?int $expectedOwnerStatus = null,
        ?int $expectedAdminStatus = null,
    ): array {
        $otherResponse = $this->actingAs($otherUser)->call($method, $uri, $payload);
        $otherResponse->assertForbidden();

        if ($mismatchedNestedUri !== null) {
            $this->actingAs($owner)->call($method, $mismatchedNestedUri, $payload)->assertNotFound();
            $this->actingAs($admin)->call($method, $mismatchedNestedUri, $payload)->assertNotFound();
        }

        $ownerResponse = $this->actingAs($owner)->call($method, $uri, $payload);
        if ($expectedOwnerStatus !== null) {
            $ownerResponse->assertStatus($expectedOwnerStatus);
        } else {
            expect($ownerResponse->getStatusCode())->not->toBeIn([401, 403, 404]);
        }

        $adminResponse = $this->actingAs($admin)->call($method, $uri, $payload);
        if ($expectedAdminStatus !== null) {
            $adminResponse->assertStatus($expectedAdminStatus);
        } else {
            expect($adminResponse->getStatusCode())->not->toBeIn([401, 403, 404]);
        }

        return [
            'owner' => $ownerResponse,
            'other' => $otherResponse,
            'admin' => $adminResponse,
        ];
    }
}
