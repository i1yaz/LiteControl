<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

test('login and two-factor-challenge routes have throttle middleware', function () {
    $loginRoute = Route::getRoutes()->getByName('login.store');
    $twoFactorRoute = Route::getRoutes()->getByName('two-factor.login.store');

    expect($loginRoute)->not->toBeNull()
        ->and($twoFactorRoute)->not->toBeNull();

    $loginMiddleware = implode(',', $loginRoute->gatherMiddleware());
    $twoFactorMiddleware = implode(',', $twoFactorRoute->gatherMiddleware());

    expect($loginMiddleware)->toContain('throttle:')
        ->and($twoFactorMiddleware)->toContain('throttle:');
});
