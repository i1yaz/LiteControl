<?php

declare(strict_types=1);

use App\Domains\Database\Actions\CreateDatabaseAction;
use App\Domains\Database\Contracts\DatabaseDriverInterface;
use App\Domains\Database\Models\Database;
use App\Domains\Database\ValueObjects\DatabaseName;
use App\Domains\Deployment\Contracts\DeploymentDriverInterface;
use App\Domains\Deployment\Jobs\RunAtomicDeploymentJob;
use App\Domains\Deployment\Models\DomainDeployment;
use App\Domains\Deployment\Models\DomainDeploymentConfig;
use App\Domains\HostingPlans\Actions\DeletePackageAction;
use App\Domains\HostingPlans\Actions\UpdatePackageAction;
use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Jobs\SyncUserPackageCapabilitiesJob;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\HostingPlans\Services\FeatureGate;
use App\Domains\HostingPlans\Services\QuotaGate;
use App\Domains\HostingPlans\ValueObjects\PackageName;
use App\Domains\HostingPlans\ValueObjects\ResourceQuotas;
use App\Domains\Identity\Actions\UpdateUserAction;
use App\Domains\Identity\Contracts\UserDriverInterface;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\ValueObjects\LinuxUsername;
use App\Domains\Mail\Actions\CreateMailAccountAction;
use App\Domains\Mail\Contracts\MailServerDriverInterface;
use App\Domains\Mail\Models\MailAccount;
use App\Domains\Mail\Models\MailDomain;
use App\Domains\Mail\ValueObjects\EmailAddress;
use App\Domains\Mail\ValueObjects\MailQuotaMb;
use App\Domains\PanelConfig\Models\AuditLog;
use App\Domains\PhpRuntime\Contracts\PhpRuntimeDriverInterface;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use App\Domains\Shared\Contracts\ModuleRegistryQueryInterface;
use App\Domains\Shared\ValueObjects\TenantContext;
use App\Domains\SourceControl\Enums\GitProviderStatus;
use App\Domains\SourceControl\Models\GitProvider;
use App\Domains\WebServer\Actions\CreateDomainAction;
use App\Domains\WebServer\Actions\CreateFtpAccountAction;
use App\Domains\WebServer\Actions\CreateSubdomainAction;
use App\Domains\WebServer\Contracts\FtpDriverInterface;
use App\Domains\WebServer\Contracts\SslDriverInterface;
use App\Domains\WebServer\Contracts\VhostDriverInterface;
use App\Domains\WebServer\Models\Domain;
use App\Domains\WebServer\Models\FtpAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function p2Package(string $name, array $overrides = [], ?array $features = null): Package
{
    return Package::create(array_merge([
        'name' => $name,
        'disk_quota_mb' => 2048,
        'bandwidth_mb' => 20480,
        'max_domains' => 2,
        'max_subdomains' => 2,
        'max_databases' => 2,
        'max_ftp_accounts' => 2,
        'max_email_accounts' => 2,
        'features' => $features ?? PanelFeature::defaults(),
    ], $overrides));
}

function p2User(string $role = 'user', ?Package $package = null, bool $withoutPackage = false): User
{
    $factory = User::factory();
    if ($withoutPackage) {
        $factory = $factory->withoutPackage();
    }

    $attrs = [
        'username' => $role.'_'.Str::lower(Str::random(6)),
        'role' => $role,
        'status' => 'active',
    ];

    if ($package !== null) {
        $attrs['package_id'] = $package->id;
    }

    return $factory->create($attrs);
}

function p2Domain(User $owner, string $fqdn, string $status = 'active', string $type = 'primary'): Domain
{
    return Domain::forceCreate([
        'user_id' => $owner->id,
        'domain' => $fqdn,
        'type' => $type,
        'document_root' => "/home/{$owner->username}/{$fqdn}/public_html",
        'php_version' => '83',
        'ssl_enabled' => false,
        'status' => $status,
    ]);
}

it('fails closed when a non-admin user has package_id = null across FeatureGate, QuotaGate, routes, and webhooks', function (): void {
    $user = p2User('user', withoutPackage: true);
    $domain = p2Domain($user, 'nullpkg.example.test');
    $config = DomainDeploymentConfig::create([
        'domain_id' => $domain->id,
        'mode' => 'atomic',
        'branch' => 'main',
        'webhook_token' => 'tok_'.Str::random(32),
    ]);

    $featureGate = app(FeatureGate::class);
    $quotaGate = app(QuotaGate::class);

    foreach (PanelFeature::cases() as $feature) {
        expect($featureGate->allows($user, $feature))->toBeFalse();
        expect($user->hasFeature($feature))->toBeFalse();
    }

    expect(fn () => $quotaGate->assertCanCreate(TenantContext::forSelf($user), QuotaGate::RESOURCE_DOMAINS, 0))
        ->toThrow(ValidationException::class);

    $this->actingAs($user)->get('/databases')->assertForbidden();
    $this->actingAs($user)->get("/domains/{$domain->id}/deploy")->assertForbidden();

    $this->postJson("/api/webhooks/deploy/{$config->webhook_token}", ['ref' => 'refs/heads/main'])
        ->assertForbidden();
});

it('fails closed on missing or non-boolean keys in packages.features JSON', function (): void {
    $pkg = p2Package('StrictJson', features: [
        PanelFeature::Domains->value => true,
        PanelFeature::Databases->value => 'true', // non-boolean string must fail closed
    ]);

    expect($pkg->hasFeature(PanelFeature::Domains))->toBeTrue()
        ->and($pkg->hasFeature(PanelFeature::Databases))->toBeFalse()
        ->and($pkg->hasFeature(PanelFeature::AtomicDeployment))->toBeFalse();
});

it('allows Admin even when package_id = null on FeatureGate and QuotaGate', function (): void {
    $admin = p2User('admin', withoutPackage: true);
    $featureGate = app(FeatureGate::class);
    $quotaGate = app(QuotaGate::class);

    expect($featureGate->allows($admin, PanelFeature::AtomicDeployment))->toBeTrue()
        ->and($featureGate->allows($admin, PanelFeature::Databases))->toBeTrue();

    $quotaGate->assertCanCreate(TenantContext::forSelf($admin), QuotaGate::RESOURCE_DOMAINS, 999);
    expect(true)->toBeTrue();
});

it('returns 403 for feature-disabled user on backend routes and Git push webhooks', function (): void {
    $features = PanelFeature::defaults();
    $features[PanelFeature::Databases->value] = false;
    $features[PanelFeature::AtomicDeployment->value] = false;

    $pkg = p2Package('NoDeployNoDb', features: $features);
    $user = p2User('user', package: $pkg);
    $domain = p2Domain($user, 'nodeploy.example.test');

    // 1. Backend routes
    $this->actingAs($user)->get('/databases')->assertForbidden();
    $this->actingAs($user)->post('/databases', ['db_name' => 'testdb'])->assertForbidden();
    $this->actingAs($user)->get("/domains/{$domain->id}/deploy")->assertForbidden();
    $this->actingAs($user)->post("/domains/{$domain->id}/deploy/run")->assertForbidden();

    // 2. Direct Deployment Webhook
    $config = DomainDeploymentConfig::create([
        'domain_id' => $domain->id,
        'mode' => 'atomic',
        'branch' => 'main',
        'webhook_token' => 'tok_'.Str::random(32),
    ]);

    Queue::fake();
    $this->postJson("/api/webhooks/deploy/{$config->webhook_token}", ['ref' => 'refs/heads/main'])
        ->assertForbidden();
    Queue::assertNotPushed(RunAtomicDeploymentJob::class);

    // 3. GitHub App Push Webhook
    $secret = 'whsec_test_secret_12345';
    $provider = GitProvider::forceCreate([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->id,
        'provider' => 'github_app',
        'label' => 'Test GH App',
        'status' => GitProviderStatus::Active,
        'credentials' => ['pem' => 'dummy'],
        'webhook_secret' => $secret,
    ]);

    $payload = json_encode([
        'ref' => 'refs/heads/main',
        'after' => 'abcdef1234567890abcdef1234567890abcdef12',
        'head_commit' => ['message' => 'test push', 'author' => ['name' => 'Dev']],
        'repository' => ['id' => 12345, 'full_name' => 'acme/app'],
    ], JSON_THROW_ON_ERROR);

    $sig = 'sha256='.hash_hmac('sha256', $payload, $secret);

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
            'HTTP_X_HUB_SIGNATURE_256' => $sig,
        ],
        $payload,
    )->assertForbidden()->assertJson([
        'status' => 'blocked',
        'reason' => 'feature_disabled',
    ]);
});

it('permits Admin override on feature-disabled customer resources, avoids audit spam on GET, and logs admin_feature_override on mutations', function (): void {
    $features = PanelFeature::defaults();
    $features[PanelFeature::AtomicDeployment->value] = false;

    $pkg = p2Package('NoDeploy', features: $features);
    $customer = p2User('user', package: $pkg);
    $admin = p2User('admin', withoutPackage: true);
    $domain = p2Domain($customer, 'override.example.test');

    // GET page load succeeds via Admin override WITHOUT spamming audit_logs
    $this->actingAs($admin)
        ->get("/domains/{$domain->id}/deploy")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('ownerFeatures.atomic_deployment', false)
        );

    expect(AuditLog::where('action', 'feature.admin_override')->count())->toBe(0);

    // Mutating request succeeds via Admin override AND logs admin_feature_override
    Log::spy();
    Queue::fake();

    $config = DomainDeploymentConfig::firstOrCreate(
        ['domain_id' => $domain->id],
        [
            'mode' => 'atomic',
            'branch' => 'main',
            'repo_url' => 'https://github.com/acme/demo.git',
            'webhook_token' => 'tok_'.Str::random(32),
        ],
    );
    $config->update(['mode' => 'atomic', 'repo_url' => 'https://github.com/acme/demo.git']);

    $this->actingAs($admin)
        ->post("/domains/{$domain->id}/deploy/run")
        ->assertRedirect();

    $log = AuditLog::where('action', 'feature.admin_override')->first();
    expect($log)->not->toBeNull()
        ->and($log->user_id)->toBe($admin->id)
        ->and($log->details['admin_feature_override'] ?? false)->toBeTrue()
        ->and($log->details['feature'] ?? null)->toBe(PanelFeature::AtomicDeployment->value)
        ->and($log->details['owner_id'] ?? null)->toBe($customer->id);

    Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use ($admin, $customer): bool {
        return str_contains($message, 'Admin feature override')
            && ($context['admin_feature_override'] ?? false) === true
            && ($context['actor_id'] ?? null) === $admin->id
            && ($context['owner_id'] ?? null) === $customer->id;
    });
});

it('does not reject Admin-triggered manual override deployment inside RunAtomicDeploymentJob, but aborts webhook-triggered job when feature is disabled', function (): void {
    $features = PanelFeature::defaults();
    $features[PanelFeature::AtomicDeployment->value] = false;

    $pkg = p2Package('NoDeployJob', features: $features);
    $customer = p2User('user', package: $pkg);
    $domain = p2Domain($customer, 'jobcheck.example.test');

    $config = DomainDeploymentConfig::create([
        'domain_id' => $domain->id,
        'mode' => 'atomic',
        'branch' => 'main',
        'repo_url' => 'https://github.com/acme/demo.git',
        'webhook_token' => 'tok_'.Str::random(32),
    ]);

    // 1. Webhook-triggered deployment is aborted inside RunAtomicDeploymentJob
    $webhookDeployment = DomainDeployment::create([
        'domain_id' => $domain->id,
        'release_id' => '20261129_000001',
        'branch' => 'main',
        'trigger_type' => 'webhook',
        'status' => 'queued',
    ]);

    $driver = Mockery::mock(DeploymentDriverInterface::class);
    $driver->shouldNotReceive('runAtomicDeploy');

    (new RunAtomicDeploymentJob($config, $webhookDeployment))->handle(
        builder: app(\App\Domains\Deployment\Actions\BuildDeploymentPayloadAction::class),
        deployDriver: $driver,
    );

    expect($webhookDeployment->fresh()->status)->toBe('failed')
        ->and($webhookDeployment->fresh()->error_summary)->toContain('Atomic deployment feature is not enabled');

    // 2. Manual (Admin-override) deployment is NOT rejected by feature gate in job
    $manualDeployment = DomainDeployment::create([
        'domain_id' => $domain->id,
        'release_id' => '20261129_000002',
        'branch' => 'main',
        'trigger_type' => 'manual',
        'status' => 'queued',
    ]);

    $manualDriver = Mockery::mock(DeploymentDriverInterface::class);
    $manualDriver->shouldReceive('runAtomicDeploy')->once()->andReturn([
        'exit_code' => 0,
        'output' => json_encode(['commit_sha' => 'abc1234'], JSON_THROW_ON_ERROR),
        'error_output' => '',
        'cancelled' => false,
    ]);

    (new RunAtomicDeploymentJob($config, $manualDeployment))->handle(
        builder: app(\App\Domains\Deployment\Actions\BuildDeploymentPayloadAction::class),
        deployDriver: $manualDriver,
    );

    expect($manualDeployment->fresh()->status)->toBe('active');
});

it('enforces downgrade-safe quotas: over-quota user can view/edit/delete existing resources, is blocked on create, and failed/deleting records do not consume quota', function (): void {
    $pkg = p2Package('TightQuota', ['max_domains' => 1, 'max_databases' => 1]);
    $user = p2User('user', package: $pkg);

    // User already has 2 active domains (e.g. after downgrade from 5 -> 1)
    $d1 = p2Domain($user, 'first.example.test', status: 'active');
    $d2 = p2Domain($user, 'second.example.test', status: 'active');

    $vhostDriver = Mockery::mock(VhostDriverInterface::class);
    $vhostDriver->shouldReceive('getSize')->andReturn(0);
    $vhostDriver->shouldReceive('delete')->andReturn(['status' => 'success']);
    app()->instance(VhostDriverInterface::class, $vhostDriver);

    $sslDriver = Mockery::mock(SslDriverInterface::class);
    app()->instance(SslDriverInterface::class, $sslDriver);

    $phpDriver = Mockery::mock(PhpRuntimeDriverInterface::class);
    $phpDriver->shouldReceive('listVersions')->andReturn([]);
    app()->instance(PhpRuntimeDriverInterface::class, $phpDriver);

    // 1. Blocked from creating a new domain
    $createAction = new CreateDomainAction($vhostDriver, $sslDriver);
    expect(fn () => $createAction->handle($user, ['domain' => 'third.example.test'], $user))
        ->toThrow(ValidationException::class);

    // 2. Can still VIEW existing domain
    $this->actingAs($user)
        ->get("/domains/{$d1->id}/manage")
        ->assertOk();

    // 3. Can still EDIT existing domain
    $this->actingAs($user)
        ->put("/domains/{$d1->id}", ['public_path' => 'public'])
        ->assertRedirect();

    // 4. Can still DELETE existing domain
    $this->actingAs($user)
        ->delete("/domains/{$d2->id}")
        ->assertRedirect('/domains');

    expect(Domain::find($d2->id))->toBeNull();

    // 5. Failed and deleting records do NOT consume quota
    $d1->delete();
    p2Domain($user, 'broken.example.test', status: 'failed');
    p2Domain($user, 'removing.example.test', status: 'deleting');

    $quotaGate = app(QuotaGate::class);
    expect($quotaGate->activeDomainCount($user))->toBe(0);

    // Creating a new active domain succeeds when only failed/deleting records exist
    $vhostDriver->shouldReceive('create')->once()->andReturn(['status' => 'success']);
    $created = $createAction->handle($user, ['domain' => 'fresh.example.test', 'ssl_enabled' => false], $user);
    expect($created['domain']->domain)->toBe('fresh.example.test');
});

it('prevents deleting a package that still has assigned users via action, HTTP, and direct model delete', function (): void {
    $pkg = p2Package('InUsePlan');
    $user = p2User('user', package: $pkg);
    $admin = p2User('admin');

    expect($user->package_id)->toBe($pkg->id);

    // 1. Via DeletePackageAction
    expect(fn () => (new DeletePackageAction)->handle($pkg, $admin->id, '127.0.0.1'))
        ->toThrow(DomainException::class);

    // 2. Via HTTP controller
    $this->actingAs($admin)
        ->delete("/packages/{$pkg->id}")
        ->assertSessionHas('error');
    expect(Package::find($pkg->id))->not->toBeNull();

    // 3. Via direct Eloquent model delete
    expect(fn () => $pkg->delete())->toThrow(DomainException::class);
    expect(Package::find($pkg->id))->not->toBeNull();
});

it('dispatches SyncUserPackageCapabilitiesJob on OS-backed feature revocation and suspends active FTP accounts', function (): void {
    Bus::fake([SyncUserPackageCapabilitiesJob::class]);

    $fullFeatures = PanelFeature::allEnabled();
    $pkg = p2Package('OsEnabled', features: $fullFeatures);
    $restrictedPkg = p2Package('OsRestricted', features: array_merge($fullFeatures, [
        PanelFeature::Ftp->value => false,
    ]));

    $user = p2User('user', package: $pkg);
    $admin = p2User('admin');

    // 1. Revoking FTP on package update dispatches SyncUserPackageCapabilitiesJob
    $updatedFeatures = $fullFeatures;
    $updatedFeatures[PanelFeature::Ftp->value] = false;

    (new UpdatePackageAction)->handle(
        package: $pkg,
        name: new PackageName($pkg->name),
        quotas: ResourceQuotas::fromArray($pkg->toArray()),
        actorId: $admin->id,
        ipAddress: '127.0.0.1',
        features: $updatedFeatures,
    );

    Bus::assertDispatched(SyncUserPackageCapabilitiesJob::class, function (SyncUserPackageCapabilitiesJob $job) use ($user): bool {
        return $job->userId === $user->id
            && in_array(PanelFeature::Ftp->value, $job->revokedFeatures, true);
    });

    // 2. Reassigning user to a package without FTP dispatches SyncUserPackageCapabilitiesJob
    $pkgWithFtp = p2Package('OsEnabled2', features: $fullFeatures);
    $user->update(['package_id' => $pkgWithFtp->id]);
    Bus::fake([SyncUserPackageCapabilitiesJob::class]);
    $userDriver = Mockery::mock(UserDriverInterface::class);
    $userDriver->shouldReceive('updateQuota')->once()->andReturn(['status' => 'success']);

    (new UpdateUserAction($userDriver))->handle($user->fresh(), [
        'name' => $user->name,
        'email' => $user->email,
        'package_id' => $restrictedPkg->id,
        'ssh_public_key' => $user->ssh_public_key,
    ], $admin, '127.0.0.1');

    Bus::assertDispatched(SyncUserPackageCapabilitiesJob::class, function (SyncUserPackageCapabilitiesJob $job) use ($user): bool {
        return $job->userId === $user->id
            && in_array(PanelFeature::Ftp->value, $job->revokedFeatures, true);
    });

    // 3. Running SyncUserPackageCapabilitiesJob suspends active FTP accounts
    $domain = p2Domain($user, 'ftptest.example.test');
    $ftp = FtpAccount::forceCreate([
        'user_id' => $user->id,
        'domain_id' => $domain->id,
        'username' => $user->username.'_ftp1',
        'password_hash' => 'hash',
        'uid' => 5001,
        'gid' => 5001,
        'dir' => "/home/{$user->username}/ftptest.example.test/public_html",
        'quota_mb' => 0,
        'status' => 'active',
    ]);

    (new SyncUserPackageCapabilitiesJob($user->id, [
        PanelFeature::Ftp->value,
    ]))->handle();

    expect($ftp->fresh()->status)->toBe('suspended');
});

it('exposes auth.features in shared Inertia props and ownerFeatures on domain management pages', function (): void {
    $features = PanelFeature::defaults();
    $features[PanelFeature::Waf->value] = false;
    $features[PanelFeature::AtomicDeployment->value] = false;

    $pkg = p2Package('LimitedCustomer', features: $features);
    $customer = p2User('user', package: $pkg);
    $admin = p2User('admin');
    $domain = p2Domain($customer, 'props.example.test');

    $vhostDriver = Mockery::mock(VhostDriverInterface::class);
    $vhostDriver->shouldReceive('getSize')->andReturn(0);
    app()->instance(VhostDriverInterface::class, $vhostDriver);

    $phpDriver = Mockery::mock(PhpRuntimeDriverInterface::class);
    $phpDriver->shouldReceive('listVersions')->andReturn([]);
    app()->instance(PhpRuntimeDriverInterface::class, $phpDriver);

    // Regular user sees their own package features in auth.features
    $this->actingAs($customer)
        ->get("/domains/{$domain->id}/manage")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('auth.features.domains', true)
            ->where('auth.features.waf', false)
            ->where('auth.features.atomic_deployment', false)
            ->where('ownerFeatures.waf', false)
        );

    // Admin sees all features enabled in auth.features, but customer's plan in ownerFeatures
    $this->actingAs($admin)
        ->get("/domains/{$domain->id}/manage")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('auth.features.waf', true)
            ->where('auth.features.atomic_deployment', true)
            ->where('ownerFeatures.waf', false)
            ->where('ownerFeatures.atomic_deployment', false)
        );
});

it('enforces CreateDatabaseAction through FeatureGate and QuotaGate', function (): void {
    $pkg = p2Package('OneDb', ['max_databases' => 1]);
    $user = p2User('user', package: $pkg);

    $dbDriver = Mockery::mock(DatabaseDriverInterface::class);
    $dbDriver->shouldReceive('createDatabase')->once();

    $action = new CreateDatabaseAction($dbDriver);
    $db = $action->handle(new DatabaseName('app_one'), $user, $user);
    expect($db)->toBeInstanceOf(Database::class);

    // Second creation hits QuotaGate
    expect(fn () => $action->handle(new DatabaseName('app_two'), $user, $user))
        ->toThrow(ValidationException::class);
});

it('executes QuotaGate::withOwnerQuotaLock inside a transaction and enforces limits across domain, subdomain, ftp, and mail actions', function (): void {
    $pkg = p2Package('AtomicQuotaPlan', [
        'disk_quota_mb' => 500,
        'max_domains' => 1,
        'max_subdomains' => 1,
        'max_ftp_accounts' => 1,
        'max_email_accounts' => 2,
    ]);
    $user = p2User('user', package: $pkg);

    // 1. Direct withOwnerQuotaLock runs callback inside a DB transaction and enforces limit
    $quotaGate = app(QuotaGate::class);
    $txLevelInside = 0;
    $result = $quotaGate->withOwnerQuotaLock(
        TenantContext::forSelf($user),
        QuotaGate::RESOURCE_DOMAINS,
        function () use (&$txLevelInside): string {
            $txLevelInside = DB::transactionLevel();

            return 'ok';
        },
        errorField: 'domain',
    );
    expect($result)->toBe('ok')->and($txLevelInside)->toBeGreaterThan(0);

    // 2. CreateDomainAction enforces max_domains = 1 atomically
    $vhostDriver = Mockery::mock(VhostDriverInterface::class);
    $vhostDriver->shouldReceive('create')->twice()->andReturn(['status' => 'success']);
    $sslDriver = Mockery::mock(SslDriverInterface::class);

    $createDomain = new CreateDomainAction($vhostDriver, $sslDriver);
    $createdDomain = $createDomain->handle($user, ['domain' => 'atomic1.example.test', 'ssl_enabled' => false], $user)['domain'];
    expect(fn () => $createDomain->handle($user, ['domain' => 'atomic2.example.test', 'ssl_enabled' => false], $user))
        ->toThrow(ValidationException::class);

    // 3. CreateSubdomainAction enforces max_subdomains = 1 atomically
    $createSubdomain = new CreateSubdomainAction($vhostDriver, $sslDriver);
    $createSubdomain->handle($createdDomain, 'sub1', $user, ['ssl_enabled' => false]);
    expect(fn () => $createSubdomain->handle($createdDomain, 'sub2', $user, ['ssl_enabled' => false]))
        ->toThrow(ValidationException::class);

    // 4. CreateFtpAccountAction enforces max_ftp_accounts = 1 atomically
    $ftpDriver = Mockery::mock(FtpDriverInterface::class);
    $ftpDriver->shouldReceive('ensureDirectory')->once();
    $ftpDriver->shouldReceive('resolveUidGid')->andReturn(['uid' => 5001, 'gid' => 5001]);

    $createFtp = new CreateFtpAccountAction($ftpDriver);
    $createFtp->handle($createdDomain, ['username' => 'ftp1', 'password' => 'StrongPass123!', 'dir' => ''], $user);
    expect(fn () => $createFtp->handle($createdDomain, ['username' => 'ftp2', 'password' => 'StrongPass123!', 'dir' => ''], $user))
        ->toThrow(ValidationException::class);

    // 5. CreateMailAccountAction enforces both max_email_accounts and aggregate disk_quota_mb atomically
    $mailDomain = MailDomain::forceCreate([
        'user_id' => $user->id,
        'domain' => 'atomic1.example.test',
        'ownership_source' => 'webserver',
    ]);
    $createMail = new CreateMailAccountAction(app(AuditLoggerInterface::class));
    $createMail->execute($user, $mailDomain, new EmailAddress('a@atomic1.example.test'), 'StrongPass123!', new MailQuotaMb(300));

    // Aggregate quota (300 + 250 = 550 > 500 MB) rejected inside lock
    expect(fn () => $createMail->execute($user, $mailDomain, new EmailAddress('b@atomic1.example.test'), 'StrongPass123!', new MailQuotaMb(250)))
        ->toThrow(ValidationException::class);

    // Fits within aggregate quota (300 + 200 = 500 MB)
    $createMail->execute($user, $mailDomain, new EmailAddress('b@atomic1.example.test'), 'StrongPass123!', new MailQuotaMb(200));

    // 3rd account exceeds max_email_accounts = 2
    expect(fn () => $createMail->execute($user, $mailDomain, new EmailAddress('c@atomic1.example.test'), 'StrongPass123!', new MailQuotaMb(10)))
        ->toThrow(ValidationException::class);
});

it('revokes FTP sessions via disconnectUser and suspends Mail accounts with session eviction in SyncUserPackageCapabilitiesJob', function (): void {
    // PanelFeature::osBacked() includes Ftp and Mail, and intentionally excludes Databases
    expect(PanelFeature::osBacked())->toContain(PanelFeature::Ftp, PanelFeature::Mail)
        ->not->toContain(PanelFeature::Databases);

    $pkg = p2Package('OsRevokePlan', features: PanelFeature::allEnabled());
    $user = p2User('user', package: $pkg);
    $domain = p2Domain($user, 'revoke.example.test');

    $ftp = FtpAccount::forceCreate([
        'user_id' => $user->id,
        'domain_id' => $domain->id,
        'username' => $user->username.'_deploy',
        'password_hash' => 'hash',
        'uid' => 5001,
        'gid' => 5001,
        'dir' => "/home/{$user->username}/revoke.example.test/public_html",
        'quota_mb' => 0,
        'status' => 'active',
    ]);

    $mailDomain = MailDomain::forceCreate([
        'user_id' => $user->id,
        'domain' => 'revoke.example.test',
        'ownership_source' => 'webserver',
    ]);
    $mailAccount = MailAccount::create([
        'mail_domain_id' => $mailDomain->id,
        'local_part' => 'info',
        'email' => 'info@revoke.example.test',
        'password_hash' => '{ARGON2ID}dummy',
        'quota_mb' => 256,
        'used_bytes' => 0,
        'active' => true,
        'allow_imap' => true,
        'allow_pop3' => true,
        'allow_smtp' => true,
    ]);

    $ftpDriver = Mockery::mock(FtpDriverInterface::class);
    $ftpDriver->shouldReceive('disconnectUser')->once()->with($ftp->username)->andReturn(['disconnected' => 1]);
    app()->instance(FtpDriverInterface::class, $ftpDriver);

    $mailDriver = Mockery::mock(MailServerDriverInterface::class);
    $mailDriver->shouldReceive('evictSession')->once()->with('info@revoke.example.test')->andReturn([]);
    app()->instance(MailServerDriverInterface::class, $mailDriver);

    $moduleRegistry = Mockery::mock(ModuleRegistryQueryInterface::class);
    $moduleRegistry->shouldReceive('isActive')->with('mail_core')->andReturn(true);
    app()->instance(ModuleRegistryQueryInterface::class, $moduleRegistry);

    (new SyncUserPackageCapabilitiesJob($user->id, [
        PanelFeature::Ftp->value,
        PanelFeature::Mail->value,
    ]))->handle();

    expect($ftp->fresh()->status)->toBe('suspended')
        ->and((bool) $mailAccount->fresh()->active)->toBeFalse();
});
