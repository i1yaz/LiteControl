<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use App\Domains\Mail\Actions\VerifyDkimDnsAction;
use App\Domains\Mail\Contracts\DnsResolverInterface;
use App\Domains\Mail\Models\MailDkimKey;
use App\Domains\Mail\Models\MailDomain;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function createMailDomainWithDkimKey(User $owner, string $publicKeyTxt = 'v=DKIM1; k=rsa; p=MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8A'): MailDkimKey
{
    $domain = MailDomain::forceCreate([
        'user_id' => $owner->id,
        'domain' => 'algiosofts.top',
        'ownership_source' => 'webserver',
        'active' => true,
        'dkim_enabled' => true,
        'default_quota_mb' => 1024,
        'max_accounts' => 25,
    ]);

    return MailDkimKey::create([
        'mail_domain_id' => $domain->id,
        'selector' => 'lc202611',
        'algorithm' => 'rsa2048',
        'public_key_txt' => $publicKeyTxt,
        'private_key_path' => '/var/lib/rspamd/dkim/algiosofts.top.lc202611.key',
        'key_sha256' => hash('sha256', 'dkim-key'),
        'status' => 'active',
        'created_at' => now(),
    ]);
}

it('verifies matching DKIM TXT record, sets dns_verified_at, and writes audit log', function (): void {
    $owner = User::factory()->create(['username' => 'dkimverify1', 'role' => 'user']);
    $key = createMailDomainWithDkimKey($owner);

    $resolver = Mockery::mock(DnsResolverInterface::class);
    $resolver->shouldReceive('resolveRecords')
        ->once()
        ->with('lc202611._domainkey.algiosofts.top', 'TXT')
        ->andReturn(['v=DKIM1; k=rsa; p=MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8A']);

    $auditLogger = Mockery::mock(AuditLoggerInterface::class);
    $auditLogger->shouldReceive('log')
        ->once()
        ->with(Mockery::on(static fn (array $entry): bool => $entry['action'] === 'mail.dkim.dns_verified'
            && $entry['user_id'] === $owner->id
            && $entry['target_id'] === $key->id
            && $entry['metadata']['hostname'] === 'lc202611._domainkey.algiosofts.top'));

    $action = new VerifyDkimDnsAction($resolver, $auditLogger);
    $result = $action->execute($owner, $key);

    expect($result['verified'])->toBeTrue()
        ->and($result['hostname'])->toBe('lc202611._domainkey.algiosofts.top')
        ->and($key->fresh()->dns_verified_at)->not->toBeNull();
});

it('accepts quoted, chunked, and whitespace-folded DKIM TXT values per RFC 6376', function (): void {
    $owner = User::factory()->create(['username' => 'dkimverify2', 'role' => 'user']);
    $key = createMailDomainWithDkimKey($owner, 'v=DKIM1; k=rsa; p=AAAABBBBCCCCDDDD');

    $resolver = Mockery::mock(DnsResolverInterface::class);
    $resolver->shouldReceive('resolveRecords')
        ->once()
        ->with('lc202611._domainkey.algiosofts.top', 'TXT')
        ->andReturn(['"v=DKIM1;k=rsa;p=AAAABBBB" "CCCC DDDD"']);

    $auditLogger = Mockery::mock(AuditLoggerInterface::class);
    $auditLogger->shouldReceive('log')->once();

    $action = new VerifyDkimDnsAction($resolver, $auditLogger);
    $result = $action->execute($owner, $key);

    expect($result['verified'])->toBeTrue()
        ->and($key->fresh()->dns_verified_at)->not->toBeNull();
});

it('fails verification when no TXT record exists and clears previous verification timestamp', function (): void {
    $owner = User::factory()->create(['username' => 'dkimverify3', 'role' => 'user']);
    $key = createMailDomainWithDkimKey($owner);
    $key->update(['dns_verified_at' => now()->subDay()]);

    $resolver = Mockery::mock(DnsResolverInterface::class);
    $resolver->shouldReceive('resolveRecords')
        ->once()
        ->with('lc202611._domainkey.algiosofts.top', 'TXT')
        ->andReturn([]);

    $auditLogger = Mockery::mock(AuditLoggerInterface::class);
    $auditLogger->shouldNotReceive('log');

    $action = new VerifyDkimDnsAction($resolver, $auditLogger);
    $result = $action->execute($owner, $key);

    expect($result['verified'])->toBeFalse()
        ->and($result['message'])->toContain('No TXT record found')
        ->and($key->fresh()->dns_verified_at)->toBeNull();
});

it('fails verification when TXT record public key does not match or is revoked', function (): void {
    $owner = User::factory()->create(['username' => 'dkimverify4', 'role' => 'user']);
    $key = createMailDomainWithDkimKey($owner, 'v=DKIM1; k=rsa; p=EXPECTEDKEY');

    $resolver = Mockery::mock(DnsResolverInterface::class);
    $resolver->shouldReceive('resolveRecords')
        ->twice()
        ->with('lc202611._domainkey.algiosofts.top', 'TXT')
        ->andReturn(
            ['v=DKIM1; k=rsa; p=WRONGKEY'],
            ['v=DKIM1; k=rsa; p='],
        );

    $auditLogger = Mockery::mock(AuditLoggerInterface::class);
    $auditLogger->shouldNotReceive('log');

    $action = new VerifyDkimDnsAction($resolver, $auditLogger);

    $mismatch = $action->execute($owner, $key);
    expect($mismatch['verified'])->toBeFalse()
        ->and($mismatch['message'])->toContain('does not match');

    $revoked = $action->execute($owner, $key);
    expect($revoked['verified'])->toBeFalse()
        ->and($key->fresh()->dns_verified_at)->toBeNull();
});
