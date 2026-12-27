<?php

declare(strict_types=1);

use App\Domains\Backup\Contracts\BackupDriverInterface;
use App\Domains\Backup\Models\Backup;
use App\Domains\Backup\Models\BackupSchedule;
use App\Domains\Database\Actions\CreateDatabaseAction;
use App\Domains\Database\Actions\CreateDatabaseUserAction;
use App\Domains\Database\Actions\GrantDatabaseAccessAction;
use App\Domains\Database\Contracts\DatabaseDriverInterface;
use App\Domains\Database\Models\Database;
use App\Domains\Database\Models\DatabaseUser;
use App\Domains\Database\ValueObjects\DatabaseName;
use App\Domains\Database\ValueObjects\DatabaseUsername;
use App\Domains\Deployment\Models\DomainDeploymentConfig;
use App\Domains\Deployment\Models\DomainDeploymentHook;
use App\Domains\Identity\Models\User;
use App\Domains\Mail\Contracts\MailFilterDriverInterface;
use App\Domains\Mail\Contracts\MailServerDriverInterface;
use App\Domains\Mail\Models\MailAccount;
use App\Domains\Mail\Models\MailAlias;
use App\Domains\Mail\Models\MailDomain;
use App\Domains\Shared\Contracts\ModuleRegistryQueryInterface;
use App\Domains\SourceControl\Contracts\GitProviderDriverInterface;
use App\Domains\SourceControl\Enums\GitProviderStatus;
use App\Domains\SourceControl\Models\GitProvider;
use App\Domains\WebServer\Contracts\FtpDriverInterface;
use App\Domains\WebServer\Contracts\SslDriverInterface;
use App\Domains\WebServer\Models\Domain;
use App\Domains\WebServer\Models\FtpAccount;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function p1bUser(string $role = 'user', ?string $username = null): User
{
    return User::factory()->create([
        'username' => $username ?? $role.'_'.Str::lower(Str::random(6)),
        'role' => $role,
        'status' => 'active',
    ]);
}

function p1bDomain(User $owner, string $fqdn): Domain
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

function p1bEnableModules(array $activeModules): void
{
    $mock = Mockery::mock(ModuleRegistryQueryInterface::class);
    $mock->shouldReceive('isActive')
        ->andReturnUsing(fn (string $slug): bool => in_array($slug, $activeModules, true));
    $mock->shouldReceive('activeDriver')->andReturn(null);
    app()->instance(ModuleRegistryQueryInterface::class, $mock);
}

it('isolates Backup restore and delete endpoints across tenants and rejects untrusted raw paths', function (): void {
    $admin = p1bUser('admin');
    $owner = p1bUser('user');
    $other = p1bUser('user');

    $backupDriver = Mockery::mock(BackupDriverInterface::class);
    $backupDriver->shouldReceive('restoreBackup')->andReturn(['status' => 'success']);
    app()->instance(BackupDriverInterface::class, $backupDriver);

    $backup = Backup::forceCreate([
        'user_id' => $owner->id,
        'filename' => 'owner-backup.tar.gz',
        'path' => "/home/{$owner->username}/backups/owner-backup.tar.gz",
        'size_bytes' => 2048,
        'type' => 'manual',
        'status' => 'active',
    ]);

    assertTenantIsolated(
        method: 'POST',
        uri: '/backups/restore',
        owner: $owner,
        otherUser: $other,
        admin: $admin,
        payload: ['backup_path' => $backup->path],
        expectedOwnerStatus: 302,
        expectedAdminStatus: 302,
    );

    // Raw untrusted path with no matching Backup record returns 404
    $this->actingAs($owner)
        ->post('/backups/restore', ['backup_path' => '/etc/passwd'])
        ->assertNotFound();

    // User B cannot delete User A's backup
    $this->actingAs($other)
        ->delete("/backups/{$backup->id}")
        ->assertForbidden();

    // Admin can delete User A's backup
    $this->actingAs($admin)
        ->delete("/backups/{$backup->id}")
        ->assertRedirect();

    $this->assertDatabaseMissing('backups', ['id' => $backup->id]);
});

it('isolates BackupSchedule delete endpoint across tenants', function (): void {
    $admin = p1bUser('admin');
    $owner = p1bUser('user');
    $other = p1bUser('user');

    $backupDriver = Mockery::mock(BackupDriverInterface::class);
    $backupDriver->shouldReceive('removeSchedule')->andReturn(['status' => 'success']);
    app()->instance(BackupDriverInterface::class, $backupDriver);

    $schedule = BackupSchedule::forceCreate([
        'user_id' => $owner->id,
        'frequency' => 'daily',
        'retention_count' => 7,
        'destination' => 'local',
        'is_active' => true,
    ]);

    $this->actingAs($other)
        ->delete("/backups/schedules/{$schedule->id}")
        ->assertForbidden();

    $this->actingAs($admin)
        ->delete("/backups/schedules/{$schedule->id}")
        ->assertRedirect();

    $this->assertDatabaseMissing('backup_schedules', ['id' => $schedule->id]);
});

it('isolates Database, DatabaseUser, and phpMyAdmin SSO endpoints across tenants', function (): void {
    $admin = p1bUser('admin');
    $owner = p1bUser('user');
    $other = p1bUser('user');

    $dbDriver = Mockery::mock(DatabaseDriverInterface::class);
    $dbDriver->shouldReceive('changePassword')->andReturn(['status' => 'success']);
    $dbDriver->shouldReceive('deleteDatabase')->andReturn(['status' => 'success']);
    $dbDriver->shouldReceive('deleteUser')->andReturn(['status' => 'success']);
    app()->instance(DatabaseDriverInterface::class, $dbDriver);

    $database = Database::forceCreate([
        'user_id' => $owner->id,
        'db_name' => "{$owner->username}_app",
        'size_bytes' => 0,
    ]);

    $dbUser = DatabaseUser::forceCreate([
        'user_id' => $owner->id,
        'database_id' => $database->id,
        'db_username' => "{$owner->username}_user1",
        'host' => 'localhost',
    ]);

    assertTenantIsolated(
        method: 'POST',
        uri: "/databases/users/{$dbUser->id}/password",
        owner: $owner,
        otherUser: $other,
        admin: $admin,
        payload: ['password' => 'NewSecretPass123!'],
        expectedOwnerStatus: 302,
        expectedAdminStatus: 302,
    );

    $this->actingAs($other)->delete("/databases/{$database->id}")->assertForbidden();
    $this->actingAs($other)->delete("/databases/users/{$dbUser->id}")->assertForbidden();
    $this->actingAs($other)->post('/phpmyadmin/sso')->assertForbidden();
    $this->actingAs($admin)->get('/phpmyadmin/sso')->assertStatus(405);
});

it('blocks cross-tenant resource attachment in Database actions', function (): void {
    $owner = p1bUser('user');
    $other = p1bUser('user');

    $otherDomain = p1bDomain($other, 'other-db.test');
    $otherDb = Database::forceCreate([
        'user_id' => $other->id,
        'db_name' => "{$other->username}_secret",
        'size_bytes' => 0,
    ]);
    $ownerDbUser = DatabaseUser::forceCreate([
        'user_id' => $owner->id,
        'db_username' => "{$owner->username}_u1",
        'host' => 'localhost',
    ]);

    $dbDriver = Mockery::mock(DatabaseDriverInterface::class);
    app()->instance(DatabaseDriverInterface::class, $dbDriver);

    expect(fn () => (new CreateDatabaseAction($dbDriver))->handle(
        DatabaseName::fromString("{$owner->username}_db1"),
        $owner,
        $owner,
        $otherDomain->id,
    ))->toThrow(AuthorizationException::class);

    expect(fn () => (new CreateDatabaseUserAction($dbDriver))->handle(
        DatabaseUsername::fromString("{$owner->username}_u2"),
        'SecretPass123!',
        $owner,
        $owner,
        $otherDb->id,
    ))->toThrow(AuthorizationException::class);

    expect(fn () => (new GrantDatabaseAccessAction($dbDriver))->handle(
        DatabaseUsername::fromString($ownerDbUser->db_username),
        $otherDb,
        $owner,
    ))->toThrow(AuthorizationException::class);
});

it('isolates Mail domains, accounts, forwarders, and spam policy endpoints across tenants', function (): void {
    p1bEnableModules(['mail_core', 'mail_filter']);

    $admin = p1bUser('admin');
    $owner = p1bUser('user');
    $other = p1bUser('user');

    $mailDriver = Mockery::mock(MailServerDriverInterface::class);
    $mailDriver->shouldReceive('syncAccount')->andReturnNull();
    $mailDriver->shouldReceive('evictSession')->andReturnNull();
    $mailDriver->shouldReceive('reconcile')->andReturn([]);
    app()->instance(MailServerDriverInterface::class, $mailDriver);

    $filterDriver = Mockery::mock(MailFilterDriverInterface::class);
    $filterDriver->shouldReceive('setDomainPolicy')->andReturnNull();
    app()->instance(MailFilterDriverInterface::class, $filterDriver);

    $mailDomain = MailDomain::forceCreate([
        'user_id' => $owner->id,
        'domain' => 'mail-iso.test',
        'ownership_source' => 'webserver',
        'active' => true,
        'default_quota_mb' => 1024,
        'max_accounts' => 10,
    ]);

    $mailAccount = MailAccount::create([
        'mail_domain_id' => $mailDomain->id,
        'local_part' => 'info',
        'email' => 'info@mail-iso.test',
        'password_hash' => 'hash',
        'quota_mb' => 512,
        'active' => true,
        'allow_imap' => true,
        'allow_pop3' => true,
        'allow_smtp' => true,
    ]);

    $mailAlias = MailAlias::create([
        'mail_domain_id' => $mailDomain->id,
        'source_email' => 'sales@mail-iso.test',
        'destination_email' => 'info@mail-iso.test',
        'is_catch_all' => false,
        'active' => true,
    ]);

    assertTenantIsolated(
        method: 'PUT',
        uri: "/email/domains/{$mailDomain->id}/spam-policy",
        owner: $owner,
        otherUser: $other,
        admin: $admin,
        payload: [
            'spam_filter_enabled' => true,
            'spam_header_score' => 5.0,
            'spam_reject_score' => 15.0,
        ],
        expectedOwnerStatus: 302,
        expectedAdminStatus: 302,
    );

    $this->actingAs($other)->put("/email/domains/{$mailDomain->id}", ['active' => false])->assertForbidden();
    $this->actingAs($other)->delete("/email/domains/{$mailDomain->id}")->assertForbidden();
    $this->actingAs($other)->put("/email/accounts/{$mailAccount->id}", ['quota_mb' => 256])->assertForbidden();
    $this->actingAs($other)->delete("/email/accounts/{$mailAccount->id}")->assertForbidden();
    $this->actingAs($other)->put("/email/forwarders/{$mailAlias->id}", ['active' => false])->assertForbidden();
    $this->actingAs($other)->delete("/email/forwarders/{$mailAlias->id}")->assertForbidden();
});

it('isolates FTP, Deployment Env, Deployment Hooks, and Security SSL endpoints across tenants', function (): void {
    p1bEnableModules(['ftp']);

    $admin = p1bUser('admin');
    $owner = p1bUser('user');
    $other = p1bUser('user');

    $domain = p1bDomain($owner, 'site-iso.test');

    $ftpDriver = Mockery::mock(FtpDriverInterface::class);
    $ftpDriver->shouldReceive('ensureDirectory')->andReturnNull();
    app()->instance(FtpDriverInterface::class, $ftpDriver);

    $ftpAccount = FtpAccount::forceCreate([
        'user_id' => $owner->id,
        'domain_id' => $domain->id,
        'username' => "{$owner->username}_ftp1",
        'password_hash' => 'hash',
        'uid' => 1001,
        'gid' => 1001,
        'dir' => "/home/{$owner->username}/site-iso.test/public_html",
        'quota_mb' => 100,
        'status' => 'active',
    ]);

    assertTenantIsolated(
        method: 'PUT',
        uri: "/ftp/{$ftpAccount->id}",
        owner: $owner,
        otherUser: $other,
        admin: $admin,
        payload: ['home_directory' => 'uploads', 'disk_quota' => 250],
        expectedOwnerStatus: 302,
        expectedAdminStatus: 302,
    );

    // Deployment .env isolation (previously unguarded!)
    Process::fake(['*' => Process::result(output: 'APP_ENV=production')]);

    assertTenantIsolated(
        method: 'GET',
        uri: "/domains/{$domain->id}/deploy/env",
        owner: $owner,
        otherUser: $other,
        admin: $admin,
        expectedOwnerStatus: 200,
        expectedAdminStatus: 200,
    );

    $this->actingAs($other)
        ->put("/domains/{$domain->id}/deploy/env", ['content' => 'HACKED=1'])
        ->assertForbidden();

    // Deployment pipeline hooks isolation
    $config = DomainDeploymentConfig::create([
        'domain_id' => $domain->id,
        'webhook_token' => Str::random(40),
        'php_version' => '83',
    ]);
    $hook = DomainDeploymentHook::create([
        'config_id' => $config->id,
        'name' => 'Build',
        'script' => 'npm run build',
        'slot' => 'after_install',
        'sort_order' => 1,
        'is_active' => true,
    ]);

    assertTenantIsolated(
        method: 'GET',
        uri: "/domains/{$domain->id}/deploy/pipeline",
        owner: $owner,
        otherUser: $other,
        admin: $admin,
        expectedOwnerStatus: 200,
        expectedAdminStatus: 200,
    );

    $this->actingAs($other)
        ->delete("/domains/{$domain->id}/deploy/hooks/{$hook->id}")
        ->assertForbidden();

    // Security SSL renewal isolation
    $sslDriver = Mockery::mock(SslDriverInterface::class);
    $sslDriver->shouldReceive('renew')->andReturn(['status' => 'success']);
    app()->instance(SslDriverInterface::class, $sslDriver);

    assertTenantIsolated(
        method: 'POST',
        uri: "/security/ssl/{$domain->id}/renew",
        owner: $owner,
        otherUser: $other,
        admin: $admin,
        expectedOwnerStatus: 302,
        expectedAdminStatus: 302,
    );
});

it('isolates GitProvider endpoints across tenants', function (): void {
    $admin = p1bUser('admin');
    $owner = p1bUser('user');
    $other = p1bUser('user');

    $provider = GitProvider::forceCreate([
        'uuid' => (string) Str::uuid(),
        'user_id' => $owner->id,
        'provider' => 'github_app',
        'label' => 'Owner GitHub',
        'base_url' => 'https://api.github.com',
        'external_app_id' => '99001',
        'external_app_slug' => 'owner-gh-app',
        'external_account_login' => $owner->username,
        'external_account_type' => 'User',
        'installation_id' => 77001,
        'credentials' => ['pem' => 'test', 'client_id' => 'cid', 'client_secret' => 'csec'],
        'webhook_secret' => 'whsec_test',
        'status' => GitProviderStatus::Active,
    ]);

    $driver = Mockery::mock(GitProviderDriverInterface::class);
    $driver->shouldReceive('listRepositories')->andReturn([]);
    $driver->shouldReceive('bustRepositoriesCache')->andReturnNull();
    app()->instance(GitProviderDriverInterface::class, $driver);

    assertTenantIsolated(
        method: 'GET',
        uri: "/settings/source-control/providers/{$provider->id}/repositories",
        owner: $owner,
        otherUser: $other,
        admin: $admin,
        expectedOwnerStatus: 200,
        expectedAdminStatus: 200,
    );

    // User B cannot disconnect User A's provider; Admin CAN disconnect it
    $this->actingAs($other)
        ->delete("/settings/source-control/providers/{$provider->id}")
        ->assertForbidden();

    $this->actingAs($admin)
        ->delete("/settings/source-control/providers/{$provider->id}")
        ->assertRedirect();

    $this->assertDatabaseMissing('git_providers', ['id' => $provider->id]);
});
