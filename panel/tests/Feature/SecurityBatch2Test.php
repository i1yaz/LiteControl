<?php

declare(strict_types=1);

use App\Domains\Identity\Actions\UpdateUserAction;
use App\Domains\Identity\Enums\UserRole;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Policies\UserPolicy;
use App\Exceptions\System\LcCliException;
use App\Support\Cli\LcCliService;

test('UserPolicy::update denies regular user from updating themselves', function () {
    $user = new User();
    $user->id = 42;
    $user->role = UserRole::User;

    $policy = new UserPolicy();

    expect($policy->update($user, $user))->toBeFalse();
});

test('LcCliException redacts sensitive password arguments', function () {
    $ex = new LcCliException(
        'Command failed',
        'user',
        ['add', 'alice', 'SuperSecretPass123!', '100']
    );

    expect($ex->getArgs()[2])->toBe('[REDACTED]')
        ->and(json_encode($ex->getArgs()))->not->toContain('SuperSecretPass123!');

    $dbEx = new LcCliException(
        'DB failed',
        'db',
        ['password', 'alice_db', 'DbSecret456!']
    );

    expect($dbEx->getArgs()[2])->toBe('[REDACTED]')
        ->and(json_encode($dbEx->getArgs()))->not->toContain('DbSecret456!');
});

test('LcCliService::redactArgs redacts user/db passwords and password flags', function () {
    $redactedUser = LcCliService::redactArgs('user', ['add', 'alice', 'MyPass123', '500']);
    expect($redactedUser[2])->toBe('[REDACTED]');

    $redactedFlag = LcCliService::redactArgs('mail', ['install-core', '--db-password=TopSecretValue']);
    expect($redactedFlag[1])->toBe('--db-password=[REDACTED]');
});
