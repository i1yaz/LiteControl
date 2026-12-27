<?php

namespace Tests\Feature\Domains\HostingPlans;

use App\Domains\HostingPlans\Actions\CreatePackageAction;
use App\Domains\HostingPlans\Actions\DeletePackageAction;
use App\Domains\HostingPlans\Actions\UpdatePackageAction;
use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Jobs\SyncUserDiskQuotaJob;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\HostingPlans\Services\QuotaGate;
use App\Domains\HostingPlans\ValueObjects\PackageName;
use App\Domains\HostingPlans\ValueObjects\ResourceQuotas;
use App\Domains\Identity\Acl\Models\ResellerAclProfile;
use App\Domains\Identity\Acl\Models\ResellerProfile;
use App\Domains\Identity\Contracts\UserDriverInterface;
use App\Domains\Identity\Enums\UserRole;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\ValueObjects\LinuxUsername;
use App\Domains\Shared\ValueObjects\TenantContext;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia;
use InvalidArgumentException;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class PackageTest extends TestCase
{
    use RefreshDatabase;

    public function test_package_name_validates_non_empty_and_max_length(): void
    {
        $name = new PackageName('  Starter Plan  ');
        $this->assertSame('Starter Plan', $name->value);

        $this->expectException(InvalidArgumentException::class);
        new PackageName('   ');
    }

    public function test_resource_quotas_validates_ranges(): void
    {
        $quotas = ResourceQuotas::fromArray([
            'disk_quota_mb' => 1024,
            'bandwidth_mb' => 10240,
            'max_domains' => 5,
            'max_subdomains' => 10,
            'max_databases' => 5,
            'max_ftp_accounts' => 5,
            'max_email_accounts' => 10,
        ]);

        $this->assertSame(1024, $quotas->diskQuotaMb);

        $this->expectException(InvalidArgumentException::class);
        ResourceQuotas::fromArray([
            'disk_quota_mb' => 50, // below min 100
            'bandwidth_mb' => 10240,
            'max_domains' => 5,
            'max_subdomains' => 10,
            'max_databases' => 5,
            'max_ftp_accounts' => 5,
            'max_email_accounts' => 10,
        ]);
    }

    public function test_create_update_and_delete_package_actions(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'username' => 'adminuser']);

        $createAction = new CreatePackageAction;
        $updateAction = new UpdatePackageAction;
        $deleteAction = new DeletePackageAction;

        $quotas = ResourceQuotas::fromArray([
            'disk_quota_mb' => 2048,
            'bandwidth_mb' => 20480,
            'max_domains' => 3,
            'max_subdomains' => 5,
            'max_databases' => 3,
            'max_ftp_accounts' => 3,
            'max_email_accounts' => 5,
        ]);

        $package = $createAction->handle(new PackageName('Basic'), $quotas, $admin->id, '127.0.0.1');
        $this->assertDatabaseHas('packages', ['name' => 'Basic', 'disk_quota_mb' => 2048]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'package.create', 'user_id' => $admin->id]);

        $updatedQuotas = ResourceQuotas::fromArray([
            'disk_quota_mb' => 4096,
            'bandwidth_mb' => 20480,
            'max_domains' => 5,
            'max_subdomains' => 5,
            'max_databases' => 3,
            'max_ftp_accounts' => 3,
            'max_email_accounts' => 5,
        ]);

        $updateAction->handle($package, new PackageName('Basic Plus'), $updatedQuotas, $admin->id, '127.0.0.1');
        $this->assertDatabaseHas('packages', ['id' => $package->id, 'name' => 'Basic Plus', 'disk_quota_mb' => 4096]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'package.update', 'user_id' => $admin->id]);

        $deletedName = $deleteAction->handle($package, $admin->id, '127.0.0.1');
        $this->assertSame('Basic Plus', $deletedName);
        $this->assertDatabaseMissing('packages', ['id' => $package->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'package.delete', 'user_id' => $admin->id]);
    }

    public function test_delete_package_action_throws_when_package_has_assigned_users(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'username' => 'adminuser2']);
        $createAction = new CreatePackageAction;
        $deleteAction = new DeletePackageAction;

        $quotas = ResourceQuotas::fromArray([
            'disk_quota_mb' => 1024,
            'bandwidth_mb' => 10240,
            'max_domains' => 1,
            'max_subdomains' => 0,
            'max_databases' => 0,
            'max_ftp_accounts' => 0,
            'max_email_accounts' => 0,
        ]);

        $package = $createAction->handle(new PackageName('Locked'), $quotas, $admin->id, '127.0.0.1');
        User::factory()->create(['package_id' => $package->id, 'username' => 'pkguser']);

        $this->expectException(DomainException::class);
        $deleteAction->handle($package, $admin->id, '127.0.0.1');
    }

    public function test_unlimited_sentinel_zero_is_aligned_across_controller_value_object_and_quota_gate(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'username' => 'sentineladmin']);

        // 1. ResourceQuotas accepts 0 (unlimited) for all fields
        $unlimited = ResourceQuotas::fromArray([
            'disk_quota_mb' => 0,
            'bandwidth_mb' => 0,
            'max_domains' => 0,
            'max_subdomains' => 0,
            'max_databases' => 0,
            'max_ftp_accounts' => 0,
            'max_email_accounts' => 0,
        ]);
        $this->assertSame(0, $unlimited->diskQuotaMb);
        $this->assertSame(0, $unlimited->bandwidthMb);
        $this->assertSame(0, $unlimited->maxDomains);

        // 2. HTTP POST /packages with 0 (unlimited) succeeds without 500
        $this->actingAs($admin)->post('/packages', [
            'name' => 'Unlimited Sentinel Plan',
            'disk_quota_mb' => 0,
            'bandwidth_mb' => 0,
            'max_domains' => 0,
            'max_subdomains' => 0,
            'max_databases' => 0,
            'max_ftp_accounts' => 0,
            'max_email_accounts' => 0,
        ])->assertRedirect('/packages');

        $pkg = Package::where('name', 'Unlimited Sentinel Plan')->firstOrFail();

        // 3. HTTP POST /packages with 50 MB (between 1 and 99) returns 422 validation error, not 500
        $this->actingAs($admin)->post('/packages', [
            'name' => 'Too Small Disk Plan',
            'disk_quota_mb' => 50,
            'bandwidth_mb' => 50,
            'max_domains' => 1,
            'max_subdomains' => 0,
            'max_databases' => 0,
            'max_ftp_accounts' => 0,
            'max_email_accounts' => 0,
        ])->assertSessionHasErrors(['disk_quota_mb', 'bandwidth_mb']);

        // 4. QuotaGate treats 0 as unlimited (does not throw for activeCount = 50)
        $tenant = User::factory()->create(['role' => 'user', 'package_id' => $pkg->id, 'username' => 'unlimtenant']);
        $quotaGate = app(QuotaGate::class);
        $quotaGate->assertCanCreate(TenantContext::forSelf($tenant), QuotaGate::RESOURCE_DOMAINS, 50);
        $quotaGate->assertCanCreate(TenantContext::forSelf($tenant), QuotaGate::RESOURCE_DATABASES, 50);
        $this->assertTrue(true);
    }

    public function test_update_package_action_dispatches_os_disk_quota_sync_only_when_disk_quota_changes(): void
    {
        Bus::fake([SyncUserDiskQuotaJob::class]);

        $admin = User::factory()->create(['role' => UserRole::Admin->value, 'username' => 'quotaadmin']);
        $pkg = Package::create([
            'name' => 'QuotaSyncPlan',
            'disk_quota_mb' => 2048,
            'bandwidth_mb' => 20480,
            'max_domains' => 5,
            'max_subdomains' => 5,
            'max_databases' => 5,
            'max_ftp_accounts' => 5,
            'max_email_accounts' => 5,
            'features' => PanelFeature::defaults(),
        ]);

        $tenant1 = User::factory()->create(['role' => UserRole::User->value, 'package_id' => $pkg->id, 'username' => 'qtenant1']);
        $tenant2 = User::factory()->create(['role' => UserRole::User->value, 'package_id' => $pkg->id, 'username' => 'qtenant2']);
        $adminAssigned = User::factory()->create(['role' => UserRole::Admin->value, 'package_id' => $pkg->id, 'username' => 'qadmin2']);

        $updateAction = new UpdatePackageAction;

        // 1. Unchanged disk_quota_mb -> no SyncUserDiskQuotaJob dispatched
        $updateAction->handle(
            package: $pkg,
            name: new PackageName('QuotaSyncPlan'),
            quotas: ResourceQuotas::fromArray([
                'disk_quota_mb' => 2048,
                'bandwidth_mb' => 40960,
                'max_domains' => 5,
                'max_subdomains' => 5,
                'max_databases' => 5,
                'max_ftp_accounts' => 5,
                'max_email_accounts' => 5,
            ]),
            actorId: $admin->id,
            ipAddress: '127.0.0.1',
        );

        Bus::assertNotDispatched(SyncUserDiskQuotaJob::class);

        // 2. Changed disk_quota_mb -> dispatched for non-admin users only
        $updateAction->handle(
            package: $pkg->fresh(),
            name: new PackageName('QuotaSyncPlan'),
            quotas: ResourceQuotas::fromArray([
                'disk_quota_mb' => 512,
                'bandwidth_mb' => 40960,
                'max_domains' => 5,
                'max_subdomains' => 5,
                'max_databases' => 5,
                'max_ftp_accounts' => 5,
                'max_email_accounts' => 5,
            ]),
            actorId: $admin->id,
            ipAddress: '127.0.0.1',
        );

        Bus::assertDispatched(SyncUserDiskQuotaJob::class, fn (SyncUserDiskQuotaJob $job): bool => $job->userId === $tenant1->id && $job->diskQuotaMb === 512);
        Bus::assertDispatched(SyncUserDiskQuotaJob::class, fn (SyncUserDiskQuotaJob $job): bool => $job->userId === $tenant2->id && $job->diskQuotaMb === 512);
        Bus::assertNotDispatched(SyncUserDiskQuotaJob::class, fn (SyncUserDiskQuotaJob $job): bool => $job->userId === $adminAssigned->id);
    }

    public function test_sync_user_disk_quota_job_invokes_driver_and_logs_warning_on_failure(): void
    {
        $tenant = User::factory()->create(['role' => UserRole::User->value, 'username' => 'syncuser1']);

        $driver = Mockery::mock(UserDriverInterface::class);
        $driver->shouldReceive('updateQuota')
            ->once()
            ->with(Mockery::on(fn (LinuxUsername $u): bool => $u->value === 'syncuser1'), 1024)
            ->andReturn(['status' => 'success']);

        (new SyncUserDiskQuotaJob($tenant->id, 1024))->handle($driver);

        // Failure is caught and logged as structured warning without crashing
        Log::spy();
        $failingDriver = Mockery::mock(UserDriverInterface::class);
        $failingDriver->shouldReceive('updateQuota')
            ->once()
            ->andThrow(new RuntimeException('OS user missing'));

        (new SyncUserDiskQuotaJob($tenant->id, 512))->handle($failingDriver);

        Log::shouldHaveReceived('warning')->once();
    }

    public function test_reseller_packages_index_scopes_users_count_on_global_packages(): void
    {
        $aclProfile = ResellerAclProfile::query()->where('slug', 'agency-full')->firstOrFail();

        $globalPkg = Package::create([
            'name' => 'GlobalCountPlan',
            'disk_quota_mb' => 2048,
            'bandwidth_mb' => 20480,
            'max_domains' => 5,
            'max_subdomains' => 5,
            'max_databases' => 5,
            'max_ftp_accounts' => 5,
            'max_email_accounts' => 5,
            'features' => PanelFeature::allEnabled(),
        ]);

        $admin = User::factory()->create(['role' => UserRole::Admin->value, 'username' => 'cntadmin']);
        $resellerA = User::factory()->create(['role' => UserRole::Reseller->value, 'username' => 'cntresa', 'package_id' => $globalPkg->id]);
        $resellerB = User::factory()->create(['role' => UserRole::Reseller->value, 'username' => 'cntresb', 'package_id' => $globalPkg->id]);

        foreach ([$resellerA, $resellerB] as $reseller) {
            ResellerProfile::create([
                'user_id' => $reseller->id,
                'acl_profile_id' => $aclProfile->id,
                'permission_overrides' => ['grant' => [], 'revoke' => []],
                'allowed_features' => PanelFeature::allEnabled(),
                'max_users' => 10,
                'max_disk_mb' => 50000,
                'max_bandwidth_mb' => 500000,
                'allow_overselling' => false,
            ]);
        }

        // 1 child for resellerA, 2 children for resellerB, 1 root-managed user -> 6 total on globalPkg (incl. 2 resellers)
        $childA = User::factory()->create(['role' => UserRole::User->value, 'username' => 'cntchilda1', 'package_id' => $globalPkg->id]);
        $childA->reseller_id = $resellerA->id;
        $childA->save();

        foreach (['cntchildb1', 'cntchildb2'] as $uname) {
            $c = User::factory()->create(['role' => UserRole::User->value, 'username' => $uname, 'package_id' => $globalPkg->id]);
            $c->reseller_id = $resellerB->id;
            $c->save();
        }

        User::factory()->create(['role' => UserRole::User->value, 'username' => 'cntrootu1', 'package_id' => $globalPkg->id]);

        // Reseller A sees only their own child count (1) on GlobalCountPlan
        $this->actingAs($resellerA)
            ->get('/packages')
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($globalPkg): void {
                $packages = $page->toArray()['props']['packages'];
                $found = collect($packages)->firstWhere('id', $globalPkg->id);
                $this->assertNotNull($found);
                $this->assertSame(1, (int) $found['users_count']);
            });

        // Admin sees the full server-wide count (6) on GlobalCountPlan
        $this->actingAs($admin)
            ->get('/packages')
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($globalPkg): void {
                $packages = $page->toArray()['props']['packages'];
                $found = collect($packages)->firstWhere('id', $globalPkg->id);
                $this->assertNotNull($found);
                $this->assertSame(6, (int) $found['users_count']);
            });
    }
}
