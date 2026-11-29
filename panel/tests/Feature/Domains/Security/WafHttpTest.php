<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use App\Domains\Security\Contracts\WafDriverInterface;
use App\Domains\Security\Models\WafDomainSetting;
use App\Domains\Security\Models\WafGlobalSetting;
use App\Domains\Security\Models\WafUriExclusion;
use App\Domains\Security\ValueObjects\WafMode;
use App\Domains\ServerOps\Contracts\ModuleDriverInterface;
use App\Domains\WebServer\Models\Domain;
use App\Exceptions\System\LcCliException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function makeWafDomain(User $owner, string $fqdn): Domain
{
    return Domain::forceCreate([
        'user_id' => $owner->id,
        'domain' => $fqdn,
        'document_root' => "/home/{$owner->username}/public_html/{$fqdn}",
        'php_version' => '8.3',
        'status' => 'active',
    ]);
}

function sampleEngineInfo(array $overrides = []): array
{
    return array_replace_recursive([
        'engine' => 'openlitespeed',
        'engine_version' => '1.9.5',
        'waf_engine' => 'libmodsecurity3',
        'module_installed' => true,
        'crs_version' => '4.25.2',
        'os_family' => 'ubuntu',
        'selinux_enforcing' => false,
        'capabilities' => [
            'supports_htaccess_override' => false,
            'supports_json_audit_log' => false,
            'supports_concurrent_audit_log' => true,
            'supports_captcha_action' => false,
        ],
    ], $overrides);
}

test('admin can view global WAF management page with engine capabilities and settings', function () {
    $admin = User::factory()->create(['username' => 'wafadmin', 'role' => 'admin']);

    $moduleMock = Mockery::mock(ModuleDriverInterface::class);
    $moduleMock->shouldReceive('getModuleStatus')
        ->with('modsecurity')
        ->once()
        ->andReturn(['installed' => true, 'status' => 'active']);
    $moduleMock->shouldReceive('getModuleStatus')
        ->withAnyArgs()
        ->andReturn(['installed' => false, 'status' => 'not_installed']);
    app()->instance(ModuleDriverInterface::class, $moduleMock);

    $wafMock = Mockery::mock(WafDriverInterface::class);
    $wafMock->shouldReceive('detect')
        ->once()
        ->andReturn(sampleEngineInfo());
    app()->instance(WafDriverInterface::class, $wafMock);

    $response = $this->actingAs($admin)->get('/security/modsecurity');

    $response->assertStatus(200);
    $response->assertInertia(fn (Assert $page) => $page
        ->component('Security/ModSecurity')
        ->where('installed', true)
        ->where('engine.engine', 'openlitespeed')
        ->where('engine.crs_version', '4.25.2')
        ->where('capabilities.supports_htaccess_override', false)
        ->where('settings.mode', 'detection_only')
        ->where('guardrails.protected_core_rule_ids', [949110, 959100, 980130, 980140])
    );
});

test('non-admin user cannot access admin global WAF routes', function () {
    $tenant = User::factory()->create(['username' => 'tenant_blocked', 'role' => 'user']);

    $this->actingAs($tenant)->get('/security/modsecurity')->assertStatus(403);
    $this->actingAs($tenant)->put('/security/modsecurity/global', ['mode' => 'on'])->assertStatus(403);
    $this->actingAs($tenant)->get('/security/modsecurity/logs')->assertStatus(403);
});

test('admin can update global WAF config, rejects protected rules, and handles CLI rollback errors', function () {
    $admin = User::factory()->create(['username' => 'wafadmin2', 'role' => 'admin']);

    // 1) Protected core rule ID rejected with validation error before hitting CLI
    $neverCalled = Mockery::mock(WafDriverInterface::class);
    $neverCalled->shouldNotReceive('applyGlobalConfig');
    app()->instance(WafDriverInterface::class, $neverCalled);

    $this->actingAs($admin)->put('/security/modsecurity/global', [
        'mode' => 'on',
        'paranoia_level' => 2,
        'detection_paranoia_level' => 0,
        'anomaly_inbound_threshold' => 5,
        'anomaly_outbound_threshold' => 4,
        'request_body_limit' => 13107200,
        'request_body_no_files_limit' => 1048576,
        'response_inspection_enabled' => false,
        'global_disabled_rule_ids' => [949110],
    ])->assertSessionHasErrors('global_disabled_rule_ids.0');

    // 2) CLI failure flashes error and leaves DB untouched
    $failingDriver = Mockery::mock(WafDriverInterface::class);
    $failingDriver->shouldReceive('applyGlobalConfig')
        ->once()
        ->andThrow(new LcCliException('Config validation failed; rolled back', 'waf', ['apply-global']));
    app()->instance(WafDriverInterface::class, $failingDriver);

    $this->actingAs($admin)->put('/security/modsecurity/global', [
        'mode' => 'on',
        'paranoia_level' => 2,
        'detection_paranoia_level' => 3,
        'anomaly_inbound_threshold' => 5,
        'anomaly_outbound_threshold' => 4,
        'request_body_limit' => 13107200,
        'request_body_no_files_limit' => 1048576,
        'response_inspection_enabled' => true,
        'global_disabled_rule_ids' => [941100],
    ])->assertRedirect()->assertSessionHas('error');

    expect(WafGlobalSetting::current()->mode)->toBe(WafMode::DetectionOnly);

    // 3) Happy path persists global config
    $okDriver = Mockery::mock(WafDriverInterface::class);
    $okDriver->shouldReceive('applyGlobalConfig')->once()->andReturn(['validated' => true]);
    app()->instance(WafDriverInterface::class, $okDriver);

    $this->actingAs($admin)->put('/security/modsecurity/global', [
        'mode' => 'on',
        'paranoia_level' => 2,
        'detection_paranoia_level' => 3,
        'anomaly_inbound_threshold' => 7,
        'anomaly_outbound_threshold' => 5,
        'request_body_limit' => 20971520,
        'request_body_no_files_limit' => 2097152,
        'response_inspection_enabled' => true,
        'global_disabled_rule_ids' => [941100],
    ])->assertRedirect()->assertSessionHas('success');

    $saved = WafGlobalSetting::current();
    expect($saved->mode)->toBe(WafMode::On)
        ->and($saved->paranoia_level)->toBe(2)
        ->and($saved->detection_paranoia_level)->toBe(3)
        ->and($saved->response_inspection_enabled)->toBeTrue()
        ->and($saved->global_disabled_rule_ids)->toBe([941100]);
});

test('admin can query global WAF audit logs with filters', function () {
    $admin = User::factory()->create(['username' => 'wafadmin3', 'role' => 'admin']);

    $wafMock = Mockery::mock(WafDriverInterface::class);
    $wafMock->shouldReceive('queryAuditHits')
        ->once()
        ->withArgs(fn (array $f) => ($f['domain'] ?? '') === 'site-a.test' && (int) ($f['rule_id'] ?? 0) === 941100)
        ->andReturn([
            'hits' => [
                [
                    'id' => 'tx-100',
                    'timestamp' => '2026-11-29T01:00:00Z',
                    'domain' => 'site-a.test',
                    'client_ip' => '203.0.113.5',
                    'method' => 'GET',
                    'uri' => '/?q=<script>',
                    'http_status' => 403,
                    'action' => 'blocked',
                    'anomaly_score' => 5,
                    'rules' => [['id' => 941100, 'message' => 'XSS Attack Detected', 'tags' => ['attack-xss']]],
                    'redacted_request_summary' => 'GET /?q=<script> Authorization: [REDACTED]',
                ],
            ],
            'count' => 1,
        ]);
    app()->instance(WafDriverInterface::class, $wafMock);

    $this->actingAs($admin)
        ->getJson('/security/modsecurity/logs?domain=site-a.test&rule_id=941100')
        ->assertOk()
        ->assertJsonPath('count', 1)
        ->assertJsonPath('hits.0.id', 'tx-100');
});

test('strict tenant isolation: Tenant B cannot view logs, view page, or modify Tenant A WAF', function () {
    $tenantA = User::factory()->create(['username' => 'tenanta', 'role' => 'user']);
    $tenantB = User::factory()->create(['username' => 'tenantb', 'role' => 'user']);
    $domainA = makeWafDomain($tenantA, 'tenant-a.test');

    $wafMock = Mockery::mock(WafDriverInterface::class);
    $wafMock->shouldNotReceive('queryAuditHits');
    $wafMock->shouldNotReceive('applyDomainConfig');
    app()->instance(WafDriverInterface::class, $wafMock);

    $this->actingAs($tenantB)->get("/domains/{$domainA->id}/waf")->assertStatus(403);
    $this->actingAs($tenantB)->getJson("/domains/{$domainA->id}/waf/logs")->assertStatus(403);
    $this->actingAs($tenantB)->put("/domains/{$domainA->id}/waf", ['mode' => 'off'])->assertStatus(403);
    $this->actingAs($tenantB)->post("/domains/{$domainA->id}/waf/exclusions", [
        'scope' => 'uri',
        'rule_id' => 941100,
        'uri_prefix' => '/wp-admin/post.php',
    ])->assertStatus(403);
    $this->actingAs($tenantB)->delete("/domains/{$domainA->id}/waf/exclusions", [
        'scope' => 'domain',
        'rule_id' => 941100,
    ])->assertStatus(403);
});

test('admin can view and manage Tenant A domain WAF per multi-tenant ownership rules', function () {
    $admin = User::factory()->create(['username' => 'superadmin', 'role' => 'admin']);
    $tenantA = User::factory()->create(['username' => 'tenanta2', 'role' => 'user']);
    $domainA = makeWafDomain($tenantA, 'managed-a.test');

    WafGlobalSetting::current()->update(['mode' => 'on']);

    $wafMock = Mockery::mock(WafDriverInterface::class);
    $wafMock->shouldReceive('detect')
        ->once()
        ->andReturn(sampleEngineInfo([
            'engine' => 'litespeed_enterprise',
            'capabilities' => [
                'supports_htaccess_override' => true,
                'supports_captcha_action' => true,
            ],
        ]));
    $wafMock->shouldReceive('applyDomainConfig')->once()->andReturn(['validated' => true]);
    app()->instance(WafDriverInterface::class, $wafMock);

    $this->actingAs($admin)->get("/domains/{$domainA->id}/waf")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Security/DomainWaf')
            ->where('domain.domain', 'managed-a.test')
            ->where('capabilities.supports_htaccess_override', true)
            ->where('capabilities.supports_captcha_action', true)
        );

    $this->actingAs($admin)->put("/domains/{$domainA->id}/waf", [
        'mode' => 'detection_only',
        'disabled_rule_ids' => [],
        'uri_rule_exclusions' => [],
        'allow_htaccess_override' => true,
    ])->assertRedirect()->assertSessionHas('success');

    expect(WafDomainSetting::where('domain_id', $domainA->id)->first()?->allow_htaccess_override)->toBeTrue();
});

test('Tenant A cannot bypass global mode cap, disable protected rules, or read another tenant logs', function () {
    $tenantA = User::factory()->create(['username' => 'tenanta3', 'role' => 'user']);
    $domainA = makeWafDomain($tenantA, 'cap-test.test');

    // Global mode is detection_only by default
    $wafMock = Mockery::mock(WafDriverInterface::class);
    $wafMock->shouldNotReceive('applyDomainConfig');
    $wafMock->shouldReceive('queryAuditHits')
        ->once()
        ->withArgs(fn (array $f) => ($f['domain'] ?? '') === 'cap-test.test')
        ->andReturn(['hits' => [], 'count' => 0]);
    app()->instance(WafDriverInterface::class, $wafMock);

    // 1) Cannot set domain mode 'on' when server mode is 'detection_only'
    $this->actingAs($tenantA)->put("/domains/{$domainA->id}/waf", [
        'mode' => 'on',
    ])->assertSessionHasErrors('mode');

    // 2) Cannot disable protected core rules (949110, 959100)
    $this->actingAs($tenantA)->post("/domains/{$domainA->id}/waf/exclusions", [
        'scope' => 'domain',
        'rule_id' => 949110,
    ])->assertSessionHasErrors('rule_id');

    $this->actingAs($tenantA)->post("/domains/{$domainA->id}/waf/exclusions", [
        'scope' => 'uri',
        'rule_id' => 959100,
        'uri_prefix' => '/api/submit',
    ])->assertSessionHasErrors('rule_id');

    // 3) Cannot inject invalid URI prefixes (backticks, traversal)
    $this->actingAs($tenantA)->post("/domains/{$domainA->id}/waf/exclusions", [
        'scope' => 'uri',
        'rule_id' => 941100,
        'uri_prefix' => '/test`SecRuleEngine Off`',
    ])->assertSessionHasErrors('uri_prefix');

    $this->actingAs($tenantA)->post("/domains/{$domainA->id}/waf/exclusions", [
        'scope' => 'uri',
        'rule_id' => 941100,
        'uri_prefix' => '/../etc/passwd',
    ])->assertSessionHasErrors('uri_prefix');

    // 4) Attempting to pass another tenant's domain in ?domain= query param is forcefully overwritten
    $this->actingAs($tenantA)
        ->getJson("/domains/{$domainA->id}/waf/logs?domain=other-victim.test")
        ->assertOk()
        ->assertJsonPath('count', 0);
});

test('Tenant A 1-click URI exclusion and instant revert flow works end-to-end', function () {
    $tenantA = User::factory()->create(['username' => 'tenanta4', 'role' => 'user']);
    $domainA = makeWafDomain($tenantA, 'selfservice.test');

    WafGlobalSetting::current()->update(['mode' => 'on']);

    $wafMock = Mockery::mock(WafDriverInterface::class);
    $wafMock->shouldReceive('applyDomainConfig')->times(3)->andReturn(['validated' => true]);
    app()->instance(WafDriverInterface::class, $wafMock);

    // 1) 1-click URI exclusion
    $this->actingAs($tenantA)->post("/domains/{$domainA->id}/waf/exclusions", [
        'scope' => 'uri',
        'rule_id' => 941100,
        'uri_prefix' => '/wp-admin/post.php',
        'reason' => 'Gutenberg editor false positive',
    ])->assertRedirect()->assertSessionHas('success');

    $exclusion = WafUriExclusion::where('domain_id', $domainA->id)->first();
    expect($exclusion)->not->toBeNull()
        ->and($exclusion->rule_id)->toBe(941100)
        ->and($exclusion->uri_prefix)->toBe('/wp-admin/post.php');

    // 2) Add domain-wide exclusion
    $this->actingAs($tenantA)->post("/domains/{$domainA->id}/waf/exclusions", [
        'scope' => 'domain',
        'rule_id' => 942100,
    ])->assertRedirect()->assertSessionHas('success');

    $setting = WafDomainSetting::where('domain_id', $domainA->id)->first();
    expect($setting->disabled_rule_ids)->toBe([942100]);

    // 3) Instant revert URI exclusion
    $this->actingAs($tenantA)->delete("/domains/{$domainA->id}/waf/exclusions", [
        'scope' => 'uri',
        'id' => $exclusion->id,
    ])->assertRedirect()->assertSessionHas('success');

    expect(WafUriExclusion::where('domain_id', $domainA->id)->count())->toBe(0);
});
