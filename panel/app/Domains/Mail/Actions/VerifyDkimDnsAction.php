<?php

declare(strict_types=1);

namespace App\Domains\Mail\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\Mail\Contracts\DnsResolverInterface;
use App\Domains\Mail\Models\MailDkimKey;
use App\Domains\Shared\Contracts\AuditLoggerInterface;

final class VerifyDkimDnsAction
{
    public function __construct(
        private readonly DnsResolverInterface $dnsResolver,
        private readonly AuditLoggerInterface $auditLogger,
    ) {}

    /**
     * Query live DNS TXT records for the given DKIM key selector and update dns_verified_at.
     *
     * @return array{verified: bool, hostname: string, message: string}
     */
    public function execute(User $actor, MailDkimKey $dkimKey): array
    {
        $dkimKey->loadMissing('mailDomain');
        $mailDomain = $dkimKey->mailDomain;
        $hostname = "{$dkimKey->selector}._domainkey.{$mailDomain->domain}";
        $expectedTxt = trim((string) $dkimKey->public_key_txt);

        if ($expectedTxt === '') {
            return [
                'verified' => false,
                'hostname' => $hostname,
                'message' => "DKIM key '{$dkimKey->selector}' does not have a public key record stored yet.",
            ];
        }

        $txtRecords = $this->dnsResolver->resolveRecords($hostname, 'TXT');

        if ($txtRecords === []) {
            if ($dkimKey->dns_verified_at !== null) {
                $dkimKey->update(['dns_verified_at' => null]);
            }

            return [
                'verified' => false,
                'hostname' => $hostname,
                'message' => "No TXT record found at {$hostname}. Ensure the record is published and DNS has propagated, then try again.",
            ];
        }

        foreach ($txtRecords as $candidate) {
            if ($this->matchesDkimRecord($expectedTxt, $candidate)) {
                $dkimKey->update(['dns_verified_at' => now()]);

                $this->auditLogger->log([
                    'user_id' => $actor->id,
                    'action' => 'mail.dkim.dns_verified',
                    'target_type' => MailDkimKey::class,
                    'target_id' => $dkimKey->id,
                    'metadata' => [
                        'domain' => $mailDomain->domain,
                        'selector' => $dkimKey->selector,
                        'hostname' => $hostname,
                    ],
                ]);

                return [
                    'verified' => true,
                    'hostname' => $hostname,
                    'message' => "DKIM DNS record verified for {$hostname}.",
                ];
            }
        }

        if ($dkimKey->dns_verified_at !== null) {
            $dkimKey->update(['dns_verified_at' => null]);
        }

        return [
            'verified' => false,
            'hostname' => $hostname,
            'message' => "TXT record found at {$hostname}, but its public key does not match the expected DKIM key.",
        ];
    }

    private function matchesDkimRecord(string $expected, string $candidate): bool
    {
        $expectedTags = $this->parseDkimTags($expected);
        $candidateTags = $this->parseDkimTags($candidate);

        if (isset($expectedTags['p']) && $expectedTags['p'] !== '') {
            if (! isset($candidateTags['p']) || $candidateTags['p'] === '') {
                return false;
            }

            if ($candidateTags['p'] !== $expectedTags['p']) {
                return false;
            }

            if (isset($candidateTags['v']) && strcasecmp($candidateTags['v'], 'DKIM1') !== 0) {
                return false;
            }

            if (isset($expectedTags['k'], $candidateTags['k']) && strcasecmp($expectedTags['k'], $candidateTags['k']) !== 0) {
                return false;
            }

            return true;
        }

        return $this->normalizeRaw($expected) === $this->normalizeRaw($candidate);
    }

    /**
     * Parse RFC 6376 tag=value pairs from a DKIM TXT record, stripping surrounding quotes and whitespace.
     *
     * @return array<string, string>
     */
    private function parseDkimTags(string $record): array
    {
        $cleaned = str_replace('"', '', $record);
        $tags = [];

        foreach (explode(';', $cleaned) as $part) {
            $part = trim($part);
            if ($part === '' || ! str_contains($part, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $part, 2);
            $normalizedKey = strtolower(trim($key));
            if ($normalizedKey === '') {
                continue;
            }

            // RFC 6376 §3.6.1 permits folding whitespace inside tag values (notably base64 p=).
            $tags[$normalizedKey] = (string) preg_replace('/\s+/', '', $value);
        }

        return $tags;
    }

    private function normalizeRaw(string $record): string
    {
        return (string) preg_replace('/\s+/', '', str_replace('"', '', $record));
    }
}
