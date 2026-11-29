<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * Global Pest helper delegating to Tests\Concerns\AssertsTenantIsolation::assertTenantIsolated().
 *
 * @param  array<string, mixed>  $payload
 * @return array{owner: TestResponse, other: TestResponse, admin: TestResponse}
 */
function assertTenantIsolated(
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
    return test()->assertTenantIsolated(
        method: $method,
        uri: $uri,
        owner: $owner,
        otherUser: $otherUser,
        admin: $admin,
        payload: $payload,
        mismatchedNestedUri: $mismatchedNestedUri,
        expectedOwnerStatus: $expectedOwnerStatus,
        expectedAdminStatus: $expectedAdminStatus,
    );
}
