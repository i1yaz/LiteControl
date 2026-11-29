<?php

declare(strict_types=1);

use App\Domains\Deployment\Models\DomainDeployment;
use App\Domains\Deployment\Models\DomainDeploymentConfig;
use App\Domains\Identity\Enums\UserRole;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\ValueObjects\TenantContext;
use App\Domains\SourceControl\Actions\EvaluatePanelUrlGateAction;
use App\Domains\SourceControl\Enums\GitProviderStatus;
use App\Domains\SourceControl\Models\GitProvider;
use App\Domains\SourceControl\ValueObjects\PanelUrlGateResult;
use App\Domains\WebServer\Contracts\VhostDriverInterface;
use App\Domains\WebServer\Models\Domain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function makeTenantUser(string $role = 'user', ?string $username = null): User
{
    return User::factory()->create([
        'username' => $username ?? $role.'_'.Str::lower(Str::random(6)),
        'role' => $role,
    ]);
}

function makeTenantDomain(User $owner, string $fqdn): Domain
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

function makeTenantProvider(User $owner, string $label = 'GitHub App'): GitProvider
{
    return GitProvider::forceCreate([
        'uuid' => (string) Str::uuid(),
        'user_id' => $owner->id,
        'provider' => 'github_app',
        'label' => $label,
        'base_url' => 'https://api.github.com',
        'external_app_id' => (string) random_int(10000, 99999),
        'external_app_slug' => 'app-'.Str::lower(Str::random(6)),
        'external_account_login' => $owner->username,
        'external_account_type' => 'User',
        'installation_id' => random_int(10000, 99999),
        'credentials' => ['pem' => 'test', 'client_id' => 'cid', 'client_secret' => 'csec'],
        'webhook_secret' => 'whsec_test',
        'status' => GitProviderStatus::Active,
    ]);
}

it('casts User role to UserRole enum and evaluates isAdmin / isReseller safely', function (): void {
    $admin = makeTenantUser('admin');
    $reseller = makeTenantUser('reseller');
    $user = makeTenantUser('user');

    expect($admin->role)->toBe(UserRole::Admin)
        ->and($admin->isAdmin())->toBeTrue()
        ->and($admin->isReseller())->toBeFalse()
        ->and($reseller->role)->toBe(UserRole::Reseller)
        ->and($reseller->isAdmin())->toBeFalse()
        ->and($reseller->isReseller())->toBeTrue()
        ->and($user->role)->toBe(UserRole::User)
        ->and($user->isAdmin())->toBeFalse()
        ->and($user->isReseller())->toBeFalse();
});

it('scopes BelongsToTenant::visibleTo cleanly without global scopes', function (): void {
    $admin = makeTenantUser('admin');
    $userA = makeTenantUser('user');
    $userB = makeTenantUser('user');

    $domainA = makeTenantDomain($userA, 'alpha-scope.test');
    $domainB = makeTenantDomain($userB, 'beta-scope.test');

    expect(Domain::query()->visibleTo($userA)->pluck('id')->all())->toBe([$domainA->id])
        ->and(Domain::query()->visibleTo($userB)->pluck('id')->all())->toBe([$domainB->id])
        ->and(Domain::query()->visibleTo($admin)->pluck('id')->all())->toEqualCanonicalizing([$domainA->id, $domainB->id])
        ->and(Domain::query()->count())->toBe(2);
});

it('resolves TenantContext::forOwnedResource safely even when user relation is not preloaded', function (): void {
    $admin = makeTenantUser('admin');
    $owner = makeTenantUser('user');
    $domain = makeTenantDomain($owner, 'ctx-resolve.test')->fresh();

    expect($domain->relationLoaded('user'))->toBeFalse();

    $context = TenantContext::forOwnedResource($admin, $domain);

    expect($context->actor->id)->toBe($admin->id)
        ->and($context->owner->id)->toBe($owner->id)
        ->and($context->isActingOnBehalfOfAnother())->toBeTrue();

    $selfContext = TenantContext::forOwnedResource($owner, $domain);
    expect($selfContext->isActingOnBehalfOfAnother())->toBeFalse();
});

it('preserves admin self-deletion guard in UserPolicy', function (): void {
    $admin = makeTenantUser('admin');
    $otherUser = makeTenantUser('user');

    expect(Gate::forUser($admin)->allows('delete', $admin))->toBeFalse()
        ->and(Gate::forUser($admin)->allows('delete', $otherUser))->toBeTrue();
});

it('enforces tenant isolation on DomainController and nested alias bindings', function (): void {
    $admin = makeTenantUser('admin');
    $userA = makeTenantUser('user');
    $userB = makeTenantUser('user');

    $domainA = makeTenantDomain($userA, 'owner-a.test');
    $domainB = makeTenantDomain($userB, 'owner-b.test');

    $aliasOnB = Domain::forceCreate([
        'user_id' => $userB->id,
        'parent_domain_id' => $domainB->id,
        'domain' => 'alias-b.test',
        'type' => 'alias',
        'document_root' => $domainB->document_root,
        'php_version' => '83',
        'ssl_enabled' => false,
        'status' => 'active',
    ]);

    assertTenantIsolated(
        method: 'GET',
        uri: route('domains.manage', $domainA),
        owner: $userA,
        otherUser: $userB,
        admin: $admin,
        expectedOwnerStatus: 200,
        expectedAdminStatus: 200,
    );

    // Mismatched nested alias route returns 404 via ->scopeBindings()
    $this->actingAs($userA)
        ->delete(route('domains.aliases.destroy', [$domainA, $aliasOnB]))
        ->assertNotFound();

    $this->actingAs($admin)
        ->delete(route('domains.aliases.destroy', [$domainA, $aliasOnB]))
        ->assertNotFound();
});

it('enforces tenant isolation on DomainDeploymentController and nested deployment bindings', function (): void {
    $admin = makeTenantUser('admin');
    $userA = makeTenantUser('user');
    $userB = makeTenantUser('user');

    $domainA = makeTenantDomain($userA, 'deploy-a.test');
    $domainB = makeTenantDomain($userB, 'deploy-b.test');

    $deploymentA = DomainDeployment::create([
        'domain_id' => $domainA->id,
        'release_id' => '20261129_120000',
        'trigger_type' => 'manual',
        'status' => 'active',
    ]);

    $deploymentB = DomainDeployment::create([
        'domain_id' => $domainB->id,
        'release_id' => '20261129_120001',
        'trigger_type' => 'manual',
        'status' => 'active',
    ]);

    assertTenantIsolated(
        method: 'GET',
        uri: route('domains.deploy.log', [$domainA, $deploymentA]),
        owner: $userA,
        otherUser: $userB,
        admin: $admin,
        mismatchedNestedUri: route('domains.deploy.log', [$domainA, $deploymentB]),
        expectedOwnerStatus: 200,
        expectedAdminStatus: 200,
    );

    assertTenantIsolated(
        method: 'GET',
        uri: route('domains.deploy.show', $domainA),
        owner: $userA,
        otherUser: $userB,
        admin: $admin,
        expectedOwnerStatus: 200,
        expectedAdminStatus: 200,
    );
});

it('prevents attaching an Admin-owned GitProvider to a regular user domain', function (): void {
    $admin = makeTenantUser('admin');
    $userA = makeTenantUser('user');

    $domainA = makeTenantDomain($userA, 'strict-cred.test');
    DomainDeploymentConfig::create([
        'domain_id' => $domainA->id,
        'webhook_token' => Str::random(40),
        'mode' => 'simple',
    ]);

    $adminProvider = makeTenantProvider($admin, 'Admin GitHub App');
    $userProvider = makeTenantProvider($userA, 'User A GitHub App');

    // Admin viewing User A's deploy page must ONLY see User A's providers, never Admin's own
    $showResponse = $this->actingAs($admin)->get(route('domains.deploy.show', $domainA));
    $showResponse->assertOk();
    $providers = $showResponse->viewData('page')['props']['sourceControl']['providers'];
    $providerIds = array_column($providers, 'id');
    expect($providerIds)->toContain($userProvider->id)
        ->and($providerIds)->not->toContain($adminProvider->id);

    // Admin attempting to bind Admin's provider to User A's domain must be forbidden (403)
    $this->actingAs($admin)
        ->put(route('domains.deploy.source-control.bind', $domainA), [
            'git_provider_id' => $adminProvider->id,
            'remote_repo_id' => '123456',
            'remote_repo_full_name' => 'acme/app',
            'branch' => 'main',
        ])
        ->assertForbidden();
});

it('does not leak user IDs via exists:users,id in InitiateGitHubManifestRequest for non-admins', function (): void {
    $userA = makeTenantUser('user');

    $gate = Mockery::mock(EvaluatePanelUrlGateAction::class);
    $gate->shouldReceive('handle')->andReturn(PanelUrlGateResult::allowed('https://panel.example.com:8090'));
    app()->instance(EvaluatePanelUrlGateAction::class, $gate);

    // Non-admin passes a non-existent owner_user_id: must NOT trigger 422 exists:users,id validation error
    $response = $this->actingAs($userA)->postJson(route('source-control.github.manifest'), [
        'owner_user_id' => 999999,
        'label' => 'My App',
    ]);

    $response->assertOk();
    expect($response->json('state'))->not->toBeEmpty();
});

it('persists domain under target owner when Admin creates on behalf of User A', function (): void {
    $admin = makeTenantUser('admin');
    $userA = makeTenantUser('user');

    $vhostDriver = Mockery::mock(VhostDriverInterface::class);
    $vhostDriver->shouldReceive('create')->once()->andReturn([]);
    app()->instance(VhostDriverInterface::class, $vhostDriver);

    $this->actingAs($admin)
        ->post(route('domains.store'), [
            'domain' => 'admin-created-for-a.test',
            'user_id' => $userA->id,
            'php_version' => '83',
            'ssl_enabled' => false,
        ])
        ->assertRedirect(route('domains.index'));

    $created = Domain::where('domain', 'admin-created-for-a.test')->firstOrFail();
    expect($created->ownerId())->toBe($userA->id);
});
