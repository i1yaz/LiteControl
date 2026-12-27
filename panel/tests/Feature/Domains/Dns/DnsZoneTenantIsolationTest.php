<?php

declare(strict_types=1);

use App\Domains\Dns\Contracts\PowerDnsClientInterface;
use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Acl\Enums\TeamRole;
use App\Domains\Identity\Acl\Models\ResellerAclProfile;
use App\Domains\Identity\Acl\Models\ResellerProfile;
use App\Domains\Identity\Enums\UserRole;
use App\Domains\Identity\Models\AccountMember;
use App\Domains\Identity\Models\User;
use App\Domains\Mail\Models\MailDomain;
use App\Domains\Shared\Contracts\ModuleRegistryQueryInterface;
use App\Domains\WebServer\Models\Domain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function dnsTestPackage(string $name, array $overrides = []): Package
{
    return Package::create([
        'name' => $name,
        'disk_quota_mb' => 2048,
        'bandwidth_mb' => 20480,
        'max_domains' => 10,
        'max_subdomains' => 20,
        'max_databases' => 10,
        'max_ftp_accounts' => 10,
        'max_email_accounts' => 20,
        'features' => array_merge(PanelFeature::defaults(), $overrides),
    ]);
}

function dnsTestUser(string $username, string $role = 'user', ?Package $package = null, ?int $resellerId = null): User
{
    $user = new User([
        'username' => $username,
        'name' => ucfirst($username),
        'email' => "{$username}@example.test",
        'password' => 'password123',
        'role' => $role,
        'status' => 'active',
        'package_id' => $package?->id,
        'home_directory' => "/home/{$username}",
    ]);
    $user->reseller_id = $resellerId;
    $user->save();

    return $user;
}

function dnsTestDomain(User $owner, string $fqdn): Domain
{
    $domain = new Domain([
        'domain' => $fqdn,
        'document_root' => "/home/{$owner->username}/{$fqdn}/public_html",
        'php_version' => '83',
        'status' => 'active',
    ]);
    $domain->user_id = $owner->id;
    $domain->save();

    return $domain;
}

function bindActiveModules(array $active = ['dns' => true, 'modsecurity' => true, 'mail_core' => true, 'mail_filter' => true]): void
{
    $mock = Mockery::mock(ModuleRegistryQueryInterface::class);
    foreach ($active as $key => $isActive) {
        $mock->shouldReceive('isActive')->with($key)->andReturn($isActive);
    }
    $mock->shouldReceive('isActive')->andReturn(false)->byDefault();
    app()->instance(ModuleRegistryQueryInterface::class, $mock);
}

function fakePowerDnsClient(): PowerDnsClientInterface
{
    $mock = Mockery::mock(PowerDnsClientInterface::class);
    $mock->shouldReceive('listZones')->andReturn([
        [
            'id' => 'alpha.test.',
            'name' => 'alpha.test.',
            'kind' => 'Native',
            'serial' => 2026112901,
        ],
        [
            'id' => 'beta.test.',
            'name' => 'beta.test.',
            'kind' => 'Native',
            'serial' => 2026112901,
        ],
        [
            'id' => '1.168.192.in-addr.arpa.',
            'name' => '1.168.192.in-addr.arpa.',
            'kind' => 'Native',
            'serial' => 2026112901,
        ],
    ])->byDefault();

    $mock->shouldReceive('listAutoprimaries')->andReturn([])->byDefault();
    $mock->shouldReceive('listZoneMetadata')->andReturn([])->byDefault();
    $mock->shouldReceive('getZone')->andReturnUsing(fn (string $zone): array => [
        'id' => rtrim($zone, '.').'.',
        'name' => rtrim($zone, '.').'.',
        'kind' => 'Native',
        'serial' => 2026112901,
        'rrsets' => [
            [
                'name' => rtrim($zone, '.').'.',
                'type' => 'SOA',
                'ttl' => 3600,
                'records' => [
                    ['content' => 'ns1.example.test. hostmaster.example.test. 2026112901 10800 3600 604800 3600', 'disabled' => false],
                ],
                'comments' => [],
            ],
        ],
    ])->byDefault();
    $mock->shouldReceive('exportZone')->andReturn('; zone export')->byDefault();
    $mock->shouldReceive('patchRrsets')->andReturnNull()->byDefault();
    $mock->shouldReceive('searchData')->andReturn([
        [
            'object_type' => 'record',
            'zone_id' => 'alpha.test.',
            'zone' => 'alpha.test.',
            'name' => 'www.alpha.test.',
            'type' => 'A',
            'ttl' => 3600,
            'content' => '203.0.113.10',
            'disabled' => false,
        ],
        [
            'object_type' => 'record',
            'zone_id' => 'beta.test.',
            'zone' => 'beta.test.',
            'name' => 'www.beta.test.',
            'type' => 'A',
            'ttl' => 3600,
            'content' => '203.0.113.20',
            'disabled' => false,
        ],
    ])->byDefault();

    app()->instance(PowerDnsClientInterface::class, $mock);

    return $mock;
}

it('exposes exactly the 11 active PanelFeature cases with requiredModule metadata', function (): void {
    $keys = array_map(fn (PanelFeature $f): string => $f->value, PanelFeature::cases());

    expect($keys)->toHaveCount(11)
        ->and($keys)->not->toContain('ssh_access', 'web_terminal', 'cron', 'smtp', 'api_tokens')
        ->and(PanelFeature::osBacked())->toBe([PanelFeature::Ftp])
        ->and(PanelFeature::Ftp->requiredModule())->toBe('ftp')
        ->and(PanelFeature::Dns->requiredModule())->toBe('dns')
        ->and(PanelFeature::Mail->requiredModule())->toBe('mail_core')
        ->and(PanelFeature::Waf->requiredModule())->toBe('modsecurity')
        ->and(PanelFeature::Domains->requiredModule())->toBeNull();

    $catalogByKey = collect(PanelFeature::catalog())->keyBy('key');
    expect($catalogByKey->get('ftp')['required_module'])->toBe('ftp')
        ->and($catalogByKey->get('dns')['required_module'])->toBe('dns')
        ->and($catalogByKey->get('mail')['required_module'])->toBe('mail_core')
        ->and($catalogByKey->get('waf')['required_module'])->toBe('modsecurity')
        ->and($catalogByKey->get('domains')['required_module'])->toBeNull();
});

it('scopes DNS zones and record CRUD to owned forward domains for End-Users and blocks reverse/admin routes', function (): void {
    bindActiveModules(['dns' => true]);
    fakePowerDnsClient();

    $dnsPkg = dnsTestPackage('DnsEnabled', [PanelFeature::Dns->value => true]);
    $noDnsPkg = dnsTestPackage('DnsDisabled', [PanelFeature::Dns->value => false]);

    $userA = dnsTestUser('dnsusera', 'user', $dnsPkg);
    $userB = dnsTestUser('dnsuserb', 'user', $dnsPkg);
    $userNoDns = dnsTestUser('dnsdisabled', 'user', $noDnsPkg);

    dnsTestDomain($userA, 'alpha.test');
    dnsTestDomain($userB, 'beta.test');
    dnsTestDomain($userNoDns, 'nodns.test');

    // User A sees only alpha.test. (not beta.test. and not reverse zone)
    $this->actingAs($userA)
        ->get('/dns/zones')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dns/Zones')
            ->has('zones', 1)
            ->where('zones.0.ascii_name', 'alpha.test')
            ->where('capabilities.can_manage_zones', false)
        );

    // User A can view, export, and patch records on alpha.test.
    $this->actingAs($userA)->get('/dns/zones/alpha.test./records')->assertOk();
    $this->actingAs($userA)->get('/dns/zones/alpha.test./export')->assertOk();
    $this->actingAs($userA)->patch('/dns/zones/alpha.test./records', [
        'rrsets' => [
            [
                'name' => 'www.alpha.test.',
                'type' => 'A',
                'changetype' => 'REPLACE',
                'ttl' => 3600,
                'records' => [['content' => '203.0.113.10', 'disabled' => false]],
            ],
        ],
    ])->assertRedirect();

    // User A gets 403 on User B's zone and reverse zones
    $this->actingAs($userA)->get('/dns/zones/beta.test./records')->assertForbidden();
    $this->actingAs($userA)->patch('/dns/zones/beta.test./records', [
        'rrsets' => [
            ['name' => 'www.beta.test.', 'type' => 'A', 'changetype' => 'REPLACE', 'ttl' => 3600, 'records' => [['content' => '203.0.113.10']]],
        ],
    ])->assertForbidden();
    $this->actingAs($userA)->get('/dns/zones/1.168.192.in-addr.arpa./records')->assertForbidden();

    // Admin-only DNS routes stay blocked for End-Users
    $this->actingAs($userA)->get('/dns/templates')->assertForbidden();
    $this->actingAs($userA)->get('/dns/settings')->assertForbidden();
    $this->actingAs($userA)->post('/dns/zones', ['zone_type' => 'forward', 'name' => 'alpha.test', 'kind' => 'Native'])->assertForbidden();
    $this->actingAs($userA)->delete('/dns/zones/alpha.test.', ['confirm_name' => 'alpha.test'])->assertForbidden();
    $this->actingAs($userA)->put('/dns/zones/alpha.test./mode', ['kind' => 'Primary'])->assertForbidden();

    // User without dns feature gets 403
    $this->actingAs($userNoDns)->get('/dns/zones')->assertForbidden();
    $this->actingAs($userNoDns)->get('/dns/zones/nodns.test./records')->assertForbidden();
});

it('enforces ResellerPermission::DnsManage and child package feature ceiling for Resellers on DNS zones', function (): void {
    bindActiveModules(['dns' => true]);
    fakePowerDnsClient();

    $dnsPkg = dnsTestPackage('ResDnsEnabled', [PanelFeature::Dns->value => true]);
    $noDnsPkg = dnsTestPackage('ResDnsDisabled', [PanelFeature::Dns->value => false]);

    $reseller = dnsTestUser('dnsreseller', UserRole::Reseller->value, $dnsPkg);
    $childAllowed = dnsTestUser('dnschildok', 'user', $dnsPkg, $reseller->id);
    $childDenied = dnsTestUser('dnschildno', 'user', $noDnsPkg, $reseller->id);
    $foreignUser = dnsTestUser('dnsforeign', 'user', $dnsPkg);

    dnsTestDomain($childAllowed, 'alpha.test');
    dnsTestDomain($childDenied, 'beta.test');
    dnsTestDomain($foreignUser, 'foreign.test');

    $aclWithDns = ResellerAclProfile::create([
        'name' => 'With DNS',
        'slug' => 'with-dns-test',
        'permissions' => [ResellerPermission::DnsManage->value],
        'is_system' => false,
    ]);
    $profile = ResellerProfile::create([
        'user_id' => $reseller->id,
        'acl_profile_id' => $aclWithDns->id,
        'allowed_features' => PanelFeature::allEnabled(),
    ]);

    // Reseller with DnsManage sees only childAllowed's zone (excludes childDenied whose package disables dns)
    $this->actingAs($reseller)
        ->get('/dns/zones?q=203.0.113')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dns/Zones')
            ->has('zones', 1)
            ->where('zones.0.ascii_name', 'alpha.test')
            ->has('searchResults', 1)
            ->where('searchResults.0.zone_id', 'alpha.test.')
        );

    // Reseller with DnsManage can view, export & mutate childAllowed's zone
    $this->actingAs($reseller)->get('/dns/zones/alpha.test./records')->assertOk();
    $this->actingAs($reseller)->get('/dns/zones/alpha.test./export')->assertOk();
    $this->actingAs($reseller)->patch('/dns/zones/alpha.test./records', [
        'rrsets' => [
            ['name' => 'www.alpha.test.', 'type' => 'A', 'changetype' => 'REPLACE', 'ttl' => 3600, 'records' => [['content' => '203.0.113.11']]],
        ],
    ])->assertRedirect();

    // Child whose package disables dns -> 403 on view and export
    $this->actingAs($reseller)->get('/dns/zones/beta.test./records')->assertForbidden();
    $this->actingAs($reseller)->get('/dns/zones/beta.test./export')->assertForbidden();

    // Foreign user's zone -> 403
    $this->actingAs($reseller)->get('/dns/zones/foreign.test./records')->assertForbidden();

    // Revoking DnsManage blocks child view, export, listing, search, and mutations
    $aclWithoutDns = ResellerAclProfile::create([
        'name' => 'Without DNS',
        'slug' => 'without-dns-test',
        'permissions' => [ResellerPermission::UsersView->value],
        'is_system' => false,
    ]);
    $profile->update(['acl_profile_id' => $aclWithoutDns->id]);

    $freshReseller = $reseller->fresh();

    $this->actingAs($freshReseller)
        ->get('/dns/zones?q=203.0.113')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dns/Zones')
            ->has('zones', 0)
            ->has('searchResults', 0)
        );

    $this->actingAs($freshReseller)->get('/dns/zones/alpha.test./records')->assertForbidden();
    $this->actingAs($freshReseller)->get('/dns/zones/alpha.test./export')->assertForbidden();

    $this->actingAs($freshReseller)->patch('/dns/zones/alpha.test./records', [
        'rrsets' => [
            ['name' => 'www.alpha.test.', 'type' => 'A', 'changetype' => 'REPLACE', 'ttl' => 3600, 'records' => [['content' => '203.0.113.12']]],
        ],
    ])->assertForbidden();
});

it('scopes TeamMember DNS access to DomainsManage permission and parent package dns feature', function (): void {
    bindActiveModules(['dns' => true]);
    fakePowerDnsClient();

    $dnsPkg = dnsTestPackage('TeamDnsPkg', [PanelFeature::Dns->value => true]);
    $owner = dnsTestUser('dnsteamowner', 'user', $dnsPkg);
    dnsTestDomain($owner, 'alpha.test');

    $webUser = dnsTestUser('dnsteamweb', UserRole::TeamMember->value);
    AccountMember::forceCreate([
        'account_owner_id' => $owner->id,
        'member_user_id' => $webUser->id,
        'role' => TeamRole::Web->value,
        'status' => 'active',
    ]);

    $dbUser = dnsTestUser('dnsteamdb', UserRole::TeamMember->value);
    AccountMember::forceCreate([
        'account_owner_id' => $owner->id,
        'member_user_id' => $dbUser->id,
        'role' => TeamRole::Database->value,
        'status' => 'active',
    ]);

    $this->actingAs($webUser)->get('/dns/zones')->assertOk();
    $this->actingAs($webUser)->get('/dns/zones/alpha.test./records')->assertOk();
    $this->actingAs($dbUser)->get('/dns/zones')->assertForbidden();
    $this->actingAs($dbUser)->get('/dns/zones/alpha.test./records')->assertForbidden();
});

it('enforces admin-only guards on global PHP INI and Extensions and module guards on WAF and Anti-Spam', function (): void {
    $pkg = dnsTestPackage('GuardPkg', PanelFeature::allEnabled());
    $user = dnsTestUser('guarduser', 'user', $pkg);
    $admin = dnsTestUser('guardadmin', 'admin');
    $domain = dnsTestDomain($user, 'guard.test');
    $mailDomain = MailDomain::forceCreate([
        'user_id' => $user->id,
        'domain' => 'guard.test',
        'ownership_source' => 'webserver',
        'active' => true,
        'spam_filter_enabled' => true,
        'spam_header_score' => 5.0,
        'spam_reject_score' => 15.0,
        'default_quota_mb' => 1024,
        'max_accounts' => 25,
    ]);

    // Global PHP INI & Extensions are strictly Admin-only
    $this->actingAs($user)->get('/php/ini')->assertForbidden();
    $this->actingAs($user)->get('/php/extensions')->assertForbidden();
    $this->actingAs($admin)->get('/php/ini')->assertOk();
    $this->actingAs($admin)->get('/php/extensions')->assertOk();

    // Per-domain WAF blocked when modsecurity module is inactive
    bindActiveModules(['modsecurity' => false, 'mail_core' => true, 'mail_filter' => false]);
    $this->actingAs($user)->get("/domains/{$domain->id}/waf")->assertRedirect(route('dashboard'));
    $this->actingAs($user)->getJson("/domains/{$domain->id}/waf/logs")->assertForbidden();

    // Anti-spam blocked when mail_filter module is inactive (even when mail_core is active)
    $this->actingAs($user)->get('/email/spam')->assertRedirect(route('dashboard'));
    $this->actingAs($user)->put("/email/domains/{$mailDomain->id}/spam-policy", [
        'spam_filter_enabled' => true,
        'spam_header_score' => 5.0,
        'spam_reject_score' => 15.0,
    ])->assertRedirect(route('dashboard'));
});
