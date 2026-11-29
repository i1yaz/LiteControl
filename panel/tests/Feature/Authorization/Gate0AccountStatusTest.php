<?php

declare(strict_types=1);

use App\Domains\Backup\Contracts\BackupDriverInterface;
use App\Domains\Backup\Jobs\CreateBackupJob;
use App\Domains\Backup\Jobs\RestoreBackupJob;
use App\Domains\Backup\Models\Backup;
use App\Domains\Deployment\Actions\BuildDeploymentPayloadAction;
use App\Domains\Deployment\Contracts\DeploymentDriverInterface;
use App\Domains\Deployment\Jobs\RunAtomicDeploymentJob;
use App\Domains\Deployment\Models\DomainDeployment;
use App\Domains\Deployment\Models\DomainDeploymentConfig;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\ModuleRegistryQueryInterface;
use App\Domains\Shared\ValueObjects\SystemPath;
use App\Domains\SourceControl\Enums\GitProviderStatus;
use App\Domains\SourceControl\Models\GitProvider;
use App\Domains\WebServer\Contracts\SslDriverInterface;
use App\Domains\WebServer\Jobs\IssueSslJob;
use App\Domains\WebServer\Models\Domain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function g0User(string $role = 'user', string $status = 'active'): User
{
    return User::factory()->create([
        'username' => $role.'_'.Str::lower(Str::random(6)),
        'role' => $role,
        'status' => $status,
    ]);
}

function g0Domain(User $owner, string $fqdn): Domain
{
    return Domain::forceCreate([
        'user_id' => $owner->id,
        'domain' => $fqdn,
        'type' => 'primary',
        'document_root' => "/home/{$owner->username}/{$fqdn}/public_html",
        'php_version' => '83',
        'ssl_enabled' => false,
        'status' => 'active',
    ]);
}

it('exposes User::isActive() and User::isSuspended() helpers', function (): void {
    $active = g0User('user', 'active');
    $suspended = g0User('user', 'suspended');

    expect($active->isActive())->toBeTrue()
        ->and($active->isSuspended())->toBeFalse()
        ->and($suspended->isActive())->toBeFalse()
        ->and($suspended->isSuspended())->toBeTrue();
});

it('blocks suspended users on authenticated web routes and invalidates their session', function (): void {
    $suspended = g0User('user', 'suspended');

    $response = $this->actingAs($suspended)->get('/dashboard');

    $response->assertRedirect('/login');
    $response->assertSessionHasErrors('username');
    $this->assertGuest();
});

it('blocks suspended users with 403 JSON on JSON/API requests', function (): void {
    $suspended = g0User('user', 'suspended');

    $this->actingAs($suspended)
        ->getJson('/files/list?path=')
        ->assertForbidden()
        ->assertJsonStructure(['message']);
});

it('reverts back to active admin when impersonated user is suspended instead of invalidating admin session', function (): void {
    $admin = g0User('admin', 'active');
    $suspendedTarget = g0User('user', 'suspended');

    // Admin cannot start impersonating a suspended user
    $this->actingAs($admin)
        ->post("/users/{$suspendedTarget->id}/impersonate")
        ->assertForbidden();

    // If an already-impersonated user becomes suspended mid-session, middleware reverts to admin
    $response = $this->actingAs($suspendedTarget)
        ->withSession(['impersonator_id' => $admin->id])
        ->get('/dashboard');

    $response->assertRedirect('/users');
    $this->assertAuthenticatedAs($admin);
    expect(session()->has('impersonator_id'))->toBeFalse();
});

it('blocks incoming deployment webhook with 403 when domain owner is suspended', function (): void {
    Queue::fake();

    $suspended = g0User('user', 'suspended');
    $domain = g0Domain($suspended, 'suspended-hook.test');
    $token = Str::random(40);

    DomainDeploymentConfig::create([
        'domain_id' => $domain->id,
        'mode' => 'atomic',
        'branch' => 'main',
        'webhook_token' => $token,
        'php_version' => '83',
    ]);

    $this->postJson("/api/webhooks/deploy/{$token}", ['ref' => 'refs/heads/main'])
        ->assertForbidden()
        ->assertJson(['error' => 'Account is suspended.']);

    Queue::assertNotPushed(RunAtomicDeploymentJob::class);
});

it('blocks incoming GitHub push webhook with 403 when provider owner is suspended', function (): void {
    Queue::fake();

    $suspended = g0User('user', 'suspended');
    $secret = 'whsec_suspended_test';

    $provider = GitProvider::forceCreate([
        'uuid' => (string) Str::uuid(),
        'user_id' => $suspended->id,
        'provider' => 'github_app',
        'label' => 'Suspended GitHub',
        'base_url' => 'https://api.github.com',
        'external_app_id' => '55001',
        'external_app_slug' => 'suspended-app',
        'external_account_login' => $suspended->username,
        'external_account_type' => 'User',
        'installation_id' => 66001,
        'credentials' => ['pem' => 'test', 'client_id' => 'cid', 'client_secret' => 'csec'],
        'webhook_secret' => $secret,
        'status' => GitProviderStatus::Active,
    ]);

    $payload = json_encode([
        'ref' => 'refs/heads/main',
        'after' => '1234567890abcdef1234567890abcdef12345678',
        'head_commit' => ['id' => '1234567890abcdef1234567890abcdef12345678', 'message' => 'push'],
        'repository' => ['id' => 42, 'full_name' => 'owner/repo'],
    ], JSON_THROW_ON_ERROR);

    $signature = 'sha256='.hash_hmac('sha256', $payload, $secret);

    $this->call(
        'POST',
        "/api/webhooks/git-providers/{$provider->uuid}",
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GITHUB_EVENT' => 'push',
            'HTTP_X_GITHUB_DELIVERY' => (string) Str::uuid(),
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ],
        $payload,
    )->assertForbidden();

    Queue::assertNotPushed(RunAtomicDeploymentJob::class);
});

it('fails fast without throwing in queued deployment, backup, and SSL jobs when owner is suspended', function (): void {
    $suspended = g0User('user', 'suspended');
    $domain = g0Domain($suspended, 'suspended-jobs.test');

    // 1. RunAtomicDeploymentJob
    $config = DomainDeploymentConfig::create([
        'domain_id' => $domain->id,
        'mode' => 'atomic',
        'branch' => 'main',
        'webhook_token' => Str::random(40),
        'php_version' => '83',
    ]);
    $deployment = DomainDeployment::create([
        'domain_id' => $domain->id,
        'release_id' => '20261129_120000',
        'branch' => 'main',
        'trigger_type' => 'manual',
        'status' => 'queued',
    ]);

    $deployDriver = Mockery::mock(DeploymentDriverInterface::class);
    $deployDriver->shouldNotReceive('runAtomicDeploy');

    (new RunAtomicDeploymentJob($config, $deployment))->handle(
        app(BuildDeploymentPayloadAction::class),
        null,
        $deployDriver,
    );

    expect($deployment->fresh()->status)->toBe('failed');

    // 2. CreateBackupJob
    $backup = Backup::forceCreate([
        'user_id' => $suspended->id,
        'filename' => 'pending.tar.gz',
        'path' => "/home/{$suspended->username}/backups/pending.tar.gz",
        'size_bytes' => 0,
        'type' => 'manual',
        'status' => 'pending',
    ]);

    $backupDriver = Mockery::mock(BackupDriverInterface::class);
    $backupDriver->shouldNotReceive('createBackup');
    $backupDriver->shouldNotReceive('restoreBackup');

    $moduleRegistry = Mockery::mock(ModuleRegistryQueryInterface::class);

    (new CreateBackupJob($backup, $suspended))->handle($backupDriver, $moduleRegistry);
    expect($backup->fresh()->status)->toBe('failed');

    // 3. RestoreBackupJob
    $backup->update(['status' => 'pending']);
    (new RestoreBackupJob(new SystemPath($backup->path), $backup))->handle($backupDriver);
    expect($backup->fresh()->status)->toBe('failed');

    // 4. IssueSslJob
    $sslDriver = Mockery::mock(SslDriverInterface::class);
    $sslDriver->shouldNotReceive('issue');
    $sslDriver->shouldNotReceive('renew');

    (new IssueSslJob($domain, 'admin@suspended-jobs.test'))->handle($sslDriver);
    expect(Cache::get("ssl_issue_{$domain->id}"))->toBe('failed');
});
