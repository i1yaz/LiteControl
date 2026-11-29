<?php

declare(strict_types=1);

use App\Domains\Deployment\Models\DomainDeploymentConfig;
use App\Domains\HostingPlans\Actions\CreatePackageAction;
use App\Domains\HostingPlans\Actions\UpdatePackageAction;
use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\HostingPlans\ValueObjects\PackageName;
use App\Domains\HostingPlans\ValueObjects\ResourceQuotas;
use App\Domains\Identity\Acl\AclGate;
use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Acl\Models\ResellerAclProfile;
use App\Domains\Identity\Acl\Models\ResellerProfile;
use App\Domains\Identity\Acl\ResellerPoolGate;
use App\Domains\Identity\Actions\CreateUserAction;
use App\Domains\Identity\Actions\DeleteUserAction;
use App\Domains\Identity\Actions\ReassignResellerUsersAction;
use App\Domains\Identity\Actions\SuspendUserAction;
use App\Domains\Identity\Actions\UpdateUserAction;
use App\Domains\Identity\Contracts\UserDriverInterface;
use App\Domains\Identity\Enums\UserRole;
use App\Domains\Identity\Models\User;
use App\Domains\PanelConfig\Models\AuditLog;
use App\Domains\WebServer\Models\Domain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function makePackage(string $name, array $overrides = [], ?User $reseller = null): Package
{
    $pkg = new Package(array_merge([
        'name' => $name,
        'disk_quota_mb' => 2000,
        'bandwidth_mb' => 20000,
        'max_domains' => 5,
        'max_subdomains' => 10,
        'max_databases' => 5,
        'max_ftp_accounts' => 5,
        'max_email_accounts' => 10,
        'features' => PanelFeature::allEnabled(),
    ], $overrides));
    $pkg->reseller_id = $reseller?->id;
    $pkg->save();

    return $pkg;
}

function makeReseller(string $username, string $aclSlug = 'agency-full', array $profileOverrides = [], ?Package $package = null): User
{
    $aclProfile = ResellerAclProfile::query()->where('slug', $aclSlug)->firstOrFail();

    $reseller = User::factory()->create([
        'username' => $username,
        'role' => UserRole::Reseller->value,
        'package_id' => $package?->id ?? makePackage("pkg_{$username}")->id,
        'status' => 'active',
    ]);

    ResellerProfile::create(array_merge([
        'user_id' => $reseller->id,
        'acl_profile_id' => $aclProfile->id,
        'permission_overrides' => ['grant' => [], 'revoke' => []],
        'allowed_features' => PanelFeature::allEnabled(),
        'max_users' => 10,
        'max_disk_mb' => 10000,
        'max_bandwidth_mb' => 100000,
        'allow_overselling' => false,
    ], $profileOverrides));

    return $reseller->fresh(['resellerProfile.aclProfile', 'package']);
}

function makeChildUser(string $username, User $reseller, ?Package $package = null): User
{
    $user = User::factory()->create([
        'username' => $username,
        'role' => UserRole::User->value,
        'package_id' => $package?->id ?? $reseller->package_id,
        'status' => 'active',
    ]);
    $user->reseller_id = $reseller->id;
    $user->save();

    return $user->fresh(['package', 'reseller']);
}

function makeDomainFor(User $owner, string $fqdn): Domain
{
    $domain = new Domain([
        'domain' => $fqdn,
        'document_root' => "/home/{$owner->username}/public_html/{$fqdn}",
        'php_version' => '8.3',
        'type' => 'primary',
        'status' => 'active',
    ]);
    $domain->user_id = $owner->id;
    $domain->save();

    return $domain;
}

it('seeds both editable Basic Reseller and Agency Full ACL profiles', function (): void {
    $basic = ResellerAclProfile::query()->where('slug', 'basic-reseller')->first();
    $agency = ResellerAclProfile::query()->where('slug', 'agency-full')->first();

    expect($basic)->not->toBeNull()
        ->and($basic->hasPermission(ResellerPermission::UsersView))->toBeTrue()
        ->and($basic->hasPermission(ResellerPermission::UsersImpersonate))->toBeFalse()
        ->and($basic->hasPermission(ResellerPermission::DomainsDeploy))->toBeFalse()
        ->and($basic->hasPermission(ResellerPermission::PackagesManage))->toBeFalse();

    expect($agency)->not->toBeNull()
        ->and($agency->hasPermission(ResellerPermission::UsersImpersonate))->toBeTrue()
        ->and($agency->hasPermission(ResellerPermission::DomainsDeploy))->toBeTrue()
        ->and($agency->hasPermission(ResellerPermission::PackagesManage))->toBeTrue();
});

it('isolates Reseller A to own and child resources while blocking root-owned and Reseller B resources', function (): void {
    $resellerA = makeReseller('resellera');
    $resellerB = makeReseller('resellerb');
    $childA = makeChildUser('childa', $resellerA);
    $childB = makeChildUser('childb', $resellerB);
    $rootUser = User::factory()->create(['username' => 'rootcustomer', 'role' => UserRole::User->value]);

    $domainOwn = makeDomainFor($resellerA, 'own-a.example.com');
    $domainChildA = makeDomainFor($childA, 'child-a.example.com');
    $domainChildB = makeDomainFor($childB, 'child-b.example.com');
    $domainRoot = makeDomainFor($rootUser, 'root-cust.example.com');

    $visibleIds = Domain::query()->visibleTo($resellerA)->pluck('id')->all();
    expect($visibleIds)->toContain($domainOwn->id, $domainChildA->id)
        ->not->toContain($domainChildB->id, $domainRoot->id);

    // Reseller A can view own & child A domains, gets 403 on Reseller B's child and root user's domain
    $this->actingAs($resellerA)->get("/domains/{$domainOwn->id}/manage")->assertOk();
    $this->actingAs($resellerA)->get("/domains/{$domainChildA->id}/manage")->assertOk();
    $this->actingAs($resellerA)->get("/domains/{$domainChildB->id}/manage")->assertForbidden();
    $this->actingAs($resellerA)->get("/domains/{$domainRoot->id}/manage")->assertForbidden();

    // ResolvesTargetOwner returns 403 (never 422 existence leak) for foreign or nonexistent user_id
    $this->actingAs($resellerA)
        ->post('/domains', [
            'domain' => 'leak-test-b.example.com',
            'user_id' => $childB->id,
        ])
        ->assertForbidden();

    $this->actingAs($resellerA)
        ->post('/domains', [
            'domain' => 'leak-test-root.example.com',
            'user_id' => $rootUser->id,
        ])
        ->assertForbidden();

    $this->actingAs($resellerA)
        ->post('/domains', [
            'domain' => 'leak-test-missing.example.com',
            'user_id' => 999999,
        ])
        ->assertForbidden();
});

it('enforces all 3 gates when a Reseller triggers Deploy on Child C domain', function (): void {
    Queue::fake();

    $fullPkg = makePackage('FullPkg', ['features' => PanelFeature::allEnabled()]);
    $noDeployFeatures = PanelFeature::allEnabled();
    $noDeployFeatures[PanelFeature::AtomicDeployment->value] = false;
    $noDeployPkg = makePackage('NoDeployPkg', ['features' => $noDeployFeatures]);

    $resellerAgency = makeReseller('agencyres', 'agency-full', [], $fullPkg);
    $resellerBasic = makeReseller('basicres', 'basic-reseller', [], $fullPkg);
    $resellerOther = makeReseller('otherres', 'agency-full', [], $fullPkg);

    $childWithDeploy = makeChildUser('childdep', $resellerAgency, $fullPkg);
    $childNoDeploy = makeChildUser('childnodep', $resellerAgency, $noDeployPkg);
    $childOfBasic = makeChildUser('childbasic', $resellerBasic, $fullPkg);

    $domainChildWithDeploy = makeDomainFor($childWithDeploy, 'dep-ok.example.com');
    $domainChildNoDeploy = makeDomainFor($childNoDeploy, 'dep-no-feat.example.com');
    $domainChildBasic = makeDomainFor($childOfBasic, 'dep-no-acl.example.com');

    foreach ([$domainChildWithDeploy, $domainChildNoDeploy, $domainChildBasic] as $d) {
        DomainDeploymentConfig::create([
            'domain_id' => $d->id,
            'repo_url' => 'https://github.com/example/repo.git',
            'branch' => 'main',
            'php_version' => '83',
            'webhook_token' => 'tok_'.$d->id,
        ]);
    }

    // Gate 1: Foreign reseller (Other) gets 403 on Child C's domain
    $this->actingAs($resellerOther)
        ->post("/domains/{$domainChildWithDeploy->id}/deploy/run")
        ->assertForbidden();

    // Gate 2: Basic Reseller owns child, Child has AtomicDeployment, but Reseller lacks domains.deploy ACL -> 403
    $this->actingAs($resellerBasic)
        ->post("/domains/{$domainChildBasic->id}/deploy/run")
        ->assertForbidden();

    // Gate 3: Agency Reseller owns child AND has domains.deploy ACL AND Reseller's own package has AtomicDeployment,
    //         but Child C's package lacks AtomicDeployment -> 403 (NO admin override for resellers!)
    $this->actingAs($resellerAgency)
        ->post("/domains/{$domainChildNoDeploy->id}/deploy/run")
        ->assertForbidden();

    // All 3 gates satisfied -> allowed (redirects with deployment queued)
    $this->actingAs($resellerAgency)
        ->post("/domains/{$domainChildWithDeploy->id}/deploy/run")
        ->assertRedirect();
});

it('enforces Reseller ACL overrides, fail-closed missing profile, and child creation ACLs', function (): void {
    $aclGate = app(AclGate::class);

    // Reseller without ResellerProfile fails closed
    $orphanReseller = User::factory()->create([
        'username' => 'noprofileres',
        'role' => UserRole::Reseller->value,
    ]);
    expect($aclGate->allows($orphanReseller, ResellerPermission::UsersView))->toBeFalse();

    // Regular user always returns false
    $regularUser = User::factory()->create(['username' => 'reguser', 'role' => UserRole::User->value]);
    expect($aclGate->allows($regularUser, ResellerPermission::UsersView))->toBeFalse();

    // Regular user denied 403 on /users, /packages, /resellers
    $this->actingAs($regularUser)->get('/users')->assertForbidden();
    $this->actingAs($regularUser)->get('/packages')->assertForbidden();
    $this->actingAs($regularUser)->get('/resellers')->assertForbidden();

    // Grant & revoke overrides on Basic Reseller
    $reseller = makeReseller('overrideres', 'basic-reseller', [
        'permission_overrides' => [
            'grant' => [ResellerPermission::DomainsDeploy->value],
            'revoke' => [ResellerPermission::DomainsCreate->value],
        ],
    ]);
    $child = makeChildUser('overridechild', $reseller);

    expect($aclGate->allows($reseller, ResellerPermission::DomainsDeploy))->toBeTrue()
        ->and($aclGate->allows($reseller, ResellerPermission::DomainsCreate))->toBeFalse();

    // Creating a domain for child fails 403 because domains.create is revoked
    $this->actingAs($reseller)
        ->post('/domains', [
            'domain' => 'revoked-create.example.com',
            'user_id' => $child->id,
        ])
        ->assertForbidden();
});

it('enforces 1-level hierarchy invariants, delete/demote protection, reassignment, and suspend cascade default', function (): void {
    $driver = Mockery::mock(UserDriverInterface::class);
    $driver->shouldReceive('createUser')->andReturn([]);
    $driver->shouldReceive('updateQuota')->andReturn([]);
    $driver->shouldReceive('suspendUser')->andReturn([]);
    $driver->shouldReceive('deleteUser')->andReturn([]);
    $driver->shouldReceive('removePhpCliConfig')->andReturn([]);
    $this->app->instance(UserDriverInterface::class, $driver);

    $admin = User::factory()->create(['username' => 'rootadmin', 'role' => UserRole::Admin->value]);
    $pkg = makePackage('HierarchyPkg');
    $resellerA = makeReseller('hierresa', 'agency-full', [], $pkg);
    $resellerB = makeReseller('hierresb', 'agency-full', [], $pkg);
    $regularUser = User::factory()->create(['username' => 'notareseller', 'role' => UserRole::User->value, 'package_id' => $pkg->id]);
    $child = makeChildUser('hierchild', $resellerA, $pkg);

    $createAction = app(CreateUserAction::class);
    $updateAction = app(UpdateUserAction::class);
    $deleteAction = app(DeleteUserAction::class);
    $suspendAction = app(SuspendUserAction::class);
    $reassignAction = app(ReassignResellerUsersAction::class);

    // 1. reseller_id cannot reference a non-reseller
    expect(fn () => $createAction->handle([
        'username' => 'badref1',
        'name' => 'Bad Ref',
        'email' => 'badref1@example.com',
        'password' => 'password123',
        'package_id' => $pkg->id,
        'reseller_id' => $regularUser->id,
    ], $admin))->toThrow(InvalidArgumentException::class);

    // 2. Reseller account cannot have reseller_id != null (strict 1-level cap)
    expect(fn () => $createAction->handle([
        'username' => 'nestedres',
        'name' => 'Nested Reseller',
        'email' => 'nestedres@example.com',
        'password' => 'password123',
        'role' => UserRole::Reseller->value,
        'package_id' => $pkg->id,
        'reseller_id' => $resellerA->id,
    ], $admin))->toThrow(InvalidArgumentException::class);

    // 3. Reseller privilege escalation guard: creating as Reseller forces role=user & reseller_id=actor->id
    $created = $createAction->handle([
        'username' => 'esctest',
        'name' => 'Esc Test',
        'email' => 'esctest@example.com',
        'password' => 'password123',
        'role' => UserRole::Admin->value,
        'reseller_id' => $resellerB->id,
        'package_id' => $pkg->id,
    ], $resellerA);

    expect($created['user']->role)->toBe(UserRole::User)
        ->and($created['user']->reseller_id)->toBe($resellerA->id);

    // 4. Delete and demote blocked while Reseller A has child users
    expect(fn () => $deleteAction->handle($resellerA, $admin))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => $updateAction->handle($resellerA, [
        'name' => $resellerA->name,
        'email' => $resellerA->email,
        'package_id' => $pkg->id,
        'role' => UserRole::User->value,
    ], $admin))->toThrow(InvalidArgumentException::class);

    // 5. Suspend defaults to cascadeToChildren = false
    $suspendAction->handle($resellerA, $admin);
    expect($resellerA->fresh()->isSuspended())->toBeTrue()
        ->and($child->fresh()->isActive())->toBeTrue();

    // Suspend with cascadeToChildren = true suspends child too
    $resellerA->update(['status' => 'active']);
    $suspendAction->handle($resellerA, $admin, null, true);
    expect($resellerA->fresh()->isSuspended())->toBeTrue()
        ->and($child->fresh()->isSuspended())->toBeTrue();

    // 6. After ReassignResellerUsersAction, Reseller A can be demoted or deleted
    $reassigned = $reassignAction->handle($resellerA, $resellerB, $admin);
    expect($reassigned)->toBe(2)
        ->and($child->fresh()->reseller_id)->toBe($resellerB->id);

    $deleteAction->handle($resellerA, $admin);
    expect(User::query()->find($resellerA->id))->toBeNull();
});

it('enforces package ownership scoping, scoped names, allowed_features ceiling, and pool re-validation', function (): void {
    $allowedSubset = PanelFeature::allDisabled();
    $allowedSubset[PanelFeature::Domains->value] = true;
    $allowedSubset[PanelFeature::Databases->value] = true;

    $resellerA = makeReseller('pkgresa', 'agency-full', [
        'allowed_features' => $allowedSubset,
        'max_disk_mb' => 3000,
        'max_bandwidth_mb' => 30000,
        'allow_overselling' => false,
    ]);
    $resellerB = makeReseller('pkgresb', 'agency-full', [
        'allowed_features' => $allowedSubset,
    ]);

    $globalPkg = makePackage('GlobalStarter');
    $createPkg = app(CreatePackageAction::class);
    $updatePkg = app(UpdatePackageAction::class);

    // Global package is read-only for resellers (403 on update/delete)
    $this->actingAs($resellerA)->put("/packages/{$globalPkg->id}", [
        'name' => 'HackedGlobal',
        'disk_quota_mb' => 1000,
        'bandwidth_mb' => 10000,
        'max_domains' => 2,
        'max_subdomains' => 5,
        'max_databases' => 2,
        'max_ftp_accounts' => 2,
        'max_email_accounts' => 2,
    ])->assertForbidden();

    // Reseller cannot enable a feature outside allowed_features ceiling (e.g. ssh_access)
    expect(fn () => $createPkg->handle(
        name: new PackageName('TooMuchFeature'),
        quotas: ResourceQuotas::fromArray([
            'disk_quota_mb' => 1000,
            'bandwidth_mb' => 10000,
            'max_domains' => 2,
            'max_subdomains' => 5,
            'max_databases' => 2,
            'max_ftp_accounts' => 2,
            'max_email_accounts' => 2,
        ]),
        actorId: $resellerA->id,
        ipAddress: '127.0.0.1',
        features: [PanelFeature::Domains->value => true, PanelFeature::SshAccess->value => true],
        actor: $resellerA,
    ))->toThrow(ValidationException::class);

    // Reseller A and Reseller B can both create a package with the same name ("Pro Plan")
    $pkgA = $createPkg->handle(
        name: new PackageName('Pro Plan'),
        quotas: ResourceQuotas::fromArray([
            'disk_quota_mb' => 1000,
            'bandwidth_mb' => 10000,
            'max_domains' => 2,
            'max_subdomains' => 5,
            'max_databases' => 2,
            'max_ftp_accounts' => 2,
            'max_email_accounts' => 2,
        ]),
        actorId: $resellerA->id,
        ipAddress: '127.0.0.1',
        features: [PanelFeature::Domains->value => true],
        actor: $resellerA,
    );

    $pkgB = $createPkg->handle(
        name: new PackageName('Pro Plan'),
        quotas: ResourceQuotas::fromArray([
            'disk_quota_mb' => 1000,
            'bandwidth_mb' => 10000,
            'max_domains' => 2,
            'max_subdomains' => 5,
            'max_databases' => 2,
            'max_ftp_accounts' => 2,
            'max_email_accounts' => 2,
        ]),
        actorId: $resellerB->id,
        ipAddress: '127.0.0.1',
        features: [PanelFeature::Domains->value => true],
        actor: $resellerB,
    );

    expect($pkgA->reseller_id)->toBe($resellerA->id)
        ->and($pkgB->reseller_id)->toBe($resellerB->id);

    // Reseller A cannot modify Reseller B's package
    $this->actingAs($resellerA)->delete("/packages/{$pkgB->id}")->assertForbidden();

    // UpdatePackageAction re-validates ResellerPoolGate under allow_overselling = false
    makeChildUser('poolc1', $resellerA, $pkgA);
    makeChildUser('poolc2', $resellerA, $pkgA);
    // 2 children * 1000 MB = 2000 MB <= 3000 MB. Raising to 2000 MB -> 4000 MB > 3000 MB -> rejected!
    expect(fn () => $updatePkg->handle(
        package: $pkgA,
        name: new PackageName('Pro Plan'),
        quotas: ResourceQuotas::fromArray([
            'disk_quota_mb' => 2000,
            'bandwidth_mb' => 10000,
            'max_domains' => 2,
            'max_subdomains' => 5,
            'max_databases' => 2,
            'max_ftp_accounts' => 2,
            'max_email_accounts' => 2,
        ]),
        actorId: $resellerA->id,
        ipAddress: '127.0.0.1',
        features: [PanelFeature::Domains->value => true],
        actor: $resellerA,
    ))->toThrow(ValidationException::class);
});

it('enforces ResellerPoolGate math for both allow_overselling = false and true', function (): void {
    $poolGate = app(ResellerPoolGate::class);
    $pkg2000 = makePackage('Plan2000', ['disk_quota_mb' => 2000, 'bandwidth_mb' => 20000]);

    // Mode 1: allow_overselling = false (sum of allocated package quotas)
    $strictReseller = makeReseller('strictres', 'agency-full', [
        'max_users' => 2,
        'max_disk_mb' => 3000,
        'max_bandwidth_mb' => 50000,
        'allow_overselling' => false,
    ]);

    // 1st child (2000 MB <= 3000 MB) passes
    $poolGate->assertCanAssignUser($strictReseller, $pkg2000);
    makeChildUser('strictc1', $strictReseller, $pkg2000);

    // 2nd child (2000 + 2000 = 4000 MB > 3000 MB) fails
    expect(fn () => $poolGate->assertCanAssignUser($strictReseller, $pkg2000))
        ->toThrow(ValidationException::class);

    // Mode 2: allow_overselling = true (sum of actual live usage)
    $oversellReseller = makeReseller('oversellres', 'agency-full', [
        'max_users' => 5,
        'max_disk_mb' => 3000,
        'max_bandwidth_mb' => 50000,
        'allow_overselling' => true,
    ]);
    makeChildUser('overc1', $oversellReseller, $pkg2000);
    makeChildUser('overc2', $oversellReseller, $pkg2000);
    // Allocated is 4000 MB (> 3000 MB), but actual usage is only 1200 MB -> ALLOWED!
    $poolGate->assertCanAssignUser($oversellReseller, $pkg2000, null, ['disk_mb' => 1200, 'bandwidth_mb' => 5000]);

    // Actual usage hits 3000 MB -> BLOCKED!
    expect(fn () => $poolGate->assertCanAssignUser($oversellReseller, $pkg2000, null, ['disk_mb' => 3000, 'bandwidth_mb' => 5000]))
        ->toThrow(ValidationException::class);
});

it('enforces impersonation security, forbids nested impersonation, and records dual-ID audit logs', function (): void {
    $admin = User::factory()->create(['username' => 'impadmin', 'role' => UserRole::Admin->value]);
    $resellerAgency = makeReseller('impagency', 'agency-full');
    $resellerBasic = makeReseller('impbasic', 'basic-reseller');
    $childAgency = makeChildUser('impchild', $resellerAgency);
    $childBasic = makeChildUser('impchildb', $resellerBasic);

    // Basic Reseller lacks users.impersonate -> 403
    $this->actingAs($resellerBasic)
        ->post("/users/{$childBasic->id}/impersonate")
        ->assertForbidden();

    // Agency Reseller cannot impersonate Admin, another Reseller, or another Reseller's child -> 403
    $this->actingAs($resellerAgency)->post("/users/{$admin->id}/impersonate")->assertForbidden();
    $this->actingAs($resellerAgency)->post("/users/{$resellerBasic->id}/impersonate")->assertForbidden();
    $this->actingAs($resellerAgency)->post("/users/{$childBasic->id}/impersonate")->assertForbidden();

    // Agency Reseller impersonating own child succeeds & records dual-ID audit log
    $this->actingAs($resellerAgency)
        ->post("/users/{$childAgency->id}/impersonate")
        ->assertRedirect('/dashboard');

    expect(auth()->id())->toBe($childAgency->id)
        ->and(session('impersonator_id'))->toBe($resellerAgency->id);

    $startLog = AuditLog::query()->where('action', 'user.impersonate.start')->latest('id')->first();
    expect($startLog)->not->toBeNull()
        ->and((int) $startLog->user_id)->toBe($resellerAgency->id)
        ->and((int) $startLog->impersonated_user_id)->toBe($childAgency->id);

    // Nested impersonation is strictly forbidden (even if an Admin impersonates a Reseller and tries to impersonate again)
    $this->post('/impersonation/revert')->assertRedirect('/users');
    expect(auth()->id())->toBe($resellerAgency->id);

    $stopLog = AuditLog::query()->where('action', 'user.impersonate.stop')->latest('id')->first();
    expect($stopLog)->not->toBeNull()
        ->and((int) $stopLog->user_id)->toBe($resellerAgency->id)
        ->and((int) $stopLog->impersonated_user_id)->toBe($childAgency->id);

    // Admin impersonates Agency Reseller, then attempts nested impersonation into childAgency -> 403
    $this->actingAs($admin)
        ->post("/users/{$resellerAgency->id}/impersonate")
        ->assertRedirect('/dashboard');

    $this->post("/users/{$childAgency->id}/impersonate")
        ->assertForbidden();
});
