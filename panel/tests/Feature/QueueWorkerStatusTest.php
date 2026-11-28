<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use App\Domains\ServerOps\Queries\QueueWorkerStatusQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

uses(Tests\TestCase::class, RefreshDatabase::class);

test('admin receives queue worker status on dashboard', function () {
    Cache::put(QueueWorkerStatusQuery::CACHE_KEY, [
        'status' => 'failed',
        'running' => false,
        'raw_state' => 'failed',
    ], now()->addSeconds(30));

    $admin = User::factory()->create(['username' => 'adminuser', 'role' => 'admin']);

    $this->actingAs($admin)
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('queue_worker.status', 'failed')
            ->where('queue_worker.running', false)
            ->where('queue_worker.raw_state', 'failed')
        );
});

test('regular user does not receive queue worker status', function () {
    Cache::put(QueueWorkerStatusQuery::CACHE_KEY, [
        'status' => 'failed',
        'running' => false,
        'raw_state' => 'failed',
    ], now()->addSeconds(30));

    $user = User::factory()->create(['username' => 'regularuser', 'role' => 'user']);

    $this->actingAs($user)
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('queue_worker', null)
        );
});

test('queue worker status query caches result', function () {
    $query = app(QueueWorkerStatusQuery::class);
    $query->forgetCache();

    $first = $query->get();

    expect($first)->toHaveKeys(['status', 'running', 'raw_state'])
        ->and(Cache::has(QueueWorkerStatusQuery::CACHE_KEY))->toBeTrue();
});
