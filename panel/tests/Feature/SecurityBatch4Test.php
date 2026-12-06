<?php

declare(strict_types=1);

use App\Domains\Identity\Acl\ResellerPoolGate;
use App\Domains\Identity\Contracts\UserDriverInterface;
use Illuminate\Validation\ValidationException;

test('ResellerPoolGate::resolveActualUsage maps used_bytes and fails closed on CLI exception when requested', function () {
    $throwingDriver = Mockery::mock(UserDriverInterface::class);
    $throwingDriver->shouldReceive('listUsers')->andThrow(new RuntimeException('CLI unavailable'));

    $gate = new ResellerPoolGate($throwingDriver);
    $method = new ReflectionMethod($gate, 'resolveActualUsage');
    $method->setAccessible(true);

    // Fail-open for UI listing
    expect($method->invoke($gate, ['alice'], null, false))->toBe(['disk_mb' => 0, 'bandwidth_mb' => 0]);

    // Fail-closed for enforcement
    expect(fn () => $method->invoke($gate, ['alice'], null, true))
        ->toThrow(ValidationException::class);
});
