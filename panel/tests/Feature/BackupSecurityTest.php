<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Backup\Contracts\BackupDriverInterface;
use App\Domains\Backup\Models\Backup;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class BackupSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected Package $package;

    protected function setUp(): void
    {
        parent::setUp();

        $this->package = Package::create([
            'name' => 'Standard',
            'disk_quota_mb' => 2000,
            'bandwidth_mb' => 10000,
            'max_domains' => 5,
            'max_subdomains' => 5,
            'max_databases' => 5,
            'max_ftp_accounts' => 5,
            'feature_backups' => true,
        ]);
    }

    public function test_reseller_with_users_view_only_lists_own_and_child_backups(): void
    {
        $reseller = User::factory()->create([
            'username' => 'reseller1',
            'role' => 'reseller',
            'package_id' => $this->package->id,
        ]);

        $child = User::factory()->create([
            'username' => 'childuser1',
            'role' => 'user',
            'reseller_id' => $reseller->id,
            'package_id' => $this->package->id,
        ]);

        $unrelated = User::factory()->create([
            'username' => 'otheruser1',
            'role' => 'user',
            'package_id' => $this->package->id,
        ]);

        $driverMock = Mockery::mock(BackupDriverInterface::class);
        $driverMock->shouldReceive('listBackups')
            ->once()
            ->withArgs(function (mixed $arg) use ($reseller, $child, $unrelated): bool {
                return is_array($arg)
                    && in_array($reseller->username, $arg, true)
                    && in_array($child->username, $arg, true)
                    && ! in_array($unrelated->username, $arg, true);
            })
            ->andReturn([]);

        $this->app->instance(BackupDriverInterface::class, $driverMock);

        $response = $this->actingAs($reseller)->get('/backups');
        $response->assertStatus(200);
    }

    public function test_admin_lists_all_backups(): void
    {
        $admin = User::factory()->create([
            'username' => 'rootadmin',
            'role' => 'admin',
            'package_id' => $this->package->id,
        ]);

        $driverMock = Mockery::mock(BackupDriverInterface::class);
        $driverMock->shouldReceive('listBackups')
            ->once()
            ->with(null)
            ->andReturn([]);

        $this->app->instance(BackupDriverInterface::class, $driverMock);

        $response = $this->actingAs($admin)->get('/backups');
        $response->assertStatus(200);
    }

    public function test_reseller_cannot_restore_unrelated_tenant_backup(): void
    {
        $reseller = User::factory()->create([
            'username' => 'reseller2',
            'role' => 'reseller',
            'package_id' => $this->package->id,
        ]);

        $unrelated = User::factory()->create([
            'username' => 'victim1',
            'role' => 'user',
            'package_id' => $this->package->id,
        ]);

        $backup = Backup::forceCreate([
            'user_id' => $unrelated->id,
            'filename' => 'backup-victim1-20261206_000000.tar.gz',
            'path' => '/home/victim1/backups/backup-victim1-20261206_000000.tar.gz',
            'size_bytes' => 1024,
            'type' => 'manual',
            'status' => 'active',
        ]);

        $response = $this->actingAs($reseller)->post('/backups/restore', [
            'backup_path' => $backup->path,
        ]);

        $response->assertStatus(403);
    }
}
