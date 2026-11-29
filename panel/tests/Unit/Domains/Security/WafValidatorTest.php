<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use App\Domains\Security\Models\WafDomainSetting;
use App\Domains\Security\Models\WafGlobalSetting;
use App\Domains\Security\Models\WafUriExclusion;
use App\Domains\Security\ValueObjects\WafMode;
use App\Domains\Security\ValueObjects\WafRuleId;
use App\Domains\Security\ValueObjects\WafRuleValidator;
use App\Domains\Security\ValueObjects\WafUriPrefix;
use App\Domains\WebServer\Models\Domain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

test('waf mode hierarchy prevents domain mode from exceeding global server mode', function () {
    expect(WafMode::Inherit->resolveEffective(WafMode::On))->toBe(WafMode::On);
    expect(WafMode::DetectionOnly->resolveEffective(WafMode::On))->toBe(WafMode::DetectionOnly);
    expect(WafMode::Off->resolveEffective(WafMode::DetectionOnly))->toBe(WafMode::Off);
    expect(WafMode::Inherit->resolveEffective(WafMode::DetectionOnly))->toBe(WafMode::DetectionOnly);

    expect(fn () => WafMode::On->resolveEffective(WafMode::DetectionOnly))
        ->toThrow(InvalidArgumentException::class, 'cannot exceed global server mode');

    expect(fn () => WafMode::DetectionOnly->resolveEffective(WafMode::Off))
        ->toThrow(InvalidArgumentException::class, 'cannot exceed global server mode');

    expect(fn () => WafMode::On->resolveEffective(WafMode::Off))
        ->toThrow(InvalidArgumentException::class, 'cannot exceed global server mode');
});

test('protected CRS setup/init (900000-901999) and core anomaly rules are rejected', function (int $ruleId) {
    expect(fn () => WafRuleValidator::assertValidRuleId($ruleId))
        ->toThrow(InvalidArgumentException::class);
})->with([
    900000,
    900110,
    900500,
    900990,
    901001,
    901999,
    949110,
    959100,
    980130,
    980140,
    0,
    99999,
    1000000,
]);

test('valid CRS detection rule IDs are accepted', function (int $ruleId) {
    expect(fn () => WafRuleValidator::assertValidRuleId($ruleId))->not->toThrow(Throwable::class);
    expect(WafRuleId::fromInt($ruleId)->value)->toBe($ruleId);
})->with([911100, 920350, 930100, 932100, 941100, 942100]);

test('WafRuleId and WafUriPrefix value objects reject invalid values', function () {
    expect(fn () => WafRuleId::fromInt(949110))->toThrow(InvalidArgumentException::class);
    expect(fn () => WafUriPrefix::fromString('/bad`uri'))->toThrow(InvalidArgumentException::class);
    expect((string) WafUriPrefix::fromString('/wp-admin/post.php'))->toBe('/wp-admin/post.php');
});

test('CRS 4.x detection paranoia level invariant is enforced', function () {
    expect(fn () => WafRuleValidator::assertValidDetectionParanoiaLevel(2, 0))->not->toThrow(Throwable::class);
    expect(fn () => WafRuleValidator::assertValidDetectionParanoiaLevel(2, 2))->not->toThrow(Throwable::class);
    expect(fn () => WafRuleValidator::assertValidDetectionParanoiaLevel(2, 4))->not->toThrow(Throwable::class);

    expect(fn () => WafRuleValidator::assertValidDetectionParanoiaLevel(3, 2))
        ->toThrow(InvalidArgumentException::class, '>= paranoia_level');
});

test('URI prefix validator rejects injection and traversal payloads', function (string $badUri) {
    expect(fn () => WafRuleValidator::assertValidUriPrefix($badUri))
        ->toThrow(InvalidArgumentException::class);
})->with([
    '',
    'wp-admin/post.php',
    '/test`SecRuleEngine Off`',
    '/test" id:999',
    "/test' OR '1'='1",
    "/test\nSecRuleEngine Off",
    "/test\r\nSecRuleEngine Off",
    '/test;id',
    '/test\\slash',
    '/test space',
    '/../etc/passwd',
    '/'.str_repeat('a', 256),
]);

test('domain name validator rejects path traversal and uppercase', function (string $badDomain) {
    expect(fn () => WafRuleValidator::assertValidDomainName($badDomain))
        ->toThrow(InvalidArgumentException::class);
})->with([
    '',
    '../etc/passwd',
    'EXAMPLE.COM',
    "example.com\nSecRuleEngine Off",
    'example.com`id`',
]);

test('waf models persist defaults, allocate collision-free modsec_rule_id in 1000000-1999999, and serialize cleanly', function () {
    $global = WafGlobalSetting::current();
    expect($global->mode)->toBe(WafMode::DetectionOnly);
    expect($global->paranoia_level)->toBe(1);
    expect($global->response_inspection_enabled)->toBeFalse();
    expect($global->toCliPayload())->toMatchArray([
        'mode' => 'detection_only',
        'paranoia_level' => 1,
        'detection_paranoia_level' => 0,
        'anomaly_inbound_threshold' => 5,
        'anomaly_outbound_threshold' => 4,
        'request_body_limit' => 13107200,
        'request_body_no_files_limit' => 1048576,
        'response_inspection_enabled' => false,
        'global_disabled_rule_ids' => [],
    ]);

    $user = User::factory()->create(['username' => 'exampleuser']);
    $domain = Domain::forceCreate([
        'user_id' => $user->id,
        'domain' => 'example.com',
        'type' => 'primary',
        'document_root' => '/home/example/example.com/public_html',
        'php_version' => '8.3',
        'status' => 'active',
    ]);

    $domainSetting = WafDomainSetting::create([
        'domain_id' => $domain->id,
        'mode' => WafMode::Inherit->value,
        'disabled_rule_ids' => [942100, 941100],
    ]);

    $id1 = WafUriExclusion::allocateNextModSecRuleId();
    expect($id1)->toBe(1000000);

    WafUriExclusion::create([
        'domain_id' => $domain->id,
        'modsec_rule_id' => $id1,
        'uri_prefix' => '/wp-admin/post.php',
        'rule_id' => 941160,
        'reason' => 'Gutenberg editor false positive',
        'created_by' => $user->id,
    ]);

    $id2 = WafUriExclusion::allocateNextModSecRuleId();
    expect($id2)->toBe(1000001);

    $payload = $domainSetting->toCliPayload();
    expect($payload['domain'])->toBe('example.com');
    expect($payload['disabled_rule_ids'])->toBe([941100, 942100]);
    expect($payload['uri_rule_exclusions'])->toHaveCount(1);
    expect($payload['uri_rule_exclusions'][0]['modsec_rule_id'])->toBe(1000000);
    expect($payload['uri_rule_exclusions'][0]['uri_prefix'])->toBe('/wp-admin/post.php');
});
