<?php

namespace Tests\Feature\Actions\Backup;

use App\Domains\Backup\Actions\AddBackupScheduleAction;
use App\Domains\Backup\Actions\CreateBackupAction;
use App\Domains\Backup\Actions\RemoveBackupScheduleAction;
use App\Domains\Backup\Actions\RestoreBackupAction;
use App\Domains\Backup\Contracts\BackupDriverInterface;
use App\Domains\Backup\Models\Backup;
use App\Domains\Backup\Models\BackupSchedule;
use App\Domains\Backup\ValueObjects\BackupFrequency;
use App\Domains\Backup\ValueObjects\RetentionCount;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\ValueObjects\SystemPath;
use App\Exceptions\System\LcCliException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class BackupActionsTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $package = Package::create([
            'name' => 'Standard',
            'disk_quota_mb' => 2000,
            'bandwidth_mb' => 10000,
            'max_domains' => 5,
            'max_subdomains' => 5,
            'max_databases' => 5,
            'max_ftp_accounts' => 5,
        ]);

        $this->user = User::factory()->create([
            'package_id' => $package->id,
            'username' => 'backupuser',
        ]);
    }

    public function test_create_backup_action(): void
    {
        $cliMock = Mockery::mock(BackupDriverInterface::class);
        $cliMock->shouldReceive('createBackup')
            ->once()
            ->withArgs(fn (string $username): bool => $username === 'backupuser')
            ->andReturn([
                'filename' => 'backup-backupuser-20261111_120000.tar.gz',
                'path' => '/home/backupuser/backups/backup-backupuser-20261111_120000.tar.gz',
                'size_bytes' => 1048576,
            ]);

        $this->app->instance(BackupDriverInterface::class, $cliMock);
        $action = new CreateBackupAction($cliMock);
        $backup = $action->handle($this->user, $this->user, '127.0.0.1');

        $this->assertInstanceOf(Backup::class, $backup);
        $this->assertDatabaseHas('backups', [
            'user_id' => $this->user->id,
            'filename' => 'backup-backupuser-20261111_120000.tar.gz',
            'path' => '/home/backupuser/backups/backup-backupuser-20261111_120000.tar.gz',
            'size_bytes' => 1048576,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->user->id,
            'action' => 'backup.create',
            'ip_address' => '127.0.0.1',
        ]);
    }

    public function test_create_backup_action_handles_cli_failure(): void
    {
        $cliMock = Mockery::mock(BackupDriverInterface::class);
        $cliMock->shouldReceive('createBackup')
            ->once()
            ->withArgs(fn (string $username): bool => $username === 'backupuser')
            ->andThrow(new LcCliException('Backup creation failed.', 'backup', ['create', 'backupuser']));

        $this->expectException(LcCliException::class);

        $this->app->instance(BackupDriverInterface::class, $cliMock);
        $action = new CreateBackupAction($cliMock);
        $action->handle($this->user, $this->user);

        $this->assertDatabaseHas('backups', [
            'user_id' => $user->id,
            'status' => 'failed',
        ]);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_restore_backup_action(): void
    {
        $path = new SystemPath('/home/backupuser/backups/backup.tar.gz');
        $backup = Backup::forceCreate([
            'user_id' => $this->user->id,
            'filename' => 'backup.tar.gz',
            'path' => $path->fullPath,
            'size_bytes' => 1024,
            'type' => 'manual',
            'status' => 'active',
        ]);

        $cliMock = Mockery::mock(BackupDriverInterface::class);
        $cliMock->shouldReceive('restoreBackup')
            ->once()
            ->with(
                Mockery::on(fn ($arg) => $arg instanceof SystemPath && $arg->fullPath === $path->fullPath),
                'backupuser'
            )
            ->andReturn(['status' => 'success']);

        $this->app->instance(BackupDriverInterface::class, $cliMock);
        $action = new RestoreBackupAction($cliMock);
        $res = $action->handle($backup, $this->user, '127.0.0.1');

        $this->assertEquals(['status' => 'queued', 'path' => $path->fullPath], $res);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->user->id,
            'action' => 'backup.restore',
            'command' => "lc-cli backup restore {$path->fullPath} backupuser",
        ]);
    }

    public function test_add_backup_schedule_action(): void
    {
        $frequency = new BackupFrequency('daily');
        $retention = new RetentionCount(7);

        $cliMock = Mockery::mock(BackupDriverInterface::class);
        $cliMock->shouldReceive('addSchedule')
            ->once()
            ->with(
                'backupuser',
                Mockery::on(fn ($arg) => $arg instanceof BackupFrequency && $arg->value === 'daily'),
                Mockery::on(fn ($arg) => $arg instanceof RetentionCount && $arg->value === 7)
            )
            ->andReturn(['status' => 'success']);

        $action = new AddBackupScheduleAction($cliMock);
        $schedule = $action->handle($this->user, $frequency, $retention, 'local', $this->user, '127.0.0.1');

        $this->assertInstanceOf(BackupSchedule::class, $schedule);
        $this->assertDatabaseHas('backup_schedules', [
            'user_id' => $this->user->id,
            'frequency' => 'daily',
            'retention_count' => 7,
            'destination' => 'local',
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->user->id,
            'action' => 'backup.schedule.add',
        ]);
    }

    public function test_remove_backup_schedule_action(): void
    {
        $schedule = BackupSchedule::forceCreate([
            'user_id' => $this->user->id,
            'frequency' => 'weekly',
            'retention_count' => 4,
            'destination' => 'local',
            'is_active' => true,
        ]);

        $cliMock = Mockery::mock(BackupDriverInterface::class);
        $cliMock->shouldReceive('removeSchedule')
            ->once()
            ->with('backupuser')
            ->andReturn(['status' => 'success']);

        $action = new RemoveBackupScheduleAction($cliMock);
        $action->handle($schedule, $this->user, '127.0.0.1');

        $this->assertDatabaseMissing('backup_schedules', ['id' => $schedule->id]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->user->id,
            'action' => 'backup.schedule.remove',
        ]);
    }
}
