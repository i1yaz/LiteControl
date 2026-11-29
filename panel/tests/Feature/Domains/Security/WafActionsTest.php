<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use App\Domains\Security\Actions\GetWafStatusAction;
use App\Domains\Security\Actions\QueryWafAuditLogsAction;
use App\Domains\Security\Actions\UpdateDomainWafConfigAction;
use App\Domains\Security\Actions\UpdateGlobalWafConfigAction;
use App\Domains\Security\Contracts\WafDriverInterface;
use App\Domains\Security\Infrastructure\CliWafAdapter;
use App\Domains\Security\Models\WafDomainSetting;
use App\Domains\Security\Models\WafGlobalSetting;
use App\Domains\Security\Models\WafUriExclusion;
use App\Domains\Security\ValueObjects\WafMode;
use App\Domains\WebServer\Models\Domain;
use App\Exceptions\System\LcCliException;
use App\Support\Cli\LcCliService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

test('DomainServiceProvider resolves WafDriverInterface to CliWafAdapter', function () {
    expect(app(WafDriverInterface::class))->toBeInstanceOf(CliWafAdapter::class);
});

test('GetWafStatusAction returns engine detection and current global settings', function () {
    $driver = Mockery::mock(WafDriverInterface::class);
    $driver->shouldReceive('detect')->once()->andReturn([
        'engine' => 'openlitespeed',
        'engine_version' => '1.8.2',
        'waf_engine' => 'libmodsecurity3',
        'module_installed' => true,
        'crs_version' => '4.25.2',
        'capabilities' => [
            'supports_htaccess_override' => false,
            'supports_json_audit_log' => false,
            'supports_concurrent_audit_log' => true,
            'supports_captcha_action' => false,
        ],
    ]);

    $result = (new GetWafStatusAction($driver))->handle();

    expect($result['engine']['engine'])->toBe('openlitespeed')
        ->and($result['engine']['crs_version'])->toBe('4.25.2')
        ->and($result['settings'])->toBeInstanceOf(WafGlobalSetting::class)
        ->and($result['settings']->mode)->toBe(WafMode::DetectionOnly);
});

test('UpdateGlobalWafConfigAction applies OS-first, persists settings, and rolls back on CLI failure', function () {
    $admin = User::factory()->create(['username' => 'admin1', 'role' => 'admin']);

    // 1) CLI failure leaves DB untouched
    $failingDriver = Mockery::mock(WafDriverInterface::class);
    $failingDriver->shouldReceive('applyGlobalConfig')
        ->once()
        ->andThrow(new LcCliException('OLS validation failed; rolled back', 'waf', ['apply-global']));

    expect(fn () => (new UpdateGlobalWafConfigAction($failingDriver))->handle([
        'mode' => 'on',
        'paranoia_level' => 2,
    ], $admin, '127.0.0.1'))->toThrow(LcCliException::class);

    expect(WafGlobalSetting::current()->mode)->toBe(WafMode::DetectionOnly)
        ->and(WafGlobalSetting::current()->paranoia_level)->toBe(1);

    // 2) Protected rule ID rejected fail-fast before calling CLI
    $neverCalledDriver = Mockery::mock(WafDriverInterface::class);
    $neverCalledDriver->shouldNotReceive('applyGlobalConfig');

    expect(fn () => (new UpdateGlobalWafConfigAction($neverCalledDriver))->handle([
        'mode' => 'on',
        'global_disabled_rule_ids' => [949110],
    ], $admin))->toThrow(InvalidArgumentException::class);

    // 3) Happy path persists settings and marks synced
    $okDriver = Mockery::mock(WafDriverInterface::class);
    $okDriver->shouldReceive('applyGlobalConfig')
        ->once()
        ->withArgs(function (array $global, array $domains): bool {
            return $global['mode'] === 'on'
                && $global['paranoia_level'] === 2
                && $global['detection_paranoia_level'] === 3
                && $global['global_disabled_rule_ids'] === [941100];
        })
        ->andReturn(['validated' => true]);

    $saved = (new UpdateGlobalWafConfigAction($okDriver))->handle([
        'mode' => 'on',
        'paranoia_level' => 2,
        'detection_paranoia_level' => 3,
        'global_disabled_rule_ids' => [941100, 941100],
    ], $admin, '127.0.0.1');

    expect($saved->mode)->toBe(WafMode::On)
        ->and($saved->paranoia_level)->toBe(2)
        ->and($saved->detection_paranoia_level)->toBe(3)
        ->and($saved->global_disabled_rule_ids)->toBe([941100])
        ->and($saved->sync_status)->toBe('synced')
        ->and($saved->applied_at)->not->toBeNull();
});

test('UpdateDomainWafConfigAction enforces mode cap, allocates modsec IDs, and rolls back on CLI failure', function () {
    $user = User::factory()->create(['username' => 'tenant1', 'role' => 'user']);
    $domain = Domain::forceCreate([
        'user_id' => $user->id,
        'domain' => 'site-a.test',
        'document_root' => '/home/u1/public_html',
        'php_version' => '8.3',
        'status' => 'active',
    ]);

    // Global mode is detection_only by default: domain mode 'on' MUST be rejected fail-fast
    $neverCalled = Mockery::mock(WafDriverInterface::class);
    $neverCalled->shouldNotReceive('applyDomainConfig');

    expect(fn () => (new UpdateDomainWafConfigAction($neverCalled))->handle($domain, [
        'mode' => 'on',
    ], $user))->toThrow(InvalidArgumentException::class, "cannot exceed global server mode 'detection_only'");

    // Elevate global mode to 'on'
    $global = WafGlobalSetting::current();
    $global->update(['mode' => 'on']);

    // CLI failure leaves DB clean
    $failingDriver = Mockery::mock(WafDriverInterface::class);
    $failingDriver->shouldReceive('applyDomainConfig')
        ->once()
        ->andThrow(new LcCliException('reload failed; rolled back', 'waf', ['apply-domain']));

    expect(fn () => (new UpdateDomainWafConfigAction($failingDriver))->handle($domain, [
        'mode' => 'detection_only',
        'disabled_rule_ids' => [941100],
    ], $user))->toThrow(LcCliException::class);

    expect(WafDomainSetting::where('domain_id', $domain->id)->exists())->toBeFalse();

    // Happy path with URI exclusion
    $okDriver = Mockery::mock(WafDriverInterface::class);
    $okDriver->shouldReceive('applyDomainConfig')
        ->once()
        ->withArgs(function (array $globalPayload, array $domainPayload, array $allDomains): bool {
            return $globalPayload['mode'] === 'on'
                && $domainPayload['domain'] === 'site-a.test'
                && $domainPayload['mode'] === 'detection_only'
                && $domainPayload['disabled_rule_ids'] === [942100]
                && count($domainPayload['uri_rule_exclusions']) === 1
                && $domainPayload['uri_rule_exclusions'][0]['modsec_rule_id'] === 1000000
                && $domainPayload['uri_rule_exclusions'][0]['uri_prefix'] === '/wp-admin/post.php'
                && $domainPayload['uri_rule_exclusions'][0]['rule_id'] === 941100;
        })
        ->andReturn(['validated' => true]);

    $saved = (new UpdateDomainWafConfigAction($okDriver))->handle($domain, [
        'mode' => 'detection_only',
        'disabled_rule_ids' => [942100],
        'uri_rule_exclusions' => [
            ['uri_prefix' => '/wp-admin/post.php', 'rule_id' => 941100, 'reason' => 'WordPress editor'],
        ],
    ], $user, '127.0.0.1');

    expect($saved->mode)->toBe(WafMode::DetectionOnly)
        ->and($saved->disabled_rule_ids)->toBe([942100])
        ->and($saved->sync_status)->toBe('synced')
        ->and(WafUriExclusion::where('domain_id', $domain->id)->count())->toBe(1);
});

test('QueryWafAuditLogsAction pins domain filter when scoped to a tenant domain', function () {
    $user = User::factory()->create(['username' => 'tenant2', 'role' => 'user']);
    $domain = Domain::forceCreate([
        'user_id' => $user->id,
        'domain' => 'tenant-a.test',
        'document_root' => '/home/u1/public_html',
        'php_version' => '8.3',
        'status' => 'active',
    ]);

    $driver = Mockery::mock(WafDriverInterface::class);
    $driver->shouldReceive('queryAuditHits')
        ->once()
        ->with(['domain' => 'tenant-a.test', 'limit' => 25])
        ->andReturn(['hits' => [], 'count' => 0]);

    $res = (new QueryWafAuditLogsAction($driver))->handle(
        ['domain' => 'other-tenant.test', 'limit' => 25],
        $domain
    );

    expect($res)->toBe(['hits' => [], 'count' => 0]);
});

test('CliWafAdapter passes engine-agnostic flags to LcCliService', function () {
    $cli = Mockery::mock(LcCliService::class);
    $cli->shouldReceive('run')
        ->once()
        ->with('waf', ['logs', '--domain', 'site-a.test', '--rule-id', '941100', '--limit', '10'])
        ->andReturn([
            'status' => 'success',
            'message' => 'WAF audit hits retrieved.',
            'data' => ['hits' => [['id' => 'tx-1']], 'count' => 1],
        ]);

    $adapter = new CliWafAdapter($cli);
    $res = $adapter->queryAuditHits([
        'domain' => 'site-a.test',
        'rule_id' => 941100,
        'limit' => 10,
    ]);

    expect($res['count'])->toBe(1)
        ->and($res['hits'][0]['id'])->toBe('tx-1');
});
