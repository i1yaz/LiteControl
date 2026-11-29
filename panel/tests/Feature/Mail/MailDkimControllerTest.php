<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use App\Domains\Mail\Contracts\DnsResolverInterface;
use App\Domains\Mail\Contracts\MailServerDriverInterface;
use App\Domains\Mail\Models\MailDkimKey;
use App\Domains\Mail\Models\MailDomain;
use App\Domains\ServerOps\Contracts\ServerDriverInterface;
use App\Domains\Shared\Contracts\ModuleRegistryQueryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('renders Mail/Dkim/Index scoped to tenant, omits private_key_path, and returns required DNS records when powerdns is inactive', function (): void {
    $tenantA = User::factory()->create(['username' => 'dkimtenanta', 'role' => 'user']);
    $tenantB = User::factory()->create(['username' => 'dkimtenantb', 'role' => 'user']);

    $domainA = MailDomain::forceCreate([
        'user_id' => $tenantA->id,
        'domain' => 'alpha.org',
        'ownership_source' => 'webserver',
        'active' => true,
        'dkim_enabled' => true,
        'default_quota_mb' => 1024,
        'max_accounts' => 25,
    ]);

    $domainB = MailDomain::forceCreate([
        'user_id' => $tenantB->id,
        'domain' => 'beta.org',
        'ownership_source' => 'webserver',
        'active' => true,
        'dkim_enabled' => true,
        'default_quota_mb' => 1024,
        'max_accounts' => 25,
    ]);

    $longPublicKey = 'v=DKIM1; k=rsa; p='.str_repeat('A', 300);

    MailDkimKey::create([
        'mail_domain_id' => $domainA->id,
        'selector' => 'lc202611',
        'algorithm' => 'rsa2048',
        'public_key_txt' => $longPublicKey,
        'private_key_path' => '/var/lib/rspamd/dkim/alpha.org.lc202611.key',
        'key_sha256' => hash('sha256', 'secret-a'),
        'status' => 'active',
        'created_at' => now(),
    ]);

    MailDkimKey::create([
        'mail_domain_id' => $domainB->id,
        'selector' => 'lc202611',
        'algorithm' => 'rsa2048',
        'public_key_txt' => 'v=DKIM1; k=rsa; p=SECRETB',
        'private_key_path' => '/var/lib/rspamd/dkim/beta.org.lc202611.key',
        'key_sha256' => hash('sha256', 'secret-b'),
        'status' => 'active',
        'created_at' => now(),
    ]);

    $mockRegistry = Mockery::mock(ModuleRegistryQueryInterface::class);
    $mockRegistry->shouldReceive('isActive')->with('dns')->andReturn(false);
    $mockRegistry->shouldReceive('isActive')->with('mail_core')->andReturn(true);
    $mockRegistry->shouldReceive('isActive')->with('ftp')->andReturn(false);
    $mockRegistry->shouldReceive('isActive')->andReturn(false)->byDefault();
    $this->app->instance(ModuleRegistryQueryInterface::class, $mockRegistry);

    $this->actingAs($tenantA)
        ->get('/email/dkim?domain=alpha.org')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Mail/Dkim/Index')
            ->has('domains', 1)
            ->where('domains.0.domain', 'alpha.org')
            ->where('selected_domain.domain', 'alpha.org')
            ->where('powerdns_active', false)
            ->where('mail_core_active', true)
            ->has('dkim_keys', 1)
            ->where('dkim_keys.0.selector', 'lc202611')
            ->where('dkim_keys.0.algorithm', 'rsa2048')
            ->where('dkim_keys.0.status', 'active')
            ->missing('dkim_keys.0.private_key_path')
            ->has('dns_records', 9)
            ->where('dns_records.3.purpose', 'DKIM')
            ->where('dns_records.3.type', 'TXT')
            ->where('dns_records.3.host', 'lc202611._domainkey.alpha.org')
            ->has('dns_records.3.chunks', 2)
        );
});

it('exposes powerdns_active = true when powerdns module is active', function (): void {
    $tenant = User::factory()->create(['username' => 'dkimpdns', 'role' => 'user']);

    MailDomain::forceCreate([
        'user_id' => $tenant->id,
        'domain' => 'pdns.org',
        'ownership_source' => 'webserver',
        'active' => true,
        'default_quota_mb' => 1024,
        'max_accounts' => 25,
    ]);

    $mockRegistry = Mockery::mock(ModuleRegistryQueryInterface::class);
    $mockRegistry->shouldReceive('isActive')->with('dns')->andReturn(true);
    $mockRegistry->shouldReceive('isActive')->with('mail_core')->andReturn(true);
    $mockRegistry->shouldReceive('isActive')->with('ftp')->andReturn(false);
    $mockRegistry->shouldReceive('isActive')->andReturn(false)->byDefault();
    $this->app->instance(ModuleRegistryQueryInterface::class, $mockRegistry);

    $this->actingAs($tenant)
        ->get('/email/dkim')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Mail/Dkim/Index')
            ->where('selected_domain.domain', 'pdns.org')
            ->where('powerdns_active', true)
            ->has('dns_records', 8)
        );
});

it('generates and rotates DKIM keys and blocks unauthorized tenants', function (): void {
    Queue::fake();

    $tenantA = User::factory()->create(['username' => 'dkimowner', 'role' => 'user']);
    $tenantB = User::factory()->create(['username' => 'dkimother', 'role' => 'user']);

    $domainA = MailDomain::forceCreate([
        'user_id' => $tenantA->id,
        'domain' => 'rotate.org',
        'ownership_source' => 'webserver',
        'active' => true,
        'default_quota_mb' => 1024,
        'max_accounts' => 25,
    ]);

    $mockDriver = Mockery::mock(MailServerDriverInterface::class);
    $mockDriver->shouldReceive('generateDkimKey')
        ->once()
        ->with('rotate.org', 'lc202611', 'rsa2048')
        ->andReturn([
            'public_key_txt' => 'v=DKIM1; k=rsa; p=NEWKEYDATA',
            'private_key_path' => '/var/lib/rspamd/dkim/rotate.org.lc202611.key',
            'key_sha256' => hash('sha256', 'new-key'),
        ]);
    $this->app->instance(MailServerDriverInterface::class, $mockDriver);

    $this->actingAs($tenantB)
        ->post('/email/dkim', [
            'mail_domain_id' => $domainA->id,
            'selector' => 'lc202611',
            'algorithm' => 'rsa2048',
        ])
        ->assertForbidden();

    $this->actingAs($tenantA)
        ->post('/email/dkim', [
            'mail_domain_id' => $domainA->id,
            'selector' => 'lc202611',
            'algorithm' => 'rsa2048',
        ])
        ->assertRedirect();

    $this->assertDatabaseHas('mail_dkim_keys', [
        'mail_domain_id' => $domainA->id,
        'selector' => 'lc202611',
        'algorithm' => 'rsa2048',
        'status' => 'active',
    ]);
});

it('populates Mail Host (IPv4) A record with the resolved server IPv4 address', function (): void {
    Cache::forget('panel.server_ip');

    $tenant = User::factory()->create(['username' => 'dkimip', 'role' => 'user']);

    MailDomain::forceCreate([
        'user_id' => $tenant->id,
        'domain' => 'ipcheck.org',
        'ownership_source' => 'webserver',
        'active' => true,
        'default_quota_mb' => 1024,
        'max_accounts' => 25,
    ]);

    $mockRegistry = Mockery::mock(ModuleRegistryQueryInterface::class);
    $mockRegistry->shouldReceive('isActive')->with('dns')->andReturn(false);
    $mockRegistry->shouldReceive('isActive')->with('mail_core')->andReturn(true);
    $mockRegistry->shouldReceive('isActive')->with('ftp')->andReturn(false);
    $mockRegistry->shouldReceive('isActive')->andReturn(false)->byDefault();
    $this->app->instance(ModuleRegistryQueryInterface::class, $mockRegistry);

    $mockServerDriver = Mockery::mock(ServerDriverInterface::class);
    $mockServerDriver->shouldReceive('getStats')->andReturn([
        'server_ip' => '203.0.113.42',
    ]);
    $this->app->instance(ServerDriverInterface::class, $mockServerDriver);

    $this->actingAs($tenant)
        ->get('/email/dkim?domain=ipcheck.org')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Mail/Dkim/Index')
            ->where('dns_records.0.purpose', 'Mail Host (IPv4)')
            ->where('dns_records.0.type', 'A')
            ->where('dns_records.0.host', 'mail.ipcheck.org')
            ->where('dns_records.0.value', '203.0.113.42')
        );
});

it('verifies DKIM DNS record via POST /email/dkim/{key}/verify for owner and admin, blocking unauthorized tenants', function (): void {
    $owner = User::factory()->create(['username' => 'dkimverowner', 'role' => 'user']);
    $other = User::factory()->create(['username' => 'dkimverother', 'role' => 'user']);
    $admin = User::factory()->create(['username' => 'dkimveradmin', 'role' => 'admin']);

    $domain = MailDomain::forceCreate([
        'user_id' => $owner->id,
        'domain' => 'verifycheck.top',
        'ownership_source' => 'webserver',
        'active' => true,
        'dkim_enabled' => true,
        'default_quota_mb' => 1024,
        'max_accounts' => 25,
    ]);

    $dkimKey = MailDkimKey::create([
        'mail_domain_id' => $domain->id,
        'selector' => 'lc202611',
        'algorithm' => 'rsa2048',
        'public_key_txt' => 'v=DKIM1; k=rsa; p=VERIFYKEY123',
        'private_key_path' => '/var/lib/rspamd/dkim/verifycheck.top.lc202611.key',
        'key_sha256' => hash('sha256', 'verify-key'),
        'status' => 'active',
        'created_at' => now(),
    ]);

    $mockRegistry = Mockery::mock(ModuleRegistryQueryInterface::class);
    $mockRegistry->shouldReceive('isActive')->with('mail_core')->andReturn(true);
    $mockRegistry->shouldReceive('isActive')->with('dns')->andReturn(false);
    $mockRegistry->shouldReceive('isActive')->with('ftp')->andReturn(false);
    $this->app->instance(ModuleRegistryQueryInterface::class, $mockRegistry);

    $mockResolver = Mockery::mock(DnsResolverInterface::class);
    $mockResolver->shouldReceive('resolveRecords')
        ->with('lc202611._domainkey.verifycheck.top', 'TXT')
        ->andReturn(
            [],
            ['v=DKIM1; k=rsa; p=VERIFYKEY123'],
            ['v=DKIM1; k=rsa; p=VERIFYKEY123'],
        );
    $this->app->instance(DnsResolverInterface::class, $mockResolver);

    // Unauthorized tenant gets 403
    $this->actingAs($other)
        ->post("/email/dkim/{$dkimKey->id}/verify")
        ->assertForbidden();

    // Missing DNS record returns error flash and leaves dns_verified_at null
    $this->actingAs($owner)
        ->post("/email/dkim/{$dkimKey->id}/verify")
        ->assertRedirect()
        ->assertSessionHas('error');
    expect($dkimKey->fresh()->dns_verified_at)->toBeNull();

    // Owner verifies successfully
    $this->actingAs($owner)
        ->post("/email/dkim/{$dkimKey->id}/verify")
        ->assertRedirect()
        ->assertSessionHas('success');
    expect($dkimKey->fresh()->dns_verified_at)->not->toBeNull();

    // Admin can verify another user's domain key
    $dkimKey->update(['dns_verified_at' => null]);
    $this->actingAs($admin)
        ->post("/email/dkim/{$dkimKey->id}/verify")
        ->assertRedirect()
        ->assertSessionHas('success');
    expect($dkimKey->fresh()->dns_verified_at)->not->toBeNull();
});

it('verifies all required mail DNS records (A, MX, SPF, DKIM, DMARC, CNAME, MTA-STS, TLS-RPT) via POST /email/dkim/domains/{domain}/verify-dns', function (): void {
    Cache::forget('panel.server_ip');

    $owner = User::factory()->create(['username' => 'dnsallowner', 'role' => 'user']);
    $other = User::factory()->create(['username' => 'dnsallother', 'role' => 'user']);

    $domain = MailDomain::forceCreate([
        'user_id' => $owner->id,
        'domain' => 'algiosofts.top',
        'ownership_source' => 'webserver',
        'active' => true,
        'dkim_enabled' => true,
        'default_quota_mb' => 1024,
        'max_accounts' => 25,
    ]);

    $dkimKey = MailDkimKey::create([
        'mail_domain_id' => $domain->id,
        'selector' => 'lc202611',
        'algorithm' => 'rsa2048',
        'public_key_txt' => 'v=DKIM1; k=rsa; p=ALLCHECKKEY',
        'private_key_path' => '/var/lib/rspamd/dkim/algiosofts.top.lc202611.key',
        'key_sha256' => hash('sha256', 'all-check-key'),
        'status' => 'active',
        'created_at' => now(),
    ]);

    $mockRegistry = Mockery::mock(ModuleRegistryQueryInterface::class);
    $mockRegistry->shouldReceive('isActive')->with('mail_core')->andReturn(true);
    $mockRegistry->shouldReceive('isActive')->with('dns')->andReturn(false);
    $mockRegistry->shouldReceive('isActive')->with('ftp')->andReturn(false);
    $this->app->instance(ModuleRegistryQueryInterface::class, $mockRegistry);

    $mockServerDriver = Mockery::mock(ServerDriverInterface::class);
    $mockServerDriver->shouldReceive('getStats')->andReturn(['server_ip' => '203.0.113.10']);
    $this->app->instance(ServerDriverInterface::class, $mockServerDriver);

    $this->app->bind(DnsResolverInterface::class, fn () => new class implements DnsResolverInterface
    {
        public function resolveRecords(string $hostname, string $type): array
        {
            return match ("{$type}:{$hostname}") {
                'A:mail.algiosofts.top' => ['203.0.113.10'],
                'MX:algiosofts.top' => ['mail.algiosofts.top'],
                'TXT:algiosofts.top' => ['v=spf1 mx a:mail.algiosofts.top ~all'],
                'TXT:lc202611._domainkey.algiosofts.top' => ['v=DKIM1; k=rsa; p=ALLCHECKKEY'],
                'TXT:_dmarc.algiosofts.top' => ['v=DMARC1; p=quarantine; rua=mailto:postmaster@algiosofts.top'],
                'CNAME:autoconfig.algiosofts.top' => ['mail.algiosofts.top'],
                'CNAME:autodiscover.algiosofts.top' => ['wrong.host.top'],
                'TXT:_mta-sts.algiosofts.top' => [],
                'TXT:_smtp._tls.algiosofts.top' => ['v=TLSRPTv1; rua=mailto:postmaster@algiosofts.top'],
                default => [],
            };
        }
    });

    // Unauthorized tenant gets 403
    $this->actingAs($other)
        ->postJson("/email/dkim/domains/{$domain->id}/verify-dns")
        ->assertForbidden();

    // Owner gets per-record verification statuses and DKIM dns_verified_at is updated
    $response = $this->actingAs($owner)
        ->postJson("/email/dkim/domains/{$domain->id}/verify-dns")
        ->assertOk()
        ->assertJson([
            'verified_count' => 7,
            'total_count' => 9,
        ]);

    $byPurpose = collect($response->json('records'))->keyBy('purpose');
    expect($byPurpose->get('Mail Host (IPv4)')['status'])->toBe('verified')
        ->and($byPurpose->get('Mail Exchanger (MX)')['status'])->toBe('verified')
        ->and($byPurpose->get('SPF')['status'])->toBe('verified')
        ->and($byPurpose->get('DKIM')['status'])->toBe('verified')
        ->and($byPurpose->get('DMARC')['status'])->toBe('verified')
        ->and($byPurpose->get('Autoconfig (Thunderbird)')['status'])->toBe('verified')
        ->and($byPurpose->get('Autodiscover (Outlook)')['status'])->toBe('mismatch')
        ->and($byPurpose->get('MTA-STS')['status'])->toBe('missing')
        ->and($byPurpose->get('TLS-RPT')['status'])->toBe('verified')
        ->and($dkimKey->fresh()->dns_verified_at)->not->toBeNull();
});
