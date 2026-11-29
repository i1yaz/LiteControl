<?php

declare(strict_types=1);

use App\Domains\Database\Contracts\DatabaseDriverInterface;
use App\Domains\Database\Models\Database;
use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\Identity\Acl\Enums\TeamRole;
use App\Domains\Identity\Actions\CreateAccountMemberAction;
use App\Domains\Identity\Actions\DeleteAccountMemberAction;
use App\Domains\Identity\Actions\UpsertResellerProfileAction;
use App\Domains\Identity\Contracts\UserDriverInterface;
use App\Domains\Identity\Enums\UserRole;
use App\Domains\Identity\Models\AccountMember;
use App\Domains\Identity\Models\User;
use App\Domains\Mail\Models\MailDomain;
use App\Domains\PanelConfig\Models\AuditLog;
use App\Domains\Shared\Contracts\ModuleRegistryQueryInterface;
use App\Domains\WebServer\Contracts\VhostDriverInterface;
use App\Domains\WebServer\Models\Domain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function createPackageWithFeatures(array $featureOverrides = []): Package
{
    return Package::create([
        'name' => 'Plan '.uniqid(),
        'disk_quota_mb' => 2048,
        'bandwidth_mb' => 20480,
        'max_domains' => 10,
        'max_subdomains' => 10,
        'max_databases' => 10,
        'max_ftp_accounts' => 10,
        'max_email_accounts' => 10,
        'features' => array_merge(PanelFeature::allEnabled(), $featureOverrides),
    ]);
}

function createEndUserWithPackage(string $username, Package $package): User
{
    $user = new User([
        'name' => ucfirst($username),
        'username' => $username,
        'email' => "{$username}@example.test",
        'password' => Hash::make('password123'),
        'package_id' => $package->id,
        'home_directory' => "/home/{$username}",
        'status' => 'active',
    ]);
    $user->role = UserRole::User;
    $user->reseller_id = null;
    $user->save();

    return $user;
}

function createTeamCollaborator(User $owner, TeamRole $role, string $email): AccountMember
{
    return app(CreateAccountMemberAction::class)->handle(
        accountOwner: $owner,
        data: [
            'name' => "{$role->label()} Member",
            'email' => $email,
            'password' => 'SecretPass123!',
            'role' => $role,
        ],
        actor: $owner,
    );
}

function createDomainForOwner(User $owner, string $domainName): Domain
{
    $domain = new Domain([
        'domain' => $domainName,
        'document_root' => "/home/{$owner->username}/{$domainName}/public_html",
        'php_version' => '83',
        'type' => 'primary',
        'status' => 'active',
    ]);
    $domain->user_id = $owner->id;
    $domain->save();

    return $domain;
}

function bindMailModuleActive(): void
{
    $registry = Mockery::mock(ModuleRegistryQueryInterface::class);
    $registry->shouldReceive('isActive')->andReturn(true);
    $registry->shouldReceive('activeDriver')->andReturn('rspamd');
    app()->instance(ModuleRegistryQueryInterface::class, $registry);
}

it('allows Web team member to view and manage parent domains and deploy when enabled, but denies Databases, Mail, and Backups', function (): void {
    bindMailModuleActive();

    $package = createPackageWithFeatures();
    $owner = createEndUserWithPackage('ownerweb', $package);
    $domain = createDomainForOwner($owner, 'web-parent.test');

    $db = new Database([
        'db_name' => 'ownerweb_app',
        'status' => 'active',
    ]);
    $db->user_id = $owner->id;
    $db->save();

    $mailDomain = new MailDomain([
        'domain' => 'web-parent.test',
        'mail_hostname' => 'mail.web-parent.test',
        'status' => 'active',
    ]);
    $mailDomain->user_id = $owner->id;
    $mailDomain->save();

    $membership = createTeamCollaborator($owner, TeamRole::Web, 'web-collab@example.test');
    $member = $membership->memberUser;

    // Allowed: Domains, Deploy, SSL, WAF, MultiPHP Manager, File Manager
    $this->actingAs($member)->get('/domains')->assertOk();
    $this->actingAs($member)->get("/domains/{$domain->id}/deploy")->assertOk();
    $this->actingAs($member)->get('/security/ssl')->assertOk();
    $this->actingAs($member)->get("/domains/{$domain->id}/waf")->assertOk();
    $this->actingAs($member)->get('/php/manager')->assertOk();
    $this->actingAs($member)->get('/files')->assertOk();

    // Global PHP INI & Extensions are strictly Admin-only
    $this->actingAs($member)->get('/php/ini')->assertForbidden();
    $this->actingAs($member)->get('/php/extensions')->assertForbidden();

    // Denied (403): Databases, Mail, Backups
    $this->actingAs($member)->get('/databases')->assertForbidden();
    $this->actingAs($member)->delete("/databases/{$db->id}")->assertForbidden();
    $this->actingAs($member)->get('/email/domains')->assertForbidden();
    $this->actingAs($member)->delete("/email/domains/{$mailDomain->id}")->assertForbidden();
    $this->actingAs($member)->get('/backups')->assertForbidden();
});

it('scopes Database and Email team members strictly to their respective modules', function (): void {
    bindMailModuleActive();

    $package = createPackageWithFeatures();
    $owner = createEndUserWithPackage('ownerdbmail', $package);
    $domain = createDomainForOwner($owner, 'dbmail-parent.test');

    $dbMember = createTeamCollaborator($owner, TeamRole::Database, 'db-collab@example.test')->memberUser;
    $emailMember = createTeamCollaborator($owner, TeamRole::Email, 'email-collab@example.test')->memberUser;

    // Database role
    $this->actingAs($dbMember)->get('/databases')->assertOk();
    $this->actingAs($dbMember)->get('/domains')->assertForbidden();
    $this->actingAs($dbMember)->get('/email/domains')->assertForbidden();
    $this->actingAs($dbMember)->get('/security/ssl')->assertForbidden();
    $this->actingAs($dbMember)->get("/domains/{$domain->id}/waf")->assertForbidden();
    $this->actingAs($dbMember)->get('/php/ini')->assertForbidden();
    $this->actingAs($dbMember)->get('/files')->assertForbidden();

    // Email role
    $this->actingAs($emailMember)->get('/email/domains')->assertOk();
    $this->actingAs($emailMember)->get('/domains')->assertForbidden();
    $this->actingAs($emailMember)->get('/databases')->assertForbidden();
    $this->actingAs($emailMember)->get('/security/ssl')->assertForbidden();
    $this->actingAs($emailMember)->get("/domains/{$domain->id}/waf")->assertForbidden();
    $this->actingAs($emailMember)->get('/php/ini')->assertForbidden();
    $this->actingAs($emailMember)->get('/files')->assertForbidden();
});

it('enforces parent package feature ceiling for TeamMember (Web gets 403 on AtomicDeployment when disabled on parent package)', function (): void {
    $package = createPackageWithFeatures([
        PanelFeature::AtomicDeployment->value => false,
    ]);
    $owner = createEndUserWithPackage('ownerceil', $package);
    $domain = createDomainForOwner($owner, 'ceiling-parent.test');

    $webMember = createTeamCollaborator($owner, TeamRole::Web, 'web-ceil@example.test')->memberUser;

    // Domains enabled on parent package -> OK
    $this->actingAs($webMember)->get('/domains')->assertOk();

    // AtomicDeployment disabled on parent package -> 403 even though Web role grants deployments.manage
    $this->actingAs($webMember)->get("/domains/{$domain->id}/deploy")->assertForbidden();
    $this->actingAs($webMember)->get('/settings/source-control')->assertForbidden();
});

it('persists resources created by a TeamMember under parent owner user_id while recording member as audit actor', function (): void {
    $vhostDriver = Mockery::mock(VhostDriverInterface::class);
    $vhostDriver->shouldReceive('create')->once()->andReturn(['status' => 'success']);
    app()->instance(VhostDriverInterface::class, $vhostDriver);

    $dbDriver = Mockery::mock(DatabaseDriverInterface::class);
    $dbDriver->shouldReceive('createDatabase')->once()->andReturn(['status' => 'success']);
    app()->instance(DatabaseDriverInterface::class, $dbDriver);

    $package = createPackageWithFeatures();
    $owner = createEndUserWithPackage('ownerwrite', $package);
    $otherUser = createEndUserWithPackage('otheruser', $package);

    $webMember = createTeamCollaborator($owner, TeamRole::Web, 'web-writer@example.test')->memberUser;
    $dbMember = createTeamCollaborator($owner, TeamRole::Database, 'db-writer@example.test')->memberUser;

    // Web member creates a domain, attempting to spoof user_id = otherUser->id (must be ignored)
    $this->actingAs($webMember)->post('/domains', [
        'domain' => 'created-by-team.test',
        'php_version' => '83',
        'type' => 'addon',
        'user_id' => $otherUser->id,
    ])->assertRedirect();

    $createdDomain = Domain::where('domain', 'created-by-team.test')->firstOrFail();
    expect((int) $createdDomain->user_id)->toBe((int) $owner->id);

    $domainAudit = AuditLog::query()
        ->where('user_id', $webMember->id)
        ->latest('id')
        ->first();
    expect($domainAudit)->not->toBeNull();

    // Database member creates a database, attempting to spoof user_id = otherUser->id
    $this->actingAs($dbMember)->post('/databases', [
        'db_name' => 'shop',
        'user_id' => $otherUser->id,
    ])->assertRedirect();

    $createdDb = Database::where('db_name', 'ownerwrite_shop')->firstOrFail();
    expect((int) $createdDb->user_id)->toBe((int) $owner->id);

    $dbAudit = AuditLog::query()
        ->where('user_id', $dbMember->id)
        ->latest('id')
        ->first();
    expect($dbAudit)->not->toBeNull();
});

it('strictly isolates TeamMember from foreign resources, admin/reseller/team routes, impersonation, and reseller promotion', function (): void {
    $package = createPackageWithFeatures();
    $ownerA = createEndUserWithPackage('ownera', $package);
    $ownerB = createEndUserWithPackage('ownerb', $package);

    $domainB = createDomainForOwner($ownerB, 'foreign-b.test');

    $admin = new User([
        'name' => 'Root Admin',
        'username' => 'rootadmin',
        'email' => 'admin@example.test',
        'password' => Hash::make('password123'),
        'status' => 'active',
    ]);
    $admin->role = UserRole::Admin;
    $admin->save();

    $adminMember = createTeamCollaborator($ownerA, TeamRole::Administrator, 'admin-collab@example.test')->memberUser;

    // Cross-tenant isolation: Administrator team member of ownerA gets 403 on ownerB's domain
    $this->actingAs($adminMember)->get("/domains/{$domainB->id}/manage")->assertForbidden();
    $this->actingAs($adminMember)->delete("/domains/{$domainB->id}")->assertForbidden();

    // Restricted management routes
    $this->actingAs($adminMember)->get('/users')->assertForbidden();
    $this->actingAs($adminMember)->get('/packages')->assertForbidden();
    $this->actingAs($adminMember)->get('/resellers')->assertForbidden();
    $this->actingAs($adminMember)->get('/team')->assertForbidden();
    $this->actingAs($adminMember)->post('/team', [
        'name' => 'Sneaky',
        'email' => 'sneaky@example.test',
        'password' => 'Password123!',
        'role' => TeamRole::Web->value,
    ])->assertForbidden();

    // Impersonation denied both as actor and as target
    $this->actingAs($adminMember)->post("/users/{$ownerA->id}/impersonate")->assertForbidden();
    $this->actingAs($admin)->post("/users/{$adminMember->id}/impersonate")->assertForbidden();

    // Cannot promote TeamMember directly to Reseller
    expect(fn () => app(UpsertResellerProfileAction::class)->handle($adminMember, [], $admin))
        ->toThrow(InvalidArgumentException::class);
});

it('enforces 3-way Gate 0 suspension cascade for TeamMember (member status, membership status, and parent owner status)', function (): void {
    $package = createPackageWithFeatures();
    $owner = createEndUserWithPackage('ownergate0', $package);
    $membership = createTeamCollaborator($owner, TeamRole::Web, 'gate0@example.test');
    $member = $membership->memberUser;

    // Baseline active -> OK
    $this->actingAs($member)->get('/domains')->assertOk();

    // 1. Suspend account_members row -> blocked immediately
    $membership->update(['status' => 'suspended']);
    $member->unsetRelation('accountMembership');
    $this->actingAs($member)->get('/domains')->assertRedirect('/login');
    $this->post('/login', ['username' => 'gate0@example.test', 'password' => 'SecretPass123!'])
        ->assertSessionHasErrors('username');

    // Restore membership row -> OK
    $membership->update(['status' => 'active']);
    $member->unsetRelation('accountMembership');
    $this->actingAs($member)->get('/domains')->assertOk();

    // 2. Suspend member user row -> blocked immediately
    $member->update(['status' => 'suspended']);
    $this->actingAs($member)->get('/domains')->assertRedirect('/login');

    // Restore member user row -> OK
    $member->update(['status' => 'active']);
    $this->actingAs($member)->get('/domains')->assertOk();

    // 3. Suspend parent account owner -> blocked immediately
    $owner->update(['status' => 'suspended']);
    $member->unsetRelation('accountMembership');
    $this->actingAs($member)->get('/domains')->assertRedirect('/login');
});

it('keeps TeamMember lifecycle panel-only (zero OS user driver calls) and allows clean email re-invite after removal', function (): void {
    $userDriver = Mockery::mock(UserDriverInterface::class);
    $userDriver->shouldNotReceive('createUser');
    $userDriver->shouldNotReceive('deleteUser');
    app()->instance(UserDriverInterface::class, $userDriver);

    $package = createPackageWithFeatures();
    $owner = createEndUserWithPackage('ownerlife', $package);

    $membership = createTeamCollaborator($owner, TeamRole::Web, 'reinvite@example.test');
    $memberUser = $membership->memberUser;

    expect($memberUser->role)->toBe(UserRole::TeamMember);
    expect($memberUser->reseller_id)->toBeNull();
    expect($memberUser->package_id)->toBeNull();

    // Create an audit log attributed to the member to verify deletion does not fail FK constraints
    AuditLog::create([
        'user_id' => $memberUser->id,
        'action' => 'domain.create',
        'status' => 'success',
    ]);

    // Remove collaborator -> deletes both account_members row and TeamMember user row
    app(DeleteAccountMemberAction::class)->handle($membership, $owner);

    expect(AccountMember::find($membership->id))->toBeNull();
    expect(User::find($memberUser->id))->toBeNull();

    // Re-invite same email cleanly
    $reinvited = createTeamCollaborator($owner, TeamRole::Database, 'reinvite@example.test');
    expect($reinvited->memberUser->email)->toBe('reinvite@example.test');
    expect($reinvited->role)->toBe(TeamRole::Database);
});
